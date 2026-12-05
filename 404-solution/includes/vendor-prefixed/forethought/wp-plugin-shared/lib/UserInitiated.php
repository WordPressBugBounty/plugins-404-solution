<?php
/** In-request proof required for an explicit user-initiated send. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

/** Proof issued only after checking the current WordPress request. */
final class UserInitiated
{
    private function __construct()
    {
    }

    /**
     * Verify the request's _wpnonce and the current user's capability.
     *
     * @throws UserActRequired If the context, nonce or capability is invalid.
     */
    public static function fromRequest(string $nonceAction, string $capability): self
    {
        self::requireUserContext();
        // Read and verified in this one function: the release gate's RequestInputNonce sniff looks for the proof here.
        if (!\wp_verify_nonce(RequestInput::request()->line('_wpnonce') ?? '', $nonceAction)) {
            throw new UserActRequired('USER_ACT_NONCE_INVALID', '_wpnonce', 'The request nonce did not verify.', 'Submit a valid nonce for this action.');
        }
        return self::requireCapability($capability);
    }

    /**
     * Verify a nonce the caller already read, and the current user's capability. For a plugin whose nonce
     * travels under its own request key (an admin-ajax `nonce` field): the caller reads it through
     * RequestInput and hands it here, so no code has to put it under `_wpnonce` first.
     *
     * @throws UserActRequired If the context, nonce or capability is invalid.
     */
    public static function fromNonce(string $nonce, string $nonceAction, string $capability): self
    {
        self::requireUserContext();
        if (!\wp_verify_nonce($nonce, $nonceAction)) {
            throw new UserActRequired('USER_ACT_NONCE_INVALID', 'nonce', 'The request nonce did not verify.', 'Submit a valid nonce for this action.');
        }
        return self::requireCapability($capability);
    }

    /** @throws UserActRequired In a CLI or cron process. */
    private static function requireUserContext(): void
    {
        if (PHP_SAPI === 'cli') {
            throw new UserActRequired('USER_ACT_CLI', 'request', 'A CLI process cannot prove a user act.', 'Use the user-facing WordPress action.');
        }
        if (\wp_doing_cron()) {
            throw new UserActRequired('USER_ACT_CRON', 'request', 'A cron request cannot prove a user act.', 'Use the user-facing WordPress action.');
        }
    }

    /** @throws UserActRequired When the current user lacks the capability. */
    private static function requireCapability(string $capability): self
    {
        if (!\current_user_can($capability)) {
            throw new UserActRequired('USER_ACT_CAPABILITY_MISSING', 'capability', 'The current user lacks the required capability.', 'Use an authorized WordPress account.');
        }
        return new self();
    }

    /** Refuse to mint a proof from serialized data, which bypasses the constructor. */
    public function __wakeup(): void
    {
        throw new UserActRequired(
            'USER_ACT_DESERIALIZATION',
            'request',
            'User-act proof cannot be deserialized.',
            'Verify the current request in the user-facing WordPress action.'
        );
    }
}
