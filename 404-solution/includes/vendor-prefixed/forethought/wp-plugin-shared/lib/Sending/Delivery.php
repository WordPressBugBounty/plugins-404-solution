<?php
/** Prepare, claim and settle exactly one durable delivery attempt. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RandomUuid;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use JsonException;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class Delivery
{
    private const CLAIM_SECONDS = 60;
    private const CLAIM_CHANGED = 'claim_changed';
    private const CONSENT_REVOKED = 'consent_revoked';
    private const REGISTRATION_DISALLOWED = 0;
    private const REGISTRATION_LOCK = 'credential-registration';
    private const REGISTRATION_LOCK_WAIT_MAX = 10;

    private SendingSection $config;
    private Clock $clock;
    private ConsentGate $consent;
    private HomeBinding $home;
    private Transport $transport;
    private ?Locks $locks = null;

    /** Share the same delivery flow across all dispatch contexts. */
    public function __construct(SendingSection $config, Clock $clock, ConsentGate $consent, HomeBinding $home)
    {
        $this->config = $config;
        $this->clock = $clock;
        $this->consent = $consent;
        $this->home = $home;
        $this->transport = new Transport($config->retryStatuses);
    }

    /**
     * Serialize token registration across requests. Without it a plugin's concurrent attempts, each holding the same
     * refused token, each register: the server keeps one site identity per registration and the plugin keeps the last.
     */
    public function serializeRegistrationWith(Locks $locks): void
    {
        $this->locks = $locks;
    }

    /** @return array{projected: array, json: string} The exact unsigned JSON body. */
    public function preview(Report $report): array
    {
        ['projected' => $projected, 'json' => $json] = $this->render($report);
        return ['projected' => $projected, 'json' => $json];
    }

    /** @return array{projected: array, json: string, exact: bool} */
    private function render(Report $report): array
    {
        $projector = $this->config->projector;
        $projected = null;
        try {
            if ($projector instanceof JsonBodyProjectorInterface) {
                $json = $projector->projectJson($report);
            } else {
                $projected = $projector->project($report);
                $json = json_encode($projected, $this->config->jsonFlags);
            }
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = self::failure('SENDING_PROJECTION_FAILED', 'projector', 'The report projection failed.', $cause);
            throw $failure;
        }
        if (!is_string($json)) {
            throw new PackageError(
                'SENDING_JSON_INVALID',
                \esc_html('sending.projector.' . json_last_error()),
                'The projected report could not be encoded as JSON.',
                'Check the projector output and configured JSON flags.'
            );
        }
        if ($projected !== null) {
            return ['projected' => $projected, 'json' => $json, 'exact' => false];
        }
        try {
            // The parser counts from one. Allow the encoder's default 512 containers.
            $projected = json_decode($json, true, 513, JSON_THROW_ON_ERROR);
        } catch (JsonException $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = self::failure(
                'SENDING_JSON_INVALID',
                \esc_html('projector.' . $cause->getCode()),
                'The projected report could not be decoded as JSON.',
                $cause
            );
            throw $failure;
        }
        if (!is_array($projected) || strncmp(ltrim($json), '{', 1) !== 0) {
            throw self::failure('SENDING_JSON_INVALID', 'projector.root', 'The projected JSON body must be an object.');
        }
        return ['projected' => $projected, 'json' => $json, 'exact' => true];
    }

    /** @param SendingStore $spec Attempt a candidate snapshot, returning null if no attempt is recorded. */
    public function attempt(array $spec, array $record, bool $blocking, ?float $deadline = null, bool $strictDeadline = false): ?AttemptResult
    {
        if (!$blocking && $this->config->bearer !== null) {
            return null;
        }
        $store = $spec['store'];
        $kind = $spec['kind'];
        try {
            $plan = $this->prepare($spec, $record);
        } catch (Throwable $cause) {
            self::dropInvalid($spec, $record, $cause);
            return new AttemptResult(
                0,
                AttemptResult::PERMANENT,
                self::attempts($record),
                (string) ($record['request_id'] ?? ''),
                '',
                'SENDING_RECORD_INVALID',
                self::causeCode($cause)
            );
        }
        if ($plan === null) {
            self::replace($store, $record, null);
            return null;
        }
        $claim = $this->claim($plan['base'], $plan['digest'], $blocking);
        if (!self::replace($store, $record, $claim)) {
            return null;
        }
        $result = $this->submit($store, $record, $claim, $kind, $plan, $blocking, $deadline, $strictDeadline);
        if ($result !== null) {
            $prior = $claim['attempts'] - 1;
            $firstBlocking = $blocking && ($prior === 0 || ($prior === 1 && ($claim['first_unconfirmed'] ?? null) === true))
                ? $plan['report'] : null;
            $this->settle($spec, $claim, $result, $plan['explicit'], $firstBlocking);
        }
        return $result;
    }

    /** Recover legacy sending states as soon as their stored attempt time permits. */
    public static function isPending(array $record): bool
    {
        return in_array($record['state'] ?? 'queued', ['queued', 'sending'], true);
    }

    /** Read the number of prior attempts, tolerating historical missing metadata. */
    public static function attempts(array $record): int
    {
        return is_int($record['attempts'] ?? null) ? max(0, $record['attempts']) : 0;
    }

    /** Return the due time, treating an absent or unusable legacy deadline as due now. */
    public static function dueAt(array $record, int $now): int
    {
        $next = $record['next_attempt_at'] ?? null;
        if (is_int($next)) {
            return $next;
        }
        $time = is_string($next) ? strtotime($next, $now) : false;
        return $time === false ? $now : $time;
    }

    /**
     * Log invalid data safely and drop only the observed record, recording a failed result for its ID.
     *
     * @param SendingStore $spec
     * @param mixed $record
     */
    public static function dropInvalid(array $spec, $record, Throwable $cause): void
    {
        Diagnostic::write(self::failure('SENDING_RECORD_INVALID', 'record', 'A queued record cannot be delivered.', $cause));
        $id = is_array($record) ? ($record['request_id'] ?? null) : null;
        $spec['store']->mutate(static function (array &$option) use ($spec, $record, $id): void {
            $index = array_search($record, $option['items'], true);
            if ($index === false) {
                return;
            }
            unset($option['items'][$index]);
            if (is_string($id)) {
                ReceiptLedger::settle($option, $id, ReceiptLedger::FAILED, self::attempts($record), false, $spec['maxItems']);
            }
        });
    }

    /**
     * Render the record that will be sent. A preparing codec finishes the stored record here, after the
     * consent decision and outside any option write, and the claim is built from that prepared record.
     *
     * @param SendingStore $spec
     * @return array{json: string, digest: string, explicit: bool, report: Report, base: array}|null
     */
    private function prepare(array $spec, array $record): ?array
    {
        $codec = $spec['codec'];
        $explicit = ConsentGate::hasUserAct($record, $codec);
        if (!$this->maySend($explicit)) {
            return null;
        }
        $base = $codec instanceof PreparingRecordCodec ? $codec->prepare($record) : $record;
        $report = OutboxQueue::decode($spec, $base);
        ['projected' => $projected, 'json' => $json, 'exact' => $exact] = $this->render($report);
        $hash = hash('sha256', $json);
        $digest = $this->verifyHash($record, $projected, $hash, $exact);
        return ['json' => $json, 'digest' => $digest, 'explicit' => $explicit, 'report' => $report, 'base' => $base];
    }

    private function verifyHash(array $record, array $projected, string $hash, bool $exact): string
    {
        $stored = $record['payload_hash'] ?? null;
        if (is_string($stored) && strncmp($stored, 'json:', 5) === 0) {
            if ($stored === 'json:' . $hash) {
                return $stored;
            }
        } elseif ($stored === null || $stored === $hash) {
            return $exact ? 'json:' . $hash : $hash;
        } elseif (!$exact && is_string($stored)
            && array_key_last($projected) === 'payload_hash' && $projected['payload_hash'] === $stored
        ) {
            // Link Rot Repair stored the checksum of the JSON before appending its
            // wire checksum field. Verify that old checksum before recording ours.
            unset($projected['payload_hash']);
            $json = json_encode($projected, $this->config->jsonFlags);
            if (is_string($json) && hash('sha256', $json) === $stored) {
                return $hash;
            }
        }
        throw self::failure('SENDING_PAYLOAD_CHANGED', 'projector', 'The projected bytes changed for a previously attempted request.');
    }

    private function claim(array $record, string $digest, bool $blocking): array
    {
        $prior = self::attempts($record);
        if ($prior === 0) {
            if ($blocking) {
                unset($record['first_unconfirmed']);
            } else {
                $record['first_unconfirmed'] = true;
            }
        }
        $record['state'] = 'queued';
        $record['attempts'] = min($prior, PHP_INT_MAX - 1) + 1;
        $record['payload_hash'] = $digest;
        $record['delivery_claim'] = str_replace('-', '', RandomUuid::generate());
        $duration = max(self::CLAIM_SECONDS, $this->config->timeoutSeconds + 2);
        $record['next_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now() + $duration);
        return $record;
    }

    private function submit(
        SingleOptionStore $store,
        array $previous,
        array $claim,
        string $kind,
        array $plan,
        bool $blocking,
        ?float $deadline,
        bool $strictDeadline
    ): ?AttemptResult {
        if (!$this->admitClaim($store, $previous, $claim, $plan['explicit'])) {
            return null;
        }
        $hooks = $this->config->attemptHooks;
        if ($hooks !== null) {
            self::observe(static fn () => $hooks->before($kind), 'before.' . $kind);
        }
        try {
            $request = $this->config->signer->sign($kind, $plan['json']);
        } catch (Throwable $cause) {
            return self::attemptFailure($claim, 'SENDING_SIGNER_FAILED', $kind, $cause);
        }
        if ($request === null) {
            self::replace($store, $claim, $previous);
            return null;
        }
        $bearer = $this->config->bearer;
        if ($bearer !== null) {
            $explicit = $plan['explicit'];
            $guard = function (bool $registration, ?AttemptResult $last) use ($store, $previous, $claim, $explicit, &$deadline, $strictDeadline): ?int {
                $timeout = $this->bearerTimeout($store, $previous, $claim, $explicit, $registration, $last, $deadline, $strictDeadline);
                if (!$strictDeadline && $timeout !== null && $timeout > 0) {
                    $deadline = null;
                }
                return $timeout;
            };
            return $this->submitWithBearer($bearer, $request, $plan['json'], $claim, $kind, $guard);
        }
        $now = $this->clock->now();
        $timeout = min($this->config->timeoutSeconds, self::dueAt($claim, $now) - $now - 1, $this->budget($deadline, $strictDeadline));
        if ($timeout < 1) {
            self::replace($store, $claim, $previous);
            return null;
        }
        if (!$this->admitClaim($store, $previous, $claim, $plan['explicit'])) {
            return null;
        }
        try {
            return $this->transport->attempt($request, $timeout, $claim['attempts'], $claim['request_id'], $blocking);
        } catch (Throwable $cause) {
            return self::attemptFailure($claim, 'SENDING_TRANSPORT_FAILED', $kind, $cause);
        }
    }

    private function admitClaim(SingleOptionStore $store, array $previous, array $claim, bool $explicit): bool
    {
        $rejection = $this->claimRejection($store, $claim, $explicit);
        if ($rejection === null) {
            return true;
        }
        self::releaseClaim($store, $previous, $claim, $rejection);
        return false;
    }

    private function claimRejection(SingleOptionStore $store, array $claim, bool $explicit): ?string
    {
        $current = $store->read();
        if (!in_array($claim, $current['items'], true) || !$this->home->allows($current, $claim)) {
            return self::CLAIM_CHANGED;
        }
        return $this->maySend($explicit) ? null : self::CONSENT_REVOKED;
    }

    private static function releaseClaim(SingleOptionStore $store, array $previous, array $claim, ?string $rejection): void
    {
        self::replace($store, $claim, $rejection === self::CONSENT_REVOKED ? null : $previous);
    }

    /** Return a positive POST timeout, zero for disallowed explicit registration, or null to stop. */
    private function bearerTimeout(
        SingleOptionStore $store,
        array $previous,
        array $claim,
        bool $explicit,
        bool $registration,
        ?AttemptResult $last,
        ?float $deadline,
        bool $strictDeadline
    ): ?int {
        try {
            // Issuance needs automatic consent even when the report has a user act.
            $rejection = $this->claimRejection($store, $claim, $explicit && !$registration);
        } catch (Throwable $cause) {
            if ($last === null) {
                throw $cause;
            }
            self::credentialFailure('admission', $cause);
            return null;
        }
        if ($registration && $explicit && $rejection === self::CONSENT_REVOKED) {
            return self::REGISTRATION_DISALLOWED;
        }
        if ($rejection === null) {
            $now = $this->clock->now();
            $timeout = min($this->config->timeoutSeconds, self::dueAt($claim, $now) - $now - 1, $this->budget($deadline, $strictDeadline));
            if ($timeout >= 1) {
                return $timeout;
            }
        }
        if ($last === null) {
            self::releaseClaim($store, $previous, $claim, $rejection);
        }
        return null;
    }

    private function budget(?float $deadline, bool $strictDeadline): int
    {
        return $deadline === null ? PHP_INT_MAX : (int) floor($deadline - ($strictDeadline ? microtime(true) : $this->clock->now()));
    }

    /** @param callable(bool, ?AttemptResult): ?int $guard */
    private function submitWithBearer(
        BearerTokenInterface $bearer,
        SignedRequest $request,
        string $json,
        array $claim,
        string $kind,
        callable $guard
    ): ?AttemptResult {
        $url = $request->url;
        $body = $request->body;
        $headers = array_filter(
            $request->headers,
            static fn ($name): bool => strcasecmp((string) $name, 'Authorization') !== 0,
            ARRAY_FILTER_USE_KEY
        );
        $send = function (string $token, ?AttemptResult $last) use ($url, $body, $headers, $claim, $kind, $guard): ?AttemptResult {
            $outgoing = new SignedRequest(
                $url,
                $token === '' ? $headers : $headers + ['Authorization' => 'Bearer ' . $token],
                $body
            );
            $timeout = $guard(false, $last);
            if ($timeout === null) {
                return null;
            }
            try {
                return $this->transport->attempt($outgoing, $timeout, $claim['attempts'], $claim['request_id'], true);
            } catch (Throwable $cause) {
                return self::attemptFailure($claim, 'SENDING_TRANSPORT_FAILED', $kind, $cause);
            }
        };

        $stored = self::readBearer($bearer);
        $token = $stored ?? '';
        if ($stored === '') {
            $token = $this->registerBearer($bearer, $url, $json, $claim, $guard, null, ['']);
            if ($token === null) {
                return null;
            }
        }
        $result = $send($token, null);
        if ($result === null || $result->status !== 401 || $token === '') {
            return $result;
        }

        $refused = [$token];
        $changed = self::readBearer($bearer);
        if ($changed === null) {
            return $result;
        }
        if ($changed !== '' && $changed !== $token) {
            $refused[] = $changed;
            $retry = $send($changed, $result);
            if ($retry === null) {
                return $result;
            }
            $result = $retry;
            if ($result->status !== 401) {
                return $result;
            }
        }
        if ($stored === '') {
            return $result;
        }
        $token = $this->registerBearer($bearer, $url, $json, $claim, $guard, $result, $refused);
        return $token === null ? $result : ($send($token, $result) ?? $result);
    }

    /** Distinguish a failed read from a confirmed empty store. */
    private static function readBearer(BearerTokenInterface $bearer): ?string
    {
        try {
            return $bearer->stored();
        } catch (Throwable $cause) {
            self::credentialFailure('stored', $cause);
            return null;
        }
    }

    /**
     * The token to send with, or null when the attempt must stop. Registration is one decision made under the
     * cross-request lock: a token another request stored since this one was refused is used, and only a store that
     * still holds a refused token (or nothing) is replaced.
     *
     * @param callable(bool, ?AttemptResult): ?int $guard
     * @param list<string> $refused The tokens this attempt sent that the server refused, or [''] for a cold start.
     */
    private function registerBearer(
        BearerTokenInterface $bearer,
        string $reportUrl,
        string $json,
        array $claim,
        callable $guard,
        ?AttemptResult $last,
        array $refused
    ): ?string {
        if ($this->locks === null) {
            return $this->issueBearer($bearer, $reportUrl, $json, $claim, $guard, $last);
        }
        $escaped = null;
        $body = function () use ($bearer, $reportUrl, $json, $claim, $guard, $last, $refused, &$escaped): ?string {
            try {
                $current = self::readBearer($bearer);
                if ($current === null) {
                    return '';
                }
                if ($current !== '' && !in_array($current, $refused, true)) {
                    return $current;
                }
                return $this->issueBearer($bearer, $reportUrl, $json, $claim, $guard, $last);
            } catch (Throwable $cause) {
                // An admission read that throws before the first report send propagates, as it does without the lock.
                $escaped = $cause;
                return null;
            }
        };
        try {
            $held = $this->locks->hold(self::REGISTRATION_LOCK, $body, $this->registrationLockOptions($claim));
        } catch (Throwable $cause) {
            self::credentialFailure('registration', $cause);
            return '';
        }
        if ($escaped !== null) {
            throw $escaped;
        }
        if ($held->acquired()) {
            return $held->value();
        }
        // Another request is registering. Never register a second identity: use what it stored, else send without a token.
        $current = self::readBearer($bearer);
        return $current !== null && $current !== '' && !in_array($current, $refused, true) ? $current : '';
    }

    /**
     * The wait for the registration lock: no longer than a registration call and never the rest of the claim, so the
     * call guard still sees a budget afterwards.
     *
     * @return array{wait: int, reentrant: bool, ttl: int}
     */
    private function registrationLockOptions(array $claim): array
    {
        $now = $this->clock->now();
        $wait = min(self::REGISTRATION_LOCK_WAIT_MAX, $this->config->timeoutSeconds, self::dueAt($claim, $now) - $now - 2);
        return ['wait' => max(0, (int) $wait), 'reentrant' => true, 'ttl' => self::CLAIM_SECONDS];
    }

    /** @param callable(bool, ?AttemptResult): ?int $guard */
    private function issueBearer(
        BearerTokenInterface $bearer,
        string $reportUrl,
        string $json,
        array $claim,
        callable $guard,
        ?AttemptResult $last
    ): ?string {
        try {
            $request = $bearer->registration($reportUrl, $json);
        } catch (Throwable $cause) {
            self::credentialFailure('registration', $cause);
            return '';
        }
        $timeout = $guard(true, $last);
        if ($timeout === null) {
            return null;
        }
        if ($timeout === self::REGISTRATION_DISALLOWED) {
            return '';
        }
        try {
            $result = $this->transport->attempt($request, $timeout, $claim['attempts'], $claim['request_id'], true);
            return $bearer->registered($result, $last !== null);
        } catch (Throwable $cause) {
            self::credentialFailure('registration', $cause);
            return '';
        }
    }

    private static function credentialFailure(string $phase, Throwable $cause): void
    {
        Diagnostic::write(self::failure('SENDING_CREDENTIAL_FAILED', 'bearer.' . $phase, 'A credential operation failed.', $cause));
    }

    /** @param SendingStore $spec */
    private function settle(array $spec, array $claim, AttemptResult $result, bool $explicit, ?Report $firstBlocking): void
    {
        $kind = $spec['kind'];
        $hooks = $this->config->attemptHooks;
        if ($hooks !== null && $this->maySend($explicit)) {
            self::observe(static fn () => $hooks->after($kind, clone $result, $firstBlocking), 'after.' . $kind);
        }
        if ($result->outcome === AttemptResult::RETRYABLE) {
            $replacement = $claim;
            unset($replacement['delivery_claim']);
            $replacement['next_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now() + RetryLadder::delay($result->attempt));
            self::replace($spec['store'], $claim, $replacement);
        } else {
            self::finish($spec, $claim, $result, $explicit);
        }
        if ($result->outcome === AttemptResult::PERMANENT) {
            Diagnostic::write(self::failure('SENDING_HTTP_PERMANENT', $kind . '.http_' . $result->status, 'The server refused the report.'));
        } elseif ($result->status > 0 && $result->outcome === AttemptResult::RETRYABLE) {
            Diagnostic::write(self::failure('SENDING_HTTP_RETRYABLE', $kind . '.http_' . $result->status, 'The server response deferred delivery.'));
        }
    }

    /**
     * Remove the settled row and record its final result in one option write.
     *
     * The result is recorded even when the row is already gone, because the server answered;
     * a success also removes any row re-admitted with the same ID while the attempt was in flight.
     *
     * @param SendingStore $spec
     */
    private static function finish(array $spec, array $claim, AttemptResult $result, bool $explicit): void
    {
        $id = (string) $claim['request_id'];
        $status = $result->outcome === AttemptResult::SUCCESS ? ReceiptLedger::SENT : ReceiptLedger::FAILED;
        $spec['store']->mutate(static function (array &$option) use ($spec, $claim, $id, $status, $result, $explicit): void {
            foreach ($option['items'] as $index => $item) {
                if ($item === $claim || ($status === ReceiptLedger::SENT && is_array($item) && ($item['request_id'] ?? null) === $id)) {
                    unset($option['items'][$index]);
                }
            }
            ReceiptLedger::settle($option, $id, $status, $result->attempt, $explicit, $spec['maxItems']);
        });
    }

    /** @param mixed $before */
    private static function replace(SingleOptionStore $store, $before, ?array $after): bool
    {
        return $store->mutate(static function (array &$option) use ($before, $after): bool {
            $index = array_search($before, $option['items'], true);
            if ($index === false) {
                return false;
            }
            if ($after === null) {
                unset($option['items'][$index]);
            } else {
                $option['items'][$index] = $after;
            }
            return true;
        });
    }

    private function maySend(bool $explicit): bool
    {
        return $explicit || $this->consent->allowsAutomatic();
    }

    private static function observe(callable $hook, string $phase): void
    {
        try {
            $hook();
        } catch (Throwable $cause) {
            Diagnostic::write(self::failure('attempt_hook_failed', $phase, 'An attempt observer threw.', $cause));
        }
    }

    private static function attemptFailure(array $claim, string $code, string $kind, Throwable $cause): AttemptResult
    {
        Diagnostic::write(self::failure($code, $kind, 'The report attempt did not receive an HTTP response.', $cause));
        return new AttemptResult(
            0, AttemptResult::RETRYABLE, $claim['attempts'], $claim['request_id'], '', $code, self::causeCode($cause)
        );
    }

    private static function causeCode(Throwable $cause): string
    {
        $code = $cause->getCode();
        return is_string($code) ? $code : '';
    }

    private static function failure(string $code, string $key, string $message, ?Throwable $cause = null): PackageError
    {
        return new PackageError($code, 'sending.' . $key, $message, 'Check the configured sending callbacks and transport.', $cause);
    }
}
