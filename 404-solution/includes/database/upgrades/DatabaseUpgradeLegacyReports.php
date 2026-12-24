<?php
/** Keep expiring legacy report sources readable until their one-time adoption. */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** @phpstan-type AdoptionState array{version: int, complete: bool, option_cursor: string, envelopes: array<string, mixed>} */
final class ABJ404_Solution_DatabaseUpgradeLegacyReports {

    /** Non-autoloaded upgrade receipt and temporary backups, scoped to one site. */
    public const OPTION = 'abj404_legacy_report_adoption';
    private const PREFIX = 'abj404_pending_report_';
    private const BATCH_SIZE = 10;

    /** Whether discovery and transfer completed for this site's legacy queue. */
    public static function isComplete(): bool {
        $state = ABJ404_Solution_OptionShapeRead::arrayValue(self::OPTION);
        return is_array($state) && ($state['complete'] ?? null) === true;
    }

    /**
     * WP-Cron removes an event before dispatching it. Preserve only legacy
     * event removals whose payload has not been copied to durable storage.
     *
     * @param mixed $next Candidate WordPress cron option.
     * @param mixed $previous Current WordPress cron option.
     * @return mixed Candidate option with any unsafely removed events restored.
     */
    public static function preserveRemovedEvents($next, $previous) {
        if (!is_array($next) || !is_array($previous)) {
            return $next;
        }
        $hook = ABJ404_Solution_WordPressRequestHooks::QUEUED_REPORT_HOOK;
        foreach ($previous as $when => $oldHooks) {
            $events = is_array($oldHooks) ? ($oldHooks[$hook] ?? null) : null;
            if (!is_array($events)) {
                continue;
            }
            $hooks = $next[$when] ?? null;
            $hooks = is_array($hooks) ? $hooks : [];
            $remaining = $hooks[$hook] ?? null;
            $remaining = is_array($remaining) ? $remaining : [];
            foreach (array_diff_key($events, $remaining) as $key => $event) {
                $uuid = ABJ404_Solution_WordPressRequestHooks::legacyQueuedReportId($event);
                if ($uuid !== null && !self::preserve($uuid)) {
                    $remaining[$key] = $event;
                    $hooks[$hook] = $remaining;
                    $next[$when] = $hooks;
                }
            }
        }
        return $next;
    }

    /**
     * Preserve one page before adoption and retain the rest for later requests.
     * @return array{envelopes: array<string, mixed>, sources_exhausted: bool}
     */
    public static function capture(): array {
        $state = self::read();
        $cronLimit = intdiv(self::BATCH_SIZE, 2);
        $cronIds = self::cronIds($state['envelopes'], $cronLimit);
        $page = self::optionPage($state['option_cursor'], self::BATCH_SIZE - count($cronIds));

        $captured = [];
        $cleanupFailed = false;
        foreach (array_diff_key($cronIds + $page['ids'], $state['envelopes']) as $uuid => $present) {
            $envelope = self::readTransient($uuid);
            if ($envelope === false) {
                if (!self::removeTransientAndEvent($uuid)) {
                    $cleanupFailed = true;
                }
                continue;
            }
            $captured[$uuid] = $envelope;
        }

        // Save the cursor with its backups so an interruption can only replay a page.
        $cursor = $cleanupFailed ? $state['option_cursor'] : $page['cursor'];
        if ($captured !== [] || $cursor !== $state['option_cursor']) {
            self::update(static function (array $current) use ($captured, $cursor): array {
                $current['envelopes'] += $captured;
                $current['option_cursor'] = $cursor;
                $current['complete'] = false;
                return $current;
            });
        }
        $pending = array_slice($state['envelopes'], 0, self::BATCH_SIZE, true);
        return [
            'envelopes' => $pending + array_slice($captured, 0, self::BATCH_SIZE - count($pending), true),
            'sources_exhausted' => !$cleanupFailed && $page['exhausted'] && count($cronIds) < $cronLimit,
        ];
    }

    /** Remove the original transient, exact legacy event and durable backup. */
    public static function remove(string $uuid): bool {
        if (!self::removeTransientAndEvent($uuid)) {
            return false;
        }
        self::update(static function (array $state) use ($uuid): array {
            unset($state['envelopes'][$uuid]);
            return $state;
        });
        return true;
    }

    /** Record completion after the caller has exhausted both source scans. */
    public static function finish(): void {
        self::update(static function (array $state): array {
            $state['complete'] = $state['envelopes'] === [];
            return $state;
        });
    }

    private static function preserve(string $uuid): bool {
        try {
            // Do not restore a stale copy after another request has deleted
            // the source and released its package adoption hold.
            return ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'),
                static function () use ($uuid): bool {
                    $envelope = self::readTransient($uuid);
                    if ($envelope !== false) {
                        self::backup($uuid, $envelope);
                    }
                    return true;
                },
                static function (): bool {
                    return false;
                }
            );
        } catch (Throwable $failure) {
            ABJ404_Solution_FeedbackTransportLog::log('warn',
                'abj404_transport: legacy cron locator retained (' . get_class($failure) . ' code ' . $failure->getCode() . ').');
            return false;
        }
    }

    /** @param mixed $envelope The legacy transient, including malformed records for rejection. */
    private static function backup(string $uuid, $envelope): void {
        self::update(static function (array $state) use ($uuid, $envelope): array {
            $state['envelopes'] += [$uuid => $envelope];
            $state['complete'] = false;
            return $state;
        });
    }

    /**
     * @param array<string, mixed> $backups Already durable, including cron-only sources.
     * @return array<string, true>
     */
    private static function cronIds(array $backups, int $limit): array {
        $hook = ABJ404_Solution_CronScheduler::HOOK_SEND_QUEUED_REPORT;
        $ids = [];
        $crons = _get_cron_array();
        foreach (is_array($crons) ? $crons : [] as $hooks) {
            $events = is_array($hooks) ? ($hooks[$hook] ?? null) : null;
            foreach (is_array($events) ? $events : [] as $event) {
                $uuid = ABJ404_Solution_WordPressRequestHooks::legacyQueuedReportId($event);
                if ($uuid !== null && !array_key_exists($uuid, $backups)) {
                    $ids[$uuid] = true;
                    if (count($ids) >= $limit) {
                        return $ids;
                    }
                }
            }
        }
        return $ids;
    }

    /** @return array{ids: array<string, true>, cursor: string, exhausted: bool} */
    private static function optionPage(string $after, int $limit): array {
        $prefix = '_transient_' . self::PREFIX;
        $db = ABJ404_Solution_ServiceLocator::get('db_core');
        $result = $db->queryAndGetResults(
            'SELECT option_name FROM {wp_options} WHERE option_name LIKE %s AND option_name > %s '
            . 'ORDER BY option_name LIMIT %d',
            ['query_params' => [addcslashes($prefix, '\\_%') . '%', $after, $limit]]
        );
        $rows = $result['rows'] ?? null;
        if (($result['query_succeeded'] ?? false) !== true || !is_array($rows)) {
            throw self::storageFailure('legacy_transient_scan_failed');
        }
        $ids = [];
        $last = $after;
        foreach ($rows as $row) {
            $name = is_array($row) ? ($row['option_name'] ?? null) : null;
            if (!is_string($name) || $name === '') {
                throw self::storageFailure('legacy_transient_scan_invalid_row');
            }
            $last = $name;
            if (strpos($name, $prefix) === 0) {
                $uuid = substr($name, strlen($prefix));
                if (ABJ404_Solution_WordPressRequestHooks::isLegacyQueuedReportId($uuid)) {
                    $ids[$uuid] = true;
                }
            }
        }
        $exhausted = count($rows) < $limit;
        return ['ids' => $ids, 'cursor' => $exhausted ? '' : $last, 'exhausted' => $exhausted];
    }

    /** @return mixed The transient, or false when it expired or does not exist. */
    private static function readTransient(string $uuid) {
        $key = self::PREFIX . $uuid;
        $envelope = get_transient($key);
        if ($envelope !== false || !wp_using_ext_object_cache()) {
            return $envelope;
        }
        // An object-cache configuration change can hide live database transients.
        $expires = get_option('_transient_timeout_' . $key, 0);
        return ABJ404_Solution_ExactInteger::readOr($expires, 0, 0) > ABJ404_Solution_ServiceLocator::clock()->now()
            ? get_option('_transient_' . $key, false) : false;
    }

    private static function removeTransientAndEvent(string $uuid): bool {
        $key = self::PREFIX . $uuid;
        delete_transient($key);
        if (wp_using_ext_object_cache()) {
            delete_option('_transient_' . $key);
            delete_option('_transient_timeout_' . $key);
        }
        if (self::readTransient($uuid) !== false || get_option('_transient_' . $key, false) !== false) {
            return false;
        }
        $hook = ABJ404_Solution_CronScheduler::HOOK_SEND_QUEUED_REPORT;
        wp_clear_scheduled_hook($hook, [$uuid]);
        return wp_next_scheduled($hook, [$uuid]) === false;
    }

    /** @return AdoptionState */
    private static function read(): array {
        $row = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::OPTION);
        if ($row['status'] === 'failed') {
            throw self::storageFailure('legacy_backup_read_failed');
        }
        return self::decode($row['status'] === 'found' ? $row['value'] : null);
    }

    /** @param callable(AdoptionState): AdoptionState $change */
    private static function update(callable $change): void {
        $result = ABJ404_Solution_OptionRowCompareAndSwap::update([
            'optionName' => self::OPTION,
            'compute' => static fn(?string $raw): string => serialize($change(self::decode($raw))),
        ]);
        if (!in_array($result, [
            ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED,
            ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED,
        ], true)) {
            throw self::storageFailure('legacy_backup_write_' . sanitize_key($result));
        }
    }

    /** @return AdoptionState */
    private static function decode(?string $raw): array {
        if ($raw === null) {
            return ['version' => 1, 'complete' => false, 'option_cursor' => '', 'envelopes' => []];
        }
        $state = @unserialize($raw, ['allowed_classes' => [stdClass::class]]);
        if (!is_array($state) || ($state['version'] ?? null) !== 1 || !is_bool($state['complete'] ?? null)
            || !is_array($state['envelopes'] ?? null)) {
            throw self::storageFailure('legacy_backup_invalid');
        }
        $envelopes = [];
        foreach ($state['envelopes'] as $uuid => $envelope) {
            if (!is_string($uuid) || !ABJ404_Solution_WordPressRequestHooks::isLegacyQueuedReportId($uuid)) {
                throw self::storageFailure('legacy_backup_invalid_uuid');
            }
            $envelopes[$uuid] = $envelope;
        }
        $cursor = $state['option_cursor'] ?? '';
        if (!is_string($cursor)) {
            throw self::storageFailure('legacy_backup_invalid_cursor');
        }
        return ['version' => 1, 'complete' => $state['complete'], 'option_cursor' => $cursor, 'envelopes' => $envelopes];
    }

    private static function storageFailure(string $code): ABJ404_Solution_FeedbackReportError {
        return new ABJ404_Solution_FeedbackReportError(
            $code, 'The legacy report source could not be moved safely.', 'Check the site options and cron storage.'
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeLegacyReports::class);
}
