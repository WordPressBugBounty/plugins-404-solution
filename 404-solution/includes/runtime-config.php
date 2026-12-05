<?php
/** Configure the shared runtime for 404 Solution. Missing job sections are disabled. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Runtime;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\SiteContext;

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
            $snapshot = ABJ_404_Solution_SettingsOptionWriter::readSnapshot();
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

$abj404_signer = new ABJ_404_Solution_BearerGzipSigner();
$abj404_log_service = static function (): ABJ_404_Solution_Logging {
    if (function_exists('abj_404_solution_init_services')) {
        return ABJ_404_Solution_ServiceLocator::get('logging');
    }
    // Capture is registered before Loader. Loading the container in this path
    // also makes the optional lookups used by LoggingStateStore available.
    $registered = ABJ_404_Solution_ServiceContainer::safeGet('logging');
    $logger = ABJ_404_Solution_Logging::peekInstance() ?? $registered;
    return $logger instanceof ABJ_404_Solution_Logging
        ? $logger : ABJ_404_Solution_Logging::createForContainer();
};
$abj404_log_name = defined('WP_UNINSTALL_PLUGIN')
    ? [ABJ_404_Solution_DebugLogFileStore::class, 'storedFilename']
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
$abj404_preferences_option = ABJ_404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES;
$abj404_high_water_option = ABJ_404_Solution_SchemaHighWaterMark::OPTION;
$abj404_option_namespace = [
    'prefixes' => ['abj404_', '_site_transient_abj404_', '_site_transient_timeout_abj404_'],
    'exclude' => ['abj404_lm_', '_site_transient_abj404_lm_', '_site_transient_timeout_abj404_lm_'],
];

return [
    'slug' => '404-solution',
    'version' => ABJ404_VERSION,
    'scopePaths' => [dirname(__DIR__)],
    'tablePrefix' => 'lowercase',
    'consent' => 'abj404_report_consent',
    'log' => [
        'directory' => static function (): string {
            return ABJ_404_Solution_RoutineLoggingBridge::traceAuthorized(
                'path_resolution',
                'path_resolution',
                static fn(): string => rtrim(ABJ_404_Solution_UploadsDirectory::path(), '/\\')
            );
        },
        'basename' => $abj404_log_name,
        'rotation' => [
            'maxBytes' => ABJ_404_Solution_DebugLogFileStore::MAX_DEBUG_FILE_BYTES,
            'keep' => 1,
            'archiveName' => static function (int $number) use ($abj404_log_name): string {
                return $abj404_log_name() . '_old.txt';
            },
            'onRotated' => static function () use ($abj404_log_service): void {
                $abj404_log_service()->removeLastSentErrorLineFromDatabase();
            },
        ],
        'dbFallbackOption' => [
            'name' => ABJ_404_Solution_LogFallbackStore::OPTION,
            'versionKey' => 'v',
        ],
        'redactor' => ['redactIps' => true],
    ],
    'capture' => [
        // Held from boot and released at shutdown, so an out-of-memory fatal can still be recorded.
        'reserveBytes' => 262144,
        // The crash beacon lives in the plugin's uploads directory, which survives a plugin update.
        'beaconFile' => ['ABJ_404_Solution_SharedCapture', 'beaconFile'],
        'beaconContext' => ['ABJ_404_Solution_SharedCapture', 'beaconContext'],
        'phpErrorPolicy' => ['ABJ_404_Solution_SharedCapture', 'phpErrorPolicy'],
        'failureFrame' => ['ABJ_404_Solution_SharedCapture', 'failureFrame'],
    ],
    'sending' => [
        'stores' => [
            // The last post-response drain on deactivation serves the survey first.
            // The codec fixes the exact uninstall payload when the answer is stored, because delivery
            // refuses a report whose bytes change between attempts.
            Report::KIND_SURVEY => [
                'layout' => 'single_option', 'names' => ['option' => 'abj404_survey_outbox'], 'maxItems' => 20,
                'codec' => new ABJ_404_Solution_SurveyRecordCodec(),
            ],
            Report::KIND_ERROR => ['layout' => 'single_option', 'names' => ['option' => 'abj404_error_outbox'], 'maxItems' => 50],
            Report::KIND_USAGE => ['layout' => 'single_option', 'names' => ['option' => 'abj404_usage_outbox'], 'maxItems' => 5],
            Report::KIND_SUPPORT => ['layout' => 'single_option', 'names' => ['option' => 'abj404_support_outbox'], 'maxItems' => 20],
        ],
        'groupBy' => 'fingerprint',
        'perFingerprintPerDay' => 1,
        'cronHook' => ABJ_404_Solution_CronScheduler::HOOK_SEND_QUEUED_REPORT,
        'signer' => $abj404_signer,
        'projector' => new ABJ_404_Solution_FeedbackPayloadProjector(),
        'bearer' => new ABJ_404_Solution_SiteBearerToken(),
        'attemptHooks' => new ABJ_404_Solution_SiteIdentityHooks($abj404_signer),
        'jsonFlags' => 0,
        'timeoutSeconds' => 10,
        'retryStatuses' => [401],
    ],
    // The deactivation dialog on the Plugins screen. The three callables run when the dialog renders,
    // after the text domain has loaded, never while this array is built.
    'survey' => [
        'reasons' => [ABJ_404_Solution_DeactivationSurveyCopy::class, 'reasons'],
        'extraFields' => [ABJ_404_Solution_DeactivationSurveyCopy::class, 'extraFields'],
        'strings' => [ABJ_404_Solution_DeactivationSurveyCopy::class, 'strings'],
        // An in-flight request may still have the previous release's action registry loaded.
        'ajaxAction' => 'abj404_save_uninstall_prefs',
        'screens' => [SurveySection::SITE_SCREEN, SurveySection::NETWORK_SCREEN],
        'deferAttempt' => true,
    ],
    'uninstall' => [
        'identity' => ['mainFiles' => ['404-solution.php'], 'textDomains' => ['404-solution'], 'match' => 'either'],
        'categories' => ['redirects' => false, 'logs' => false, 'cache' => true],
        'choice' => static function (SiteContext $site) use ($abj404_preferences_option): ?array {
            $stored = ABJ_404_Solution_OptionShapeRead::arrayValue($abj404_preferences_option);
            if (!is_array($stored) && $site->networkId > 0) {
                $stored = ABJ_404_Solution_OptionShapeRead::networkArrayValue($abj404_preferences_option, false, $site->networkId);
            }
            if (!is_array($stored)) {
                return null;
            }
            $choice = ABJ_404_Solution_StorageOptionContracts::normalizeForRead($abj404_preferences_option, $stored);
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
                ABJ_404_Solution_SameSiteRequestRegistry::OPTION_PREFIX,
                ABJ_404_Solution_SameSiteRequestRegistry::PENDING_PREFIX,
                ABJ_404_Solution_SameSiteRequestRegistry::RETIRED_PREFIX,
            ]),
            'exclude' => $abj404_option_namespace['exclude'],
            'category' => 'always',
            'categoryOf' => [$abj404_high_water_option => 'all', $abj404_preferences_option => 'all'],
            // The schema mark protects retained tables and the preference authorizes a retry.
            'last' => [$abj404_high_water_option, $abj404_preferences_option],
        ],
        'transients' => ['prefixes' => ['abj404_'], 'exclude' => ['abj404_lm_']],
        'cron' => array_merge(ABJ_404_Solution_CronScheduler::registeredHooks(), ['abj404_updatePermalinkCache', 'abj404_cleanupCron']),
        'posts' => [
            'types' => ['page'],
            'meta' => [ABJ_404_Solution_LegacySuggestionPageRecovery::META_KEY => '1'],
            'category' => 'any',
        ],
        'files' => ['prepare' => [ABJ_404_Solution_LegacyFileLocations::class, 'prepareUninstall'], 'category' => 'any'],
        // Single-site WordPress stores its site transients in the options table above.
        'network' => is_multisite() ? $abj404_option_namespace + [
            'last' => [$abj404_preferences_option],
        ] : [],
    ],
];
