<?php
/** Send one report with the Bearer site credential: stored token, a token stored meanwhile, then one new registration. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use Throwable;

/**
 * The order of credentials is the product promise of docs/credential-recovery-ordering.md.
 *
 * @internal
 */
final class BearerSequence
{
    private DeliveryClaims $claims;
    private BearerRegistration $registration;
    private Transport $transport;

    /** Share the claim policy and the transport with the attempt that calls the sequence. */
    public function __construct(DeliveryClaims $claims, BearerRegistration $registration, Transport $transport)
    {
        $this->claims = $claims;
        $this->registration = $registration;
        $this->transport = $transport;
    }

    /**
     * Send a signed request, recovering from a refused token. Every call asks the guard first, and the guard
     * decides from the claim, the consent and the deadline whether the attempt may go on.
     *
     * @param array{explicit: bool, base: array, json: string} $plan
     */
    public function submit(
        SignedRequest $request,
        SingleOptionStore $store,
        array $previous,
        array $claim,
        string $kind,
        array $plan,
        ?float $deadline,
        bool $strictDeadline
    ): ?AttemptResult {
        $guard = function (bool $registration, ?AttemptResult $last) use ($store, $previous, $claim, $plan, &$deadline, $strictDeadline): ?int {
            $timeout = $this->timeout($store, $previous, $claim, $plan, $registration, $last, $deadline, $strictDeadline);
            if (!$strictDeadline && $timeout !== null && $timeout > 0) {
                $deadline = null;
            }
            return $timeout;
        };
        return $this->present($request, $plan['json'], $claim, $kind, $guard);
    }

    /**
     * Return a positive POST timeout, zero for disallowed explicit registration, or null to stop.
     *
     * @param array{explicit: bool, base: array} $plan
     */
    private function timeout(
        SingleOptionStore $store,
        array $previous,
        array $claim,
        array $plan,
        bool $registration,
        ?AttemptResult $last,
        ?float $deadline,
        bool $strictDeadline
    ): ?int {
        $explicit = $plan['explicit'];
        try {
            // Issuance needs automatic consent even when the report has a user act.
            $rejection = $this->claims->rejection($store, $claim, $explicit && !$registration);
        } catch (Throwable $cause) {
            if ($last === null) {
                throw $cause;
            }
            BearerRegistration::credentialFailure('admission', $cause);
            return null;
        }
        if ($registration && $explicit && $rejection === DeliveryClaims::CONSENT_REVOKED) {
            return BearerRegistration::DISALLOWED;
        }
        if ($rejection === null) {
            $timeout = $this->claims->timeout($claim, $deadline, $strictDeadline);
            if ($timeout >= 1) {
                return $timeout;
            }
        }
        if ($last === null) {
            $this->claims->release($store, $rejection === null ? $plan['base'] : $previous, $claim, $rejection);
        }
        return null;
    }

    /** @param callable(bool, ?AttemptResult): ?int $guard */
    private function present(SignedRequest $request, string $json, array $claim, string $kind, callable $guard): ?AttemptResult
    {
        $send = function (string $token, ?AttemptResult $last) use ($request, $claim, $kind, $guard): ?AttemptResult {
            $outgoing = self::bearing($request, $token);
            $timeout = $guard(false, $last);
            if ($timeout === null) {
                return null;
            }
            try {
                return $this->transport->attempt($outgoing, $timeout, $claim['attempts'], $claim['request_id'], true);
            } catch (Throwable $cause) {
                return AttemptFailure::result($claim, 'SENDING_TRANSPORT_FAILED', $kind, $cause);
            }
        };

        $stored = $this->registration->stored();
        $token = $stored ?? '';
        if ($stored === '') {
            $token = $this->registration->register($request->url, $json, $claim, $guard, null, ['']);
            if ($token === null) {
                return null;
            }
        }
        $result = $send($token, null);
        if ($result === null || $result->status !== 401 || $token === '') {
            return $result;
        }

        $refused = [$token];
        $changed = $this->registration->stored();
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
        $token = $this->registration->register($request->url, $json, $claim, $guard, $result, $refused);
        return $token === null ? $result : ($send($token, $result) ?? $result);
    }

    /** The request with any Authorization header replaced by the token, or left without one for an empty token. */
    private static function bearing(SignedRequest $request, string $token): SignedRequest
    {
        $headers = array_filter(
            $request->headers,
            static fn ($name): bool => strcasecmp((string) $name, 'Authorization') !== 0,
            ARRAY_FILTER_USE_KEY
        );
        return new SignedRequest($request->url, $token === '' ? $headers : $headers + ['Authorization' => 'Bearer ' . $token], $request->body);
    }
}
