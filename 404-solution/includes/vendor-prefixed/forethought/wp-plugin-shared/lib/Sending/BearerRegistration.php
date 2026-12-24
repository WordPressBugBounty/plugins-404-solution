<?php
/** Read and register the Bearer site credential, serialized across requests by the registration lock. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use Throwable;

/** @internal */
final class BearerRegistration
{
    /** The guard's answer for an explicit report whose consent no longer allows registering. */
    public const DISALLOWED = 0;
    private const LOCK = 'credential-registration';
    private const LOCK_WAIT_MAX = 10;

    private BearerTokenInterface $bearer;
    private SendingSection $config;
    private Clock $clock;
    private Transport $transport;
    private ?Locks $locks = null;

    /** Register the plugin's credential through the shared transport. */
    public function __construct(BearerTokenInterface $bearer, SendingSection $config, Clock $clock, Transport $transport)
    {
        $this->bearer = $bearer;
        $this->config = $config;
        $this->clock = $clock;
        $this->transport = $transport;
    }

    /**
     * Serialize token registration across requests. Without it a plugin's concurrent attempts, each holding the same
     * refused token, each register: the server keeps one site identity per registration and the plugin keeps the last.
     */
    public function serializeWith(Locks $locks): void
    {
        $this->locks = $locks;
    }

    /** Distinguish a failed read from a confirmed empty store. */
    public function stored(): ?string
    {
        try {
            return $this->bearer->stored();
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
    public function register(string $reportUrl, string $json, array $claim, callable $guard, ?AttemptResult $last, array $refused): ?string
    {
        if ($this->locks === null) {
            return $this->issue($reportUrl, $json, $claim, $guard, $last);
        }
        $escaped = null;
        $body = function () use ($reportUrl, $json, $claim, $guard, $last, $refused, &$escaped): ?string {
            try {
                $current = $this->stored();
                if ($current === null) {
                    return '';
                }
                if ($current !== '' && !in_array($current, $refused, true)) {
                    return $current;
                }
                return $this->issue($reportUrl, $json, $claim, $guard, $last);
            } catch (Throwable $cause) {
                // An admission read that throws before the first report send propagates, as it does without the lock.
                $escaped = $cause;
                return null;
            }
        };
        try {
            $held = $this->locks->hold(self::LOCK, $body, $this->lockOptions($claim));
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
        $current = $this->stored();
        return $current !== null && $current !== '' && !in_array($current, $refused, true) ? $current : '';
    }

    /** Record a failed credential read or registration; the attempt carries on without that credential. */
    public static function credentialFailure(string $phase, Throwable $cause): void
    {
        Diagnostic::write(AttemptFailure::error('SENDING_CREDENTIAL_FAILED', 'bearer.' . $phase, 'A credential operation failed.', $cause));
    }

    /**
     * The wait for the registration lock: no longer than a registration call and never the rest of the claim, so the
     * call guard still sees a budget afterwards.
     *
     * @return array{wait: int, reentrant: bool, ttl: int}
     */
    private function lockOptions(array $claim): array
    {
        $now = $this->clock->now();
        $wait = min(self::LOCK_WAIT_MAX, $this->config->timeoutSeconds, DeliveryRecord::dueAt($claim, $now) - $now - 2);
        return ['wait' => max(0, (int) $wait), 'reentrant' => true, 'ttl' => DeliveryClaims::CLAIM_SECONDS];
    }

    /** @param callable(bool, ?AttemptResult): ?int $guard */
    private function issue(string $reportUrl, string $json, array $claim, callable $guard, ?AttemptResult $last): ?string
    {
        try {
            $request = $this->bearer->registration($reportUrl, $json);
        } catch (Throwable $cause) {
            self::credentialFailure('registration', $cause);
            return '';
        }
        $timeout = $guard(true, $last);
        if ($timeout === null) {
            return null;
        }
        if ($timeout === self::DISALLOWED) {
            return '';
        }
        try {
            $result = $this->transport->attempt($request, $timeout, $claim['attempts'], $claim['request_id'], true);
            return $this->bearer->registered($result, $last !== null);
        } catch (Throwable $cause) {
            self::credentialFailure('registration', $cause);
            return '';
        }
    }
}
