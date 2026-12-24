<?php
/** Configure the shared runtime for 404 Solution. Missing job sections are disabled. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Runtime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\SiteContext;
use ABJ404_Solution_CronScheduler as CronScheduler;
use ABJ404_Solution_NetworkMaintenanceContinuation as NetworkMaintenance;
use ABJ404_Solution_StatusCountsRefreshCoordinator as StatusCounts;

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('ABJ404_REPORT_ENDPOINT_DEFAULTS')) {
    define('ABJ404_REPORT_ENDPOINT_DEFAULTS', [
        'origin' => 'https://404solution.ajexperience.com',
        'path' => '/api/v1/reports',
    ]);
}
if (!defined('ABJ404_REPORT_ENDPOINT')) {
    define('ABJ404_REPORT_ENDPOINT', ABJ404_REPORT_ENDPOINT_DEFAULTS['origin'] . ABJ404_REPORT_ENDPOINT_DEFAULTS['path']);
}

if (!function_exists('abj404_report_consent')) {
    /** Read the exact current setting at each sending boundary. */
    function abj404_report_consent(): bool {
        try {
            $snapshot = ABJ404_Solution_SettingsOptionWriter::readSnapshot();
            if ($snapshot['status'] !== 'found') {
                return false;
            }
            $settings = @unserialize($snapshot['value'], ['allowed_classes' => false]);
            if (!is_array($settings)) {
                abj404_logPhpFallback('early-boot', '[SHARED_RUNTIME_CONSENT_INVALID] Diagnostics consent row is unreadable.');
                return false;
            }
            return in_array($settings['send_error_logs'] ?? null, ['1', 1, true], true);
        } catch (Throwable $cause) {
            abj404_logPhpFallback('early-boot', '[SHARED_RUNTIME_CONSENT_FAILED] Could not read diagnostics consent ('
                . get_class($cause) . ' code ' . $cause->getCode() . ').');
            return false;
        }
    }
}

if (!class_exists(Runtime::class)) {
    return [];
}

$abj404_signer = new ABJ404_Solution_BearerGzipSigner();
$abj404_log_service = static function (): ABJ404_Solution_Logging {
    if (function_exists('abj404_init_services') || function_exists('abj_404_solution_init_services')) {
        return ABJ404_Solution_ServiceLocator::get('logging');
    }
    // Capture is registered before Loader. Loading the container in this path
    // also makes the optional lookups used by LoggingStateStore available.
    $registered = ABJ404_Solution_ServiceContainer::safeGet('logging');
    $logger = ABJ404_Solution_Logging::peekInstance() ?? $registered;
    return $logger instanceof ABJ404_Solution_Logging
        ? $logger : ABJ404_Solution_Logging::createForContainer();
};
$abj404_log_name = defined('WP_UNINSTALL_PLUGIN')
    ? [ABJ404_Solution_DebugLogFileStore::class, 'storedFilename']
    : static fn (): string => $abj404_log_service()->getDebugFilename();

// Admin rules go with redirects, recorded traffic with logs, and derived data with cache.
$abj404_table_categories = [
    'abj404_redirects' => 'redirects',
    'abj404_redirect_intents' => 'redirects',
    'abj404_redirect_conditions' => 'redirects',
    'abj404_engine_profiles' => 'redirects',
    'abj404_logsv2' => 'logs',
    'abj404_logs' => 'logs',
    'abj404_lookup' => 'logs',
    'abj404_permalink_cache' => 'cache',
    'abj404_ngram_cache' => 'cache',
    'abj404_spelling_cache' => 'cache',
    'abj404_view_cache' => 'cache',
    'abj404_logs_hits' => 'cache',
    'abj404_logs_hits_temp' => 'always',
    'abj404_logs_hits_preagg' => 'always',
    'abj404_stats_dimensions' => 'cache',
    'abj404_stats_buckets' => 'cache',
];
$abj404_preferences_option = ABJ404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES;
$abj404_high_water_option = ABJ404_Solution_SchemaHighWaterMark::OPTION;
$abj404_option_namespace = [
    'prefixes' => ['abj404_', '_site_transient_abj404_', '_site_transient_timeout_abj404_'],
    'exclude' => ['abj404_lm_', '_site_transient_abj404_lm_', '_site_transient_timeout_abj404_lm_'],
];

// A request that began on a release before a method existed keeps that release's class in memory after an update
// swapped the files, and this file is the new one. Each job below asks first and does nothing for now (a later request
// runs it on the new classes) rather than fatal on a method the held class lacks. A class that cannot be inspected
// counts as lacking it. Delete the asks with 4.4.3 update support.
$abj404_lacks = static function (string $class, string $method): bool {
    if (!class_exists($class)) {
        return true;
    }
    $held = new ReflectionClass($class);
    return !$held->hasMethod($method) || !$held->getMethod($method)->isPublic();
};
$abj404_nothing_yet = ['complete' => false, 'progressed' => false];

// Resolve each job's lock key inside its recovery callback, after the job is admitted.
$abj404_with_cron_lease = static fn(string $key, callable $run): bool =>
    !$abj404_lacks(ABJ404_Solution_SynchronizationUtils::class, 'withLease')
    && ABJ404_Solution_ServiceLocator::get('sync_utils')->withLease($key, $run);
$abj404_upgrades = static fn() => ABJ404_Solution_ServiceLocator::get('database_upgrades')->components();
$abj404_min_log_id = static fn() => $abj404_lacks(ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill::class, 'minLogIdRecovery')
    ? null : $abj404_upgrades()->addedColumnBackfillUpgrade()->minLogIdRecovery();
$abj404_gsc_slice = static fn(float $deadline): array =>
    $abj404_lacks(ABJ404_Solution_GscSearchAnalyticsClient::class, 'runFetchSlice') ? $abj404_nothing_yet
    : (new ABJ404_Solution_GoogleSearchConsole($abj404_log_service()))->searchAnalytics()->runFetchSlice($deadline);

$abj404_status_event = static fn(string $scope): array => [
    'hook' => CronScheduler::HOOK_REFRESH_STATUS_COUNTS, 'kind' => 'single', 'args' => [$scope],
    'lock' => static fn(callable $run): bool => $abj404_with_cron_lease('status_counts_refresh_' . $scope, $run),
    'slice' => static fn(float $deadline): array =>
        $abj404_lacks(ABJ404_Solution_ViewReadService::class, 'recoverStatusCounts') ? $abj404_nothing_yet
        : ABJ404_Solution_ServiceLocator::get('view_read_service')->recoverStatusCounts($scope, $deadline),
];

$abj404_network_ready = !$abj404_lacks(NetworkMaintenance::class, 'hooks');
$abj404_network_hooks = [
    CronScheduler::HOOK_NETWORK_ACTIVATION,
    CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND,
    CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND,
];
$abj404_network_event = static fn(string $hook, callable $write): array => [
    'hook' => $hook, 'kind' => 'single', 'args' => [], 'write' => $write,
    // A stored background wake can be the sole record of intent when the writer found the lease busy.
    'pending' => static fn(): bool => true,
    // abj404-update-window-unreachable: cron admission excludes network hooks when the held class predates hooks()
    'wanted' => static fn(): bool => NetworkMaintenance::hasPending($hook),
    'lock' => static fn(callable $run): bool =>
        $abj404_with_cron_lease(ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY, $run),
    // abj404-update-window-unreachable: cron admission excludes network hooks when the held class predates hooks()
    'slice' => static fn(float $deadline): array => NetworkMaintenance::recover($hook, $deadline),
];

return [
    'slug' => '404-solution',
    'version' => ABJ404_VERSION,
    'scopePaths' => [dirname(__DIR__)],
    'tablePrefix' => 'lowercase',
    'consent' => 'abj404_report_consent',
    'log' => [
        'directory' => static function (): string {
            return ABJ404_Solution_RoutineLoggingBridge::traceAuthorized(
                'path_resolution',
                'path_resolution',
                static fn(): string => rtrim(ABJ404_Solution_UploadsDirectory::path(), '/\\')
            );
        },
        'basename' => $abj404_log_name,
        'rotation' => [
            'maxBytes' => ABJ404_Solution_DebugLogFileStore::MAX_DEBUG_FILE_BYTES,
            'keep' => 1,
            'archiveName' => static function (int $number) use ($abj404_log_name): string {
                return $abj404_log_name() . '_old.txt';
            },
            'onRotated' => static function () use ($abj404_log_service): void {
                $abj404_log_service()->removeLastSentErrorLineFromDatabase();
            },
        ],
        'dbFallbackOption' => [
            'name' => ABJ404_Solution_LogFallbackStore::OPTION,
            'versionKey' => 'v',
        ],
        'redactor' => ['redactIps' => true],
    ],
    'capture' => [
        // Held from boot and released at shutdown, so an out-of-memory fatal can still be recorded.
        'reserveBytes' => 262144,
        // The crash beacon lives in the plugin's uploads directory, which survives a plugin update.
        'beaconFile' => ['ABJ404_Solution_SharedCapture', 'beaconFile'],
        'beaconContext' => ['ABJ404_Solution_SharedCapture', 'beaconContext'],
        'phpErrorPolicy' => ['ABJ404_Solution_SharedCapture', 'phpErrorPolicy'],
        'failureFrame' => ['ABJ404_Solution_SharedCapture', 'failureFrame'],
    ],
    // Session locks are named abj404:<hash of database, table prefix and logical name>; cross-request leases are option
    // rows named abj404_lease_<logical name>, inside the abj404_ prefix the uninstall already removes.
    'locks' => [
        'namespace' => 'abj404',
        'leasePrefix' => ABJ404_Solution_SharedLocks::LEASE_PREFIX,
    ],
    'cron' => [
        'admit' => static function (string $hook, string $kind) use ($abj404_network_hooks, $abj404_network_ready): bool {
            if ($kind === 'front') {
                return in_array($hook, [CronScheduler::HOOK_CLEANUP, CronScheduler::HOOK_GSC_FETCH], true);
            }
            if ($kind !== 'admin' || !ABJ404_Solution_RequestKind::isAdminPageRender()
                || ABJ404_Solution_CoreAdminListRequest::isRequested()
                || !ABJ404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) {
                return false;
            }
            return !in_array($hook, $abj404_network_hooks, true) || ($abj404_network_ready && is_multisite() && is_main_site() && is_super_admin());
        },
        'names' => [
            'stallOption' => ABJ404_Solution_CronDispatchStallEvidence::OPTION,
            'cooldownTransient' => 'abj404_admin_continuation_cooldowns',
            'recoveryAction' => 'abj404_cron_recovery',
            'leasePass' => 'cron_pass',
            'leaseRearm' => 'cron_rearm',
        ],
        'writeStall' => static function (array $record): void {
            update_option('abj404_cron_dispatch_stall_observed', $record, false);
        },
        'writeCooldown' => static function (array $record, int $ttl): void {
            if ($record !== array()) {
                set_transient('abj404_admin_continuation_cooldowns', $record, $ttl);
            }
        },
        'subscribeRecovery' => static function (callable $accept): void {
            ABJ404_Solution_GuardedHooks::addAction('wp_ajax_abj404_cron_recovery', $accept, 10, 0);
            ABJ404_Solution_GuardedHooks::addAction('wp_ajax_nopriv_abj404_cron_recovery', $accept, 10, 0);
        },
        'events' => [
            // Recurring writers re-arm the configured empty tuple, including stale occurrences at that cron key.
            [
                'hook' => CronScheduler::HOOK_CLEANUP, 'kind' => 'recurring', 'schedule' => 'daily', 'args' => [],
                'write' => static fn(int $when, array $args, string $schedule) =>
                    wp_schedule_event($when, $schedule, 'abj404_cleanupCronAction', [], true),
                'first' => static fn(): int => $abj404_lacks(CronScheduler::class, 'dailyWindowTimestamp')
                    ? ABJ404_Solution_ServiceLocator::clock()->now() : CronScheduler::dailyWindowTimestamp(0, 5),
            ],
            [
                'hook' => CronScheduler::HOOK_GSC_FETCH, 'kind' => 'recurring', 'schedule' => 'daily', 'args' => [],
                'write' => static fn(int $when, array $args, string $schedule) =>
                    wp_schedule_event($when, $schedule, 'abj404_gsc_fetch_cron', [], true),
                'first' => static fn(): int => $abj404_lacks(CronScheduler::class, 'dailyWindowTimestamp')
                    ? ABJ404_Solution_ServiceLocator::clock()->now() : CronScheduler::dailyWindowTimestamp(1, 4),
                'lock' => static fn(callable $run): bool => $abj404_with_cron_lease(ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS, $run),
                'slice' => $abj404_gsc_slice,
            ],
            [
                'hook' => CronScheduler::HOOK_GSC_BACKGROUND_REFRESH, 'kind' => 'single', 'args' => [],
                'lock' => static fn(callable $run): bool => $abj404_with_cron_lease(ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS, $run),
                'slice' => $abj404_gsc_slice,
            ],
            [
                'hook' => CronScheduler::HOOK_SEND_DIGEST, 'kind' => 'recurring', 'schedule' => 'daily', 'args' => [],
                'write' => static fn(int $when, array $args, string $schedule) =>
                    wp_schedule_event($when, $schedule, 'abj404_send_digest', [], true),
                'first' => static fn(): int => ABJ404_Solution_ServiceLocator::clock()->now(),
                'wanted' => static fn(): bool => !$abj404_lacks(ABJ404_Solution_EmailDigest::class, 'hasDigestSchedule')
                    && ABJ404_Solution_EmailDigest::hasDigestSchedule(),
            ],
            [
                'hook' => CronScheduler::HOOK_LOGSV2_MIN_LOG_ID_BACKFILL, 'kind' => 'single', 'args' => [],
                'lock' => static function (callable $run) use ($abj404_min_log_id): bool {
                    $recovery = $abj404_min_log_id();
                    return $recovery !== null && $recovery->withLock($run);
                },
                'slice' => static function (float $deadline) use ($abj404_min_log_id, $abj404_nothing_yet): array {
                    $recovery = $abj404_min_log_id();
                    return $recovery === null ? $abj404_nothing_yet : $recovery->runUntil($deadline);
                },
            ],
            [
                'hook' => CronScheduler::HOOK_REPAIR_ADMIN_TABLES, 'kind' => 'single', 'args' => [],
                'lock' => static fn(callable $run): bool =>
                    $abj404_with_cron_lease(ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS, $run),
                'slice' => static fn(float $deadline): array => $abj404_lacks(ABJ404_Solution_DatabaseUpgradeSelfHeal::class, 'recoverAdminTables')
                    ? $abj404_nothing_yet : $abj404_upgrades()->selfHealUpgrade()->recoverAdminTables($deadline),
            ],
            [
                'hook' => CronScheduler::HOOK_LEGACY_PAGE_RECOVERY, 'kind' => 'single', 'args' => [],
                'lock' => static fn(callable $run): bool => $abj404_with_cron_lease('legacy_page_recovery', $run),
                'slice' => static fn(float $deadline): array => $abj404_lacks(ABJ404_Solution_LegacySuggestionPageRecovery::class, 'continueUntil')
                    ? $abj404_nothing_yet : (new ABJ404_Solution_LegacySuggestionPageRecovery())->continueUntil($deadline),
            ],
            [
                'hook' => CronScheduler::HOOK_REPAIR_COLLATIONS, 'kind' => 'single', 'args' => [],
                'lock' => static fn(callable $run): bool =>
                    $abj404_with_cron_lease(ABJ404_Solution_QueuedCollationRepair::LOCK_KEY, $run),
                'slice' => static function (float $deadline) use ($abj404_upgrades): array {
                    if (ABJ404_Solution_ResponseDetach::availableFunction() === ABJ404_Solution_ResponseDetach::FUNCTION_NONE) {
                        return ['complete' => false, 'progressed' => false];
                    }
                    $outcome = $abj404_upgrades()->collationDriftUpgrade()->correctCollations($deadline);
                    return ['complete' => $outcome['complete'], 'progressed' => $outcome['progressed'] || $outcome['complete']];
                },
            ],
            [
                'hook' => CronScheduler::HOOK_UPDATE_PERMALINK_CACHE, 'kind' => 'single',
                'lock' => static fn(callable $run): bool =>
                    $abj404_with_cron_lease(ABJ404_Solution_BackgroundLockNames::PERMALINK_CACHE_UPDATE, $run),
                'slice' => static fn(float $deadline, array $args): array =>
                    $abj404_lacks(ABJ404_Solution_PermalinkCache::class, 'recoverQueuedRebuild') ? $abj404_nothing_yet
                    : ABJ404_Solution_ServiceLocator::get('permalink_cache')->recoverQueuedRebuild($args, $deadline),
            ],
            [
                'hook' => CronScheduler::HOOK_REDIRECTS_DENORM_RECONCILE_RESUME, 'kind' => 'single',
                'lock' => static fn(callable $run): bool => $abj404_with_cron_lease('redirects_denorm_reconcile', $run),
                'slice' => static fn(float $deadline, array $args): array =>
                    $abj404_lacks(ABJ404_Solution_DatabaseUpgradeDailyMaintenance::class, 'recoverNightlyReconcile') ? $abj404_nothing_yet
                    : $abj404_upgrades()->dailyMaintenanceUpgrade()->recoverNightlyReconcile($args, $deadline),
            ],
            $abj404_status_event(StatusCounts::SCOPE_REDIRECTS),
            $abj404_status_event(StatusCounts::SCOPE_CAPTURED),
            $abj404_status_event(StatusCounts::SCOPE_HIGH_IMPACT),
            $abj404_network_event(CronScheduler::HOOK_NETWORK_ACTIVATION,
                static fn(int $when, array $args) => wp_schedule_single_event($when, 'abj404_network_activation_hook', [], true)),
            $abj404_network_event(CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND,
                static fn(int $when, array $args) => wp_schedule_single_event($when, 'abj404_network_activation_background', [], true)),
            $abj404_network_event(CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND,
                static fn(int $when, array $args) => wp_schedule_single_event($when, 'abj404_network_upgrade_background', [], true)),
        ],
    ],
    'sending' => [
        'stores' => [
            // The last post-response drain on deactivation serves the survey first.
            // The codec fixes the exact uninstall payload when the answer is stored, because delivery
            // refuses a report whose bytes change between attempts.
            Report::KIND_SURVEY => [
                'layout' => 'single_option', 'names' => ['option' => 'abj404_survey_outbox'], 'maxItems' => 20,
                'codec' => new ABJ404_Solution_SurveyRecordCodec(),
            ],
            Report::KIND_ERROR => ['layout' => 'single_option', 'names' => ['option' => 'abj404_error_outbox'], 'maxItems' => 50],
            Report::KIND_USAGE => ['layout' => 'single_option', 'names' => ['option' => 'abj404_usage_outbox'], 'maxItems' => 5],
            Report::KIND_SUPPORT => ['layout' => 'single_option', 'names' => ['option' => 'abj404_support_outbox'], 'maxItems' => 20],
        ],
        'groupBy' => 'fingerprint',
        'perFingerprintPerDay' => 1,
        'cronHook' => ABJ404_Solution_CronScheduler::HOOK_SEND_QUEUED_REPORT,
        'writeDrain' => static fn(int $when, array $args) =>
            wp_schedule_single_event($when, 'abj404_send_queued_report', [], true),
        'subscribeDrain' => static function (callable $drain): void {
            ABJ404_Solution_GuardedHooks::addAction('abj404_send_queued_report', $drain, 10, 0);
        },
        'signer' => $abj404_signer,
        'projector' => new ABJ404_Solution_FeedbackPayloadProjector(),
        'bearer' => new ABJ404_Solution_SiteBearerToken(),
        'attemptHooks' => new ABJ404_Solution_SiteIdentityHooks($abj404_signer),
        'jsonFlags' => 0,
        'timeoutSeconds' => 10,
        'retryStatuses' => [401],
    ],
    // The deactivation dialog on the Plugins screen. The three callables run when the dialog renders,
    // after the text domain has loaded, never while this array is built.
    'survey' => [
        'reasons' => [ABJ404_Solution_DeactivationSurveyCopy::class, 'reasons'],
        'extraFields' => [ABJ404_Solution_DeactivationSurveyCopy::class, 'extraFields'],
        'strings' => [ABJ404_Solution_DeactivationSurveyCopy::class, 'strings'],
        // An in-flight request may still have the previous release's action registry loaded.
        'ajaxAction' => 'abj404_save_uninstall_prefs',
        'subscribeSubmit' => static function (callable $handler): void {
            ABJ404_Solution_GuardedHooks::addAction('wp_ajax_abj404_save_uninstall_prefs', $handler, 10, 0);
        },
        'scriptHandle' => 'abj404_survey_script',
        'enqueueScript' => static function (string $src, array $deps, string $version): void {
            wp_enqueue_script('abj404_survey_script', $src, $deps, $version, true);
        },
        'enqueueStyle' => static function (string $src, array $deps, string $version): void {
            wp_enqueue_style('abj404_survey_style', $src, $deps, $version);
        },
        'onExtras' => [ABJ404_Solution_UninstallPreferencesSaver::class, 'save'],
        'screens' => [SurveySection::SITE_SCREEN, SurveySection::NETWORK_SCREEN],
        'deferAttempt' => true,
    ],
    'uninstall' => [
        'identity' => ['mainFiles' => ['404-solution.php'], 'textDomains' => ['404-solution'], 'match' => 'either'],
        'categories' => ['redirects' => false, 'logs' => false, 'cache' => true],
        'choice' => static function (SiteContext $site) use ($abj404_preferences_option): ?array {
            $stored = ABJ404_Solution_OptionShapeRead::arrayValue($abj404_preferences_option);
            if (!is_array($stored) && $site->networkId > 0) {
                $stored = ABJ404_Solution_OptionShapeRead::networkArrayValue($abj404_preferences_option, false, $site->networkId);
            }
            if (!is_array($stored)) {
                return null;
            }
            $choice = ABJ404_Solution_StorageOptionContracts::normalizeForRead($abj404_preferences_option, $stored);
            return ['redirects' => $choice['delete_redirects'], 'logs' => $choice['delete_logs'], 'cache' => $choice['delete_cache']];
        },
        'tables' => [
            'names' => array_keys($abj404_table_categories),
            'prefixes' => ['abj404_'],
            'exclude' => ['abj404_lm_'],
            'categoryOf' => $abj404_table_categories,
        ],
        'options' => [
            'names' => ['admin_notification_last_sent'],
            'prefixes' => array_merge($abj404_option_namespace['prefixes'], [
                ABJ404_Solution_SameSiteRequestRegistry::OPTION_PREFIX,
                ABJ404_Solution_SameSiteRequestRegistry::PENDING_PREFIX,
                ABJ404_Solution_SameSiteRequestRegistry::RETIRED_PREFIX,
            ]),
            'exclude' => $abj404_option_namespace['exclude'],
            'category' => 'always',
            'categoryOf' => [
                $abj404_high_water_option => 'all',
                $abj404_preferences_option => 'all',
                'abj404_visitor_ip_key' => 'logs',
            ],
            // The schema mark protects retained tables and the preference authorizes a retry.
            'last' => [$abj404_high_water_option, $abj404_preferences_option],
        ],
        'transients' => ['prefixes' => ['abj404_'], 'exclude' => ['abj404_lm_']],
        'cron' => array_merge(CronScheduler::registeredHooks(), ['abj404_updatePermalinkCache', 'abj404_cleanupCron']),
        'posts' => [
            'types' => ['page'],
            'meta' => [ABJ404_Solution_LegacySuggestionPageRecovery::META_KEY => '1'],
            'category' => 'any',
        ],
        'files' => ['prepare' => [ABJ404_Solution_LegacyFileLocations::class, 'prepareUninstall'], 'category' => 'any'],
        // Single-site WordPress stores its site transients in the options table above.
        'network' => is_multisite() ? $abj404_option_namespace + [
            'last' => [$abj404_preferences_option],
        ] : [],
    ],
];
