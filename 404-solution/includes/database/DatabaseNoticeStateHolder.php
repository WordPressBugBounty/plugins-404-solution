<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns the plugin's database notice and runtime-flag state.
 *
 * Extracted from DatabaseCore (design-audit M202 "separate state holder"
 * callout). This class is the single home for:
 *   - Runtime flags persisted as transients (with option fallback): cooldown
 *     timestamps, write-block markers, and the admin-notice payload.
 *   - The abj404_plugin_db_notice admin-notice payload lifecycle (set, clear,
 *     clear-if-type).
 *   - Write-block / skip-non-essential-write cooldown detection.
 *   - Legacy per-request issue flags retained for existing callers. These
 *     flags are not recovery evidence; cause-specific recovery belongs to
 *     DatabaseNoticeRecoveryPolicy and the individual notice producers.
 *
 * This class holds no SQL query pipeline and builds no queries. It depends on
 * a clock (for cooldown comparisons and notice timestamps) and on a
 * quota-cooldown checker callable (supplied by DatabaseCore as a bound closure
 * over its error classifier) so that it needs no DatabaseCore reference and
 * introduces no cyclic coupling. The callable signature is:
 *   function(): bool
 */
class ABJ404_Solution_DatabaseNoticeStateHolder {

    /** @var int Cooldown when DB is read-only or storage is full. */
    const DB_WRITE_BLOCK_COOLDOWN_SECONDS = 900;

    /** @var ABJ404_Solution_Clock|null */
    private $clock = null;

    /** @var callable(): bool */
    private $quotaCooldownChecker;

    /** @var bool Whether a server-side DB issue was noted this request. */
    private $serverSideIssueNoted = false;

    /** @var bool Whether we already checked for a stale notice transient this request. */
    private $serverSideIssueChecked = false;

    /**
     * @param callable(): bool $quotaCooldownChecker Returns true when a DB quota
     *   cooldown is currently active. Supplied by DatabaseCore as a bound closure
     *   over its error classifier so this class needs no DatabaseCore reference.
     * @param ABJ404_Solution_Clock|null $clock Optional clock; resolved lazily
     *   from the service container (or a SystemClock fallback) when omitted.
     */
    public function __construct(callable $quotaCooldownChecker, $clock = null) {
        $this->quotaCooldownChecker = $quotaCooldownChecker;
        $this->clock = $clock;
    }

    /**
     * Inject the clock instance for testability.
     *
     * @param ABJ404_Solution_Clock $clock
     * @return void
     */
    public function setClock(ABJ404_Solution_Clock $clock): void {
        $this->clock = $clock;
    }

    /**
     * Resolve the clock instance (injected, container, or SystemClock fallback).
     *
     * @return ABJ404_Solution_Clock
     */
    public function clock(): ABJ404_Solution_Clock {
        if ($this->clock !== null) { return $this->clock; }
        if (class_exists('ABJ404_Solution_ServiceContainer')) {
            $resolved = ABJ404_Solution_ServiceContainer::safeGet('clock');
            if ($resolved instanceof ABJ404_Solution_Clock) {
                $this->clock = $resolved;
                return $this->clock;
            }
        }
        $this->clock = new ABJ404_Solution_SystemClock();
        return $this->clock;
    }

    /**
     * Persist a runtime flag as a transient. The transient API is defined in
     * the same core file as the options API, so there is no options-only
     * state to fall back to.
     *
     * @param string $key Flag name.
     * @param mixed $value Value to store (admin-notice payload, cooldown
     *   timestamp, or lock-state marker).
     * @param int $ttlSeconds Transient lifetime in seconds.
     * @return void
     */
    public function setRuntimeFlag(string $key, $value, int $ttlSeconds): void {
        if (!function_exists('set_transient') || $value === false || $value === null || $value === array()) {
            return;
        }
        // Runtime flags hold notice payloads and cooldown markers.
        switch ($key) {
            case 'abj404_db_disk_full_until':
                set_transient('abj404_db_disk_full_until', $value, $ttlSeconds);
                return;
            case 'abj404_db_quota_cooldown_until':
                set_transient('abj404_db_quota_cooldown_until', $value, $ttlSeconds);
                return;
            case 'abj404_db_read_only_until':
                set_transient('abj404_db_read_only_until', $value, $ttlSeconds);
                return;
            case 'abj404_plugin_db_notice':
                set_transient('abj404_plugin_db_notice', $value, $ttlSeconds);
                return;
            case 'abj404_missing_table_repair_cooldown':
                set_transient('abj404_missing_table_repair_cooldown', $value, $ttlSeconds);
                return;
            case 'abj404_collation_recovery_cooldown':
                set_transient('abj404_collation_recovery_cooldown', $value, $ttlSeconds);
                return;
            case 'abj404_logs_hits_last_refreshed_at':
                set_transient('abj404_logs_hits_last_refreshed_at', $value, $ttlSeconds);
                return;
            case 'abj404_logs_hits_last_scheduled_at':
                set_transient('abj404_logs_hits_last_scheduled_at', $value, $ttlSeconds);
                return;
            case 'abj404_logs_hits_deferred_rebuild_at':
                set_transient('abj404_logs_hits_deferred_rebuild_at', $value, $ttlSeconds);
                return;
            case 'abj404_logs_hits_deferred_rebuild_at_stats':
                set_transient('abj404_logs_hits_deferred_rebuild_at_stats', $value, $ttlSeconds);
                return;
        }
        $logger = ABJ404_Solution_ServiceLocator::optional('logging');
        if ($logger !== null) {
            $logger->warn('Cannot write an undeclared database runtime flag.');
        }
    }

    /**
     * Persist a flag that must outlive a TTL and an object-cache eviction.
     *
     * setRuntimeFlag() writes through the transient API, where "absent" cannot
     * be told apart from "expired" or "an external object cache dropped it".
     * That is the right storage for a cooldown, because a cooldown that is
     * forgotten simply ends early. It is the wrong storage for the START
     * INSTANT of a degraded state: forgetting it restarts the measurement, so a
     * threshold longer than the gaps between observations can never be reached
     * and the condition stays invisible for as long as it lasts.
     *
     * Written non-autoloaded: these flags are read only by the subsystem that
     * owns them, never on every page load.
     *
     * @param string $key Flag name.
     * @param mixed $value Value to store.
     * @return void
     */
    public function setDurableFlag(string $key, $value): void {
        if (!function_exists('update_option')) {
            return;
        }
        switch ($key) {
            case 'abj404_logs_hits_first_stale_detected_at':
                update_option('abj404_logs_hits_first_stale_detected_at', $value, false);
                return;
            case 'abj404_redirects_denorm_reconcile_cursor':
                update_option('abj404_redirects_denorm_reconcile_cursor', $value, false);
                return;
        }
        throw new InvalidArgumentException('Unsupported durable database flag: ' . esc_html($key));
    }

    /**
     * Read a durable flag written by {@see setDurableFlag()}. Durable flags are
     * scalars (a start instant), read past a wrong-shaped object-cache answer.
     *
     * @param string $key Flag name.
     * @return mixed The stored value, or false when unset/unavailable.
     */
    public function getDurableFlag(string $key) {
        if (function_exists('get_option')) {
            return ABJ404_Solution_OptionShapeRead::scalar($key, false);
        }
        return false;
    }

    /**
     * Forget a durable flag, so the next observation starts a fresh measurement.
     *
     * @param string $key Flag name.
     * @return void
     */
    public function deleteDurableFlag(string $key): void {
        if (function_exists('delete_option')) {
            delete_option($key);
        }
    }

    /**
     * Read a runtime flag written by {@see setRuntimeFlag()}.
     *
     * @param string $key Flag name.
     * @return mixed The stored value, or false when unset/unavailable.
     */
    public function getRuntimeFlag(string $key) {
        if (function_exists('get_transient')) {
            return get_transient($key);
        }
        return false;
    }

    /** @var string Notice severity: the plugin cannot do its job until this is resolved. */
    const SEVERITY_ERROR = 'error';

    /** @var string Notice severity: the plugin is still working, but degraded. */
    const SEVERITY_WARNING = 'warning';

    /**
     * Store the plugin DB admin-notice payload as a runtime flag.
     *
     * @param string $type Notice type discriminator (e.g. 'lock_timeout').
     * @param string $message Already translated admin notice message.
     * @param string $guidance Already translated optional remediation guidance.
     * @param string $errorString Underlying MySQL error string (diagnostic).
     * @param string $severity One of the SEVERITY_* constants. Defaults to
     *   SEVERITY_ERROR, which is what every caller predating this argument
     *   meant. A condition the plugin degrades past rather than dies on belongs
     *   at SEVERITY_WARNING: the plugin's own rule is that the site's hosting
     *   having a bad day is not an error, and a red banner for one is the
     *   loudness users have complained about.
     * @return void
     */
    public function setPluginDbNotice(string $type, string $message, string $guidance, string $errorString = '', string $severity = self::SEVERITY_ERROR): void {
        $payload = array(
            'type' => $type,
            'message' => $message,
            'guidance' => $guidance,
            'timestamp' => $this->clock()->now(),
            'error_string' => $errorString,
            'severity' => $severity === self::SEVERITY_WARNING ? self::SEVERITY_WARNING : self::SEVERITY_ERROR,
        );
        $this->setRuntimeFlag('abj404_plugin_db_notice', $payload, self::DB_WRITE_BLOCK_COOLDOWN_SECONDS);
    }

    /**
     * Clear the plugin DB notice only when its current type matches.
     *
     * @param string $type Notice type to match before clearing.
     * @return void
     */
    public function clearPluginDbNoticeIfType(string $type): void {
        $existing = $this->getRuntimeFlag('abj404_plugin_db_notice');
        if (!is_array($existing)) {
            return;
        }
        $currentType = isset($existing['type']) && is_string($existing['type']) ? $existing['type'] : '';
        if ($currentType !== $type) {
            return;
        }
        $this->clearServerSideDbNotice();
    }

    /**
     * Delete the plugin DB notice and reset the server-side-issue flag.
     *
     * @return void
     */
    public function clearServerSideDbNotice(): void {
        if (function_exists('delete_transient')) {
            delete_transient('abj404_plugin_db_notice');
        } elseif (function_exists('delete_option')) {
            delete_option('abj404_plugin_db_notice');
        }
        $this->serverSideIssueNoted = false;
    }

    /**
     * @return bool True when a write-block cooldown is active (disk full or read-only).
     */
    public function isWriteBlockActive(): bool {
        $rawDiskFlag = $this->getRuntimeFlag('abj404_db_disk_full_until');
        $diskUntil = is_scalar($rawDiskFlag) ? (int)$rawDiskFlag : 0;
        $rawReadOnlyFlag = $this->getRuntimeFlag('abj404_db_read_only_until');
        $readOnlyUntil = is_scalar($rawReadOnlyFlag) ? (int)$rawReadOnlyFlag : 0;
        $now = $this->clock()->now();
        return ($diskUntil > $now || $readOnlyUntil > $now);
    }

    /**
     * @return bool True when non-essential DB writes should be skipped (quota
     *   cooldown or write-block active).
     */
    public function shouldSkipNonEssentialDbWrites(): bool {
        return (($this->quotaCooldownChecker)() || $this->isWriteBlockActive());
    }

    /**
     * Record that a server-side DB issue was noted this request. This flag
     * does not authorize clearing a notice after an unrelated query succeeds.
     *
     * @return void
     */
    public function markServerSideIssueNoted(): void {
        $this->serverSideIssueNoted = true;
    }

    /**
     * @return bool Whether a server-side DB issue was noted this request.
     */
    public function isServerSideIssueNoted(): bool {
        return $this->serverSideIssueNoted;
    }

    /**
     * @return bool Whether the stale-notice transient was already checked this request.
     */
    public function isServerSideIssueChecked(): bool {
        return $this->serverSideIssueChecked;
    }

    /**
     * Mark the stale-notice transient as checked for this request.
     *
     * @return void
     */
    public function markServerSideIssueChecked(): void {
        $this->serverSideIssueChecked = true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseNoticeStateHolder::class);
}
