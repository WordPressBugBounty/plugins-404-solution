<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Single-key bookkeeping writes into the stored settings row
 * (`abj404_settings`), and the deferral of those writes while the site's first
 * settings snapshot is being built.
 *
 * Logging infrastructure persists its own metadata keys (debug-file key,
 * last-sent-line counter) and a few cadence timestamps through here. The write
 * is a byte-level compare-and-swap that bypasses the storage write contract,
 * native option hooks and the runtime logger, so it can never re-enter the
 * settings pipeline. It never creates an absent settings row: the full
 * initializer is the sole creator. A bookkeeping write that arrives while that
 * initializer is running is queued and written once the complete snapshot is
 * published, so it cannot be overwritten by, or overwrite, the initial row.
 *
 * Warnings go only to the inert abj404_logPhpFallback() error-log sink,
 * because the runtime logger reads settings to find its log file.
 */
final class ABJ404_Solution_SettingsBookkeepingWriter {

    /** @var array<string, array{pending:array<string,mixed>, defer:bool}> Shared first-read state per site. */
    private static $initializationContexts = array();

    /**
     * Write one bookkeeping key, or queue it while this site's first settings
     * snapshot is being built.
     *
     * @param string $key Setting key inside abj404_settings.
     * @param mixed $value Value to store.
     * @return bool False when the key was refused; true when the write was
     *         attempted or queued, so the caller must drop its cached options.
     */
    public static function set(string $key, $value): bool {
        if (!self::canWriteKey($key)) {
            return false;
        }
        $contextKey = self::siteContextKey();
        if (isset(self::$initializationContexts[$contextKey]['defer'])
            && self::$initializationContexts[$contextKey]['defer'] === true) {
            self::$initializationContexts[$contextKey]['pending'][$key] = $value;
            return true;
        }
        self::write($key, $value);
        return true;
    }

    /**
     * Replace one bookkeeping value only while it matches the expected value.
     * A missing key matches null. This write runs immediately and succeeds only when it changes the row.
     *
     * @param array{expected:mixed, replacement:mixed} $change
     * @return bool Whether this call changed the stored value.
     */
    public static function compareAndSwap(string $key, array $change): bool {
        return self::canWriteKey($key) && self::write(
            $key,
            $change['replacement'],
            static fn($stored): bool => $stored === $change['expected']
        );
    }

    private static function canWriteKey(string $key): bool {
        if ($key === 'dest404page' || $key === 'dest404_behavior') {
            abj404_logPhpFallback('service-resolution-fallback', 'Raw bookkeeping writer refused destination setting ' . $key . '.');
            return false;
        }
        if ($key === '') {
            abj404_logPhpFallback('service-resolution-fallback', 'Raw bookkeeping writer refused an empty key.');
            return false;
        }
        return true;
    }

    /**
     * The value stored for an identifier key, creating it only when the database confirms none is stored.
     *
     * An identifier that names stored data (the debug log's file key) must keep the value it has: WordPress answers a
     * failed option read with the default, so "no key in what I read" can mean the database could not be read. This
     * reads the stored bytes itself, past the option cache, and decides inside the one compare-and-swap that saves the
     * new value: a usable stored value is kept and never replaced, a row that holds none gets the candidate, and a read
     * the database refused creates and saves nothing (it throws). An absent settings row is not created here; the
     * candidate is then used for this request only, as with {@see set()}.
     *
     * @param array{key:string, candidate:string, isUsable:callable(mixed):bool} $ensure
     * @return string The stored value, or the candidate when it was just stored (or no row exists yet).
     * @throws ABJ404_Solution_StoredSettingsUnreadableException When the stored row could not be read or the write was not confirmed.
     */
    public static function ensure(array $ensure): string {
        $contextKey = self::siteContextKey();
        if (isset(self::$initializationContexts[$contextKey]['defer'])
            && self::$initializationContexts[$contextKey]['defer'] === true) {
            return self::ensureWhileInitializing($contextKey, $ensure);
        }
        $key = $ensure['key'];
        $candidate = $ensure['candidate'];
        $isUsable = $ensure['isUsable'];
        $kept = null;
        $result = ABJ404_Solution_OptionRowCompareAndSwap::update(array(
            'optionName' => 'abj404_settings',
            'compute' => static function (?string $current) use ($key, $candidate, $isUsable, &$kept): ?string {
                $kept = null;
                if ($current === null) {
                    return null;
                }
                $raw = @unserialize($current, array('allowed_classes' => false));
                if (!is_array($raw)) {
                    return null;
                }
                if (array_key_exists($key, $raw) && is_string($raw[$key]) && $isUsable($raw[$key])) {
                    $kept = $raw[$key];
                    return null;
                }
                $raw[$key] = $candidate;
                return serialize($raw);
            },
        ));
        if ($result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED) {
            return $candidate;
        }
        if ($result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED) {
            return $kept ?? $candidate;
        }
        $refusal = 'The stored value of ' . \esc_html($key) . ' was not confirmed, so none was created';
        throw $result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_CONTENDED
            ? ABJ404_Solution_StoredSettingsUnreadableException::contended($refusal)
            : ABJ404_Solution_StoredSettingsUnreadableException::unavailable($refusal);
    }

    /**
     * {@see ensure()} while this site's first settings snapshot is being built: a stored value is still kept, and a
     * value this request already queued is reused, so the key written when the snapshot is published is the one used.
     *
     * @param string $contextKey
     * @param array{key:string, candidate:string, isUsable:callable(mixed):bool} $ensure
     * @return string
     * @throws ABJ404_Solution_StoredSettingsUnreadableException When the stored row could not be read.
     */
    private static function ensureWhileInitializing(string $contextKey, array $ensure): string {
        $key = $ensure['key'];
        $queued = self::$initializationContexts[$contextKey]['pending'][$key] ?? null;
        if (is_string($queued) && $ensure['isUsable']($queued)) {
            return $queued;
        }
        $row = ABJ404_Solution_OptionRowCompareAndSwap::readResult('abj404_settings');
        if ($row['status'] === 'failed') {
            throw ABJ404_Solution_StoredSettingsUnreadableException::unavailable(
                'The settings row could not be read, so no value of ' . \esc_html($key) . ' was created'
            );
        }
        $raw = $row['status'] === 'found' ? @unserialize($row['value'], array('allowed_classes' => false)) : false;
        if (is_array($raw) && isset($raw[$key]) && is_string($raw[$key]) && $ensure['isUsable']($raw[$key])) {
            return $raw[$key];
        }
        self::$initializationContexts[$contextKey]['pending'][$key] = $ensure['candidate'];
        return $ensure['candidate'];
    }

    /** @return string Stable site identity shared by resolver instances in this request. */
    public static function siteContextKey(): string {
        global $wpdb;
        $blogId = function_exists('get_current_blog_id') ? (int)get_current_blog_id() : 1;
        $prefix = is_object($wpdb) && isset($wpdb->prefix) ? (string)$wpdb->prefix : '';
        return $blogId . ':' . $prefix;
    }

    /** Whether this site's first settings snapshot is currently being built. */
    public static function hasInitializationContext(string $contextKey): bool {
        return isset(self::$initializationContexts[$contextKey]);
    }

    /** Start deferring bookkeeping writes for this site until the first snapshot is published. */
    public static function beginInitializationContext(string $contextKey): void {
        if (isset(self::$initializationContexts[$contextKey])) {
            return;
        }
        self::$initializationContexts[$contextKey] = array('pending' => array(), 'defer' => true);
    }

    /**
     * Overlay the queued bookkeeping values onto the options being published.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public static function applyPendingBookkeeping(string $contextKey, array $options): array {
        foreach (self::$initializationContexts[$contextKey]['pending'] ?? array() as $key => $value) {
            $options[$key] = $value;
        }
        return $options;
    }

    /**
     * End the deferral. When the first snapshot was published, the queued
     * writes land now, on top of it.
     *
     * @param callable(): void $invalidateCache Discard runtime snapshots after each attempted write.
     * @return void
     */
    public static function finishInitializationContext(string $contextKey, bool $published, callable $invalidateCache): void {
        if (!isset(self::$initializationContexts[$contextKey])) {
            return;
        }
        if ($published) {
            self::$initializationContexts[$contextKey]['defer'] = false;
            $pending = self::$initializationContexts[$contextKey]['pending'];
            self::$initializationContexts[$contextKey]['pending'] = array();
            foreach ($pending as $key => $value) {
                self::write($key, $value);
                // A later full getOptions() must re-read the row rather than serve
                // a snapshot taken before this raw CAS.
                $invalidateCache();
            }
        }
        unset(self::$initializationContexts[$contextKey]);
    }

    /**
     * @param mixed $value
     * @param (callable(mixed): bool)|null $onlyWhile
     */
    private static function write(string $key, $value, ?callable $onlyWhile = null): bool {
        $result = ABJ404_Solution_OptionRowCompareAndSwap::update(array(
            'optionName' => 'abj404_settings',
            'compute' => static function (?string $current) use ($key, $value, $onlyWhile): ?string {
                // A bookkeeping write must never become the creator of the
                // settings row. Only the full initializer may establish the
                // row; returning null also closes the delete-between-read-and-
                // write race because OptionRowCompareAndSwap re-evaluates this
                // closure against the latest bytes on every attempt.
                if ($current === null) {
                    return null;
                }
                $raw = @unserialize($current, array('allowed_classes' => false));
                if (!is_array($raw) || ($onlyWhile !== null && !$onlyWhile($raw[$key] ?? null))) {
                    return null;
                }
                $raw[$key] = $value;
                return serialize($raw);
            },
        ));
        if ($result !== ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED
            && $result !== ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED) {
            abj404_logPhpFallback('service-resolution-fallback', 'Raw bookkeeping write was not confirmed for key ' . $key . '.');
        }
        return $result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsBookkeepingWriter::class);
}
