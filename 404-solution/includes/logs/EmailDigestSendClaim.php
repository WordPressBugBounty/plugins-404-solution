<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The digest's claim on its cadence period: `admin_notification_last_sent`,
 * stored BEFORE the mail goes out and given back if the mail does not.
 *
 * The cadence check sees only this stamp. A
 * stamp written after wp_mail() is lost whenever its write fails or the process
 * stops between the mail and the write, and the gate then mails the same
 * administrator again on every run for as long as the write keeps failing. So
 * a request must atomically replace the stamp it found eligible before it can
 * send. A matching timestamp alone cannot prove ownership: another request
 * can try to claim in the same second.
 *
 * wp_mail() reports only accepted or not, and a digest that was never accepted
 * is retried on the next run, so a reported failure releases the claim. The
 * release puts back the value the claim replaced, and only while the row still
 * holds this claim, so a later claim by a concurrent run is never undone.
 */
final class ABJ404_Solution_EmailDigestSendClaim {

    private const KEY = 'admin_notification_last_sent';

    /** @var mixed The stored stamp this claim replaced (null when none was stored). */
    private $previous;

    /** @var int Unix seconds this claim stamped. */
    private $claimedAt;

    /**
     * @param mixed $previous
     */
    private function __construct($previous, int $claimedAt) {
        $this->previous = $previous;
        $this->claimedAt = $claimedAt;
    }

    /**
     * Read the current stamp past both the request's options snapshot and WordPress's option cache.
     *
     * @return mixed
     */
    public static function readStoredStamp() {
        $options = self::options();
        // 4.4.x update window: read as the released digest did.
        if (!method_exists($options, 'getRawSettingValueUncached')) {
            return $options->getRawSettingValue(self::KEY);
        }
        return $options->getRawSettingValueUncached(self::KEY);
    }

    /**
     * Returns a non-empty skip message while the stored digest timestamp is
     * within the configured cadence, or '' when sending is allowed. Every
     * trigger checks `admin_notification_last_sent`, which a digest claims
     * before it attempts to send.
     *
     * @param mixed $lastSentRaw
     */
    public static function cooldownSkipMessage(string $frequency, $lastSentRaw): string {
        $intervalSeconds = $frequency === 'weekly'
            ? (defined('WEEK_IN_SECONDS') ? WEEK_IN_SECONDS : 604800)
            : (defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400);

        $lastSent = is_scalar($lastSentRaw) ? intval($lastSentRaw) : 0;
        if ($lastSent <= 0) {
            return '';
        }

        $elapsed = ABJ404_Solution_ServiceLocator::clock()->now() - $lastSent;
        if ($elapsed < $intervalSeconds) {
            return sprintf(
                'Digest skipped: last sent %d seconds ago; next %s digest eligible in %d seconds.',
                $elapsed,
                $frequency,
                $intervalSeconds - $elapsed
            );
        }

        return '';
    }

    /**
     * Claim the send only if this request replaces the stamp it found eligible.
     *
     * @param int $at Unix seconds to stamp.
     * @param mixed $previous Raw stamp observed at the cadence check.
     * @return self|null The claim, or null if this request did not confirm the write.
     */
    public static function claim(int $at, $previous): ?self {
        return self::replaceStamp($previous, $at) ? new self($previous, $at) : null;
    }

    /** @return int Unix seconds this claim stamped. */
    public function claimedAt(): int {
        return $this->claimedAt;
    }

    /**
     * Give the claim back after a digest that was not accepted for delivery, so the next run retries it.
     * Does nothing when the stored stamp is no longer this claim's (another run has claimed since).
     */
    public function release(): void {
        self::replaceStamp($this->claimedAt, $this->previous ?? 0);
    }

    /**
     * @param mixed $expected
     * @param mixed $replacement
     * @return bool Whether the stored stamp now holds the replacement because of this call.
     */
    private static function replaceStamp($expected, $replacement): bool {
        $options = self::options();
        // 4.4.x update window: the released resolver has only the plain write the released digest used.
        if (!method_exists($options, 'compareAndSwapRawSettingValue')) {
            $options->setRawSettingValue(self::KEY, $replacement);
            return true;
        }
        return $options->compareAndSwapRawSettingValue(self::KEY, array(
            'expected' => $expected,
            'replacement' => $replacement,
        ));
    }

    /** The published standalone option is the last accepted email, independent of the cadence claim. */
    public const ACCEPTED_OPTION = 'abj404_admin_notification_last_sent';

    /** Copy the old value without replacing a send recorded by a concurrent request. */
    public static function migrateAcceptedOption(): void {
        $old = ABJ404_Solution_OptionRowCompareAndSwap::read('admin_notification_last_sent');
        if ($old !== null) {
            ABJ404_Solution_OptionRowCompareAndSwap::update(array(
                'optionName' => self::ACCEPTED_OPTION,
                'compute' => static fn(?string $current): ?string => $current === null ? $old : null,
            ));
        }
    }

    /** Publish only after the email was accepted. */
    public function publishToExternalReaders(): void {
        if (function_exists('update_option')) {
            update_option(self::ACCEPTED_OPTION, $this->claimedAt);
        }
    }

    /**
     * The claim and cadence check share the bundled abj404_settings option
     * (see EmailDigestCadenceRealStorageRoundTripTest and WP.org support topic weekly-digest-3).
     *
     * @return ABJ404_Solution_PluginLogicOptionsResolver
     */
    private static function options() {
        return ABJ404_Solution_ServiceLocator::get('options_repository');
    }
}
