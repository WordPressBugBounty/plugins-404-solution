<?php
/* allow-hardcoded-color: file-level exemption. Every literal in this file is required: HTML emitted here is delivered via wp_mail() and rendered by remote mail clients (Gmail, Outlook, Apple Mail) which do not load the admin stylesheet and strip external CSS, so theme vars (--abj404-*) cannot be used. */
if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Generates and sends rich digest email notifications for captured 404s.
 *
 * This class is responsible for:
 * - Building an HTML email digest with a summary of captured 404 URLs.
 * - Sending the digest via wp_mail().
 * - Managing the WP-Cron schedule for daily/weekly digests.
 */
class ABJ404_Solution_EmailDigest {

    /** @var ABJ404_Solution_LogsRepository */
    private $logsRepo;

    /** @var ABJ404_Solution_StatsRepositoryInterface */
    private $statsRepo;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_LogsRepository|object $logsRepoOrLegacyDao Real LogsRepository, or a
     *     DataAccess facade that exposes getLogsRepo() (legacy + test path). When a DataAccess is
     *     supplied, this class resolves the real LogsRepository off the facade so it does not
     *     depend on pass-through LogsRepo methods existing on DataAccess.
     * @param ABJ404_Solution_Logging|ABJ404_Solution_StatsRepositoryInterface|null $loggerOrStatsRepo
     *     StatsRepository when first arg is LogsRepository (modern signature); otherwise the
     *     Logging service (legacy signature where the DAO is also the stats repo via pass-through).
     * @param ABJ404_Solution_Logging|null $logger Logging service for the modern signature.
     */
    public function __construct($logsRepoOrLegacyDao, $loggerOrStatsRepo = null, $logger = null) {
        if ($logsRepoOrLegacyDao instanceof ABJ404_Solution_LogsRepository) {
            $this->logsRepo = $logsRepoOrLegacyDao;
            $this->statsRepo = $loggerOrStatsRepo instanceof ABJ404_Solution_StatsRepositoryInterface
                ? $loggerOrStatsRepo
                : $this->resolveStatsRepository();
            $this->logger = $logger !== null ? $logger : ABJ404_Solution_ServiceLocator::get('logging');
        } else {
            // Legacy / test path: caller handed in a DataAccess facade. Resolve the real
            // LogsRepository off the facade; StatsRepository must be injected or registered.
            $this->logsRepo = method_exists($logsRepoOrLegacyDao, 'getLogsRepo')
                ? $logsRepoOrLegacyDao->getLogsRepo()
                : $logsRepoOrLegacyDao;
            $this->statsRepo = $this->resolveStatsRepository();
            $this->logger = $loggerOrStatsRepo instanceof ABJ404_Solution_Logging
                ? $loggerOrStatsRepo
                : ABJ404_Solution_ServiceLocator::get('logging');
        }
    }

    /**
     * @return ABJ404_Solution_StatsRepositoryInterface
     */
    private function resolveStatsRepository(): ABJ404_Solution_StatsRepositoryInterface {
        $service = class_exists('ABJ404_Solution_ServiceContainer')
            ? ABJ404_Solution_ServiceContainer::safeGet('stats_repository')
            : null;
        if ($service instanceof ABJ404_Solution_StatsRepositoryInterface) {
            return $service;
        }

        return ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__);
    }

    /**
     * Generate HTML email body for the digest.
     *
     * @param array<int, array<string, mixed>> $topCaptured Array of captured 404 rows from getTopCapturedForDigest().
     * @param array{total_captured: int, total_manual: int, total_auto: int} $stats From getDigestSummaryStats().
     * @param string $dateRange Human-readable date range label for the digest header.
     * @param bool $rollupAvailable Whether the logs_hits rollup is currently
     *    available. When false and $topCaptured is empty, the empty-state
     *    cell renders an "unavailable, rebuild scheduled" message instead of
     *    "No captured 404s in this period" so the admin can distinguish the
     *    two cases.
     * @return string HTML email body with inline CSS. Runs the
     *    `abj404_digest_sections` filter (args: array(), $dateRange) so other plugins can add
     *    HTML sections after the top-URLs table; each passes through wp_kses_post.
     */
    public function generateDigestHTML(array $topCaptured, array $stats, string $dateRange = '', bool $rollupAvailable = true): string {
        if ($dateRange === '') {
            $dateRange = ABJ404_Solution_SiteLocalTimestamp::format('Y-m-d', ABJ404_Solution_ServiceLocator::clock()->now());
        }

        $adminUrl = function_exists('admin_url')
            ? admin_url('options-general.php?page=' . ABJ404_PP . '&subpage=abj404_captured')
            : '#';
        $settingsUrl = function_exists('admin_url')
            ? admin_url('options-general.php?page=' . ABJ404_PP . '&subpage=abj404_options')
            : '#';

        $s = $this->computeDigestStats($stats);
        $tableRows = $this->buildDigestTableRows($topCaptured, $rollupAvailable, (int)$s['totalCaptured']);
        $t = $this->getDigestTranslations((int) $s['resolved'], (int) $s['totalAll']);

        // Load the digest email body template from disk and substitute
        // computed values. The HTML/CSS lives in includes/html/emailDigestBody.html
        // so that presentation can be edited independently of PHP. Email-client
        // compatibility requires inline / embedded CSS, so styles intentionally
        // live inside the template rather than an external stylesheet.
        $template = ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/emailDigestBody.html', false);

        $replacements = array(
            '{t_digest}'        => $t['digest'],
            '{t_report}'        => $t['report'],
            '{t_summary}'       => $t['summary'],
            '{t_captured}'      => $t['captured'],
            '{t_urls404}'       => $t['urls404'],
            '{t_auto}'          => $t['auto'],
            '{t_redirected}'    => $t['redirected'],
            '{t_manual}'        => $t['manual'],
            '{t_configured}'    => $t['configured'],
            '{t_resolution}'    => $t['resolution'],
            '{t_handled}'       => $t['handled'],
            '{t_top_urls}'      => $t['top_urls'],
            '{t_url}'           => $t['url'],
            '{t_hits}'          => $t['hits'],
            '{t_first_seen}'    => $t['first_seen'],
            '{t_view_cta}'      => $t['view_cta'],
            '{t_settings}'      => $t['settings'],
            '{t_unsubscribe}'   => $t['unsubscribe'],
            '{t_manage}'        => $t['manage'],
            '{dateRange}'       => esc_html($dateRange),
            '{totalCaptured}'   => (string) $s['totalCaptured'],
            '{totalAuto}'       => (string) $s['totalAuto'],
            '{totalManual}'     => (string) $s['totalManual'],
            '{resolutionPct}'   => (string) $s['resolutionPct'],
            '{progressBarFill}' => (string) $s['progressBarFill'],
            '{progressBarEmpty}'=> (string) $s['progressBarEmpty'],
            '{tableRows}'       => $tableRows,
            '{adminUrl}'        => esc_url($adminUrl),
            '{settingsUrl}'     => esc_url($settingsUrl),
            '{pluginVersion}'   => esc_html((string) $s['pluginVersion']),
            '{phpVersion}'      => esc_html((string) $s['phpVersion']),
            '{sentAt}'          => esc_html((string) $s['sentAt']),
            '{extraSections}'   => $this->extensionPoints()->renderSections($dateRange),
        );

        // One pass (KD-596): a captured URL in {tableRows} or third-party HTML in {extraSections}
        // is never re-scanned for the other tokens, whatever order the map lists them in.
        return strtr($template, $replacements);
    }

    /**
     * @param array{total_captured: int, total_manual: int, total_auto: int} $stats
     * @return array<string, int|string>
     */
    private function computeDigestStats(array $stats): array {
        $totalCaptured = intval($stats['total_captured']);
        $totalManual   = intval($stats['total_manual']);
        $totalAuto     = intval($stats['total_auto']);
        $totalAll      = $totalCaptured + $totalAuto + $totalManual;
        $resolved      = $totalAuto + $totalManual;
        $resolutionPct = $totalAll > 0 ? min(100, (int) round($resolved / $totalAll * 100)) : 0;
        $remainderPct  = 100 - $resolutionPct;

        $progressBarFill = $resolutionPct > 0
            ? '<td width="' . $resolutionPct . '%" bgcolor="#2563eb" style="background:#2563eb;border-radius:3px;font-size:0;line-height:0;" height="6">&nbsp;</td>'
            : '';
        $progressBarEmpty = $remainderPct > 0
            ? '<td width="' . $remainderPct . '%" style="font-size:0;line-height:0;" height="6">&nbsp;</td>'
            : '';

        return [
            'totalCaptured' => $totalCaptured, 'totalManual' => $totalManual,
            'totalAuto' => $totalAuto, 'totalAll' => $totalAll, 'resolved' => $resolved,
            'resolutionPct' => $resolutionPct, 'progressBarFill' => $progressBarFill,
            'progressBarEmpty' => $progressBarEmpty,
            'pluginVersion' => defined('ABJ404_VERSION') ? ABJ404_VERSION : '',
            'phpVersion' => PHP_VERSION, 'sentAt' => date('Y-m-d H:i T', ABJ404_Solution_ServiceLocator::clock()->now()),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $topCaptured
     * @param bool $rollupAvailable
     * @return string
     */
    private function buildDigestTableRows(array $topCaptured, bool $rollupAvailable, int $captured): string {
        if (empty($topCaptured)) {
            $emptyMessage = $rollupAvailable
                ? ($captured > 0 ? esc_html__('Not available', '404-solution')
                    : esc_html__('No captured 404s in this period.', '404-solution'))
                : esc_html__('Top URLs unavailable: log rollup is being rebuilt. Will be available in the next digest.', '404-solution');
            $emptyTemplate = ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/emailDigestEmptyRow.html', false);
            return str_replace('{emptyMessage}', $emptyMessage, $emptyTemplate);
        }

        $rowTemplate = ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/emailDigestTableRow.html', false);
        $tableRows = '';
        $rowIndex = 0;
        foreach ($topCaptured as $row) {
            $rowIndex++;
            $rawUrl  = isset($row['url']) && is_string($row['url']) ? $row['url'] : '';
            $urlText = esc_html($rawUrl);
            $hits    = isset($row['logshits']) ? intval(is_scalar($row['logshits']) ? $row['logshits'] : 0) : 0;
            $created = isset($row['created'])
                ? ABJ404_Solution_SiteLocalTimestamp::format(
                    'Y-m-d',
                    intval(is_scalar($row['created']) ? $row['created'] : 0)
                )
                : '';

            $rowBg   = ($rowIndex % 2 === 0) ? '#f8fafc' : '#ffffff';

            if ($hits >= 100) {
                $badgeBg = '#fee2e2'; $badgeFg = '#dc2626';
            } elseif ($hits >= 20) {
                $badgeBg = '#fef3c7'; $badgeFg = '#d97706';
            } else {
                $badgeBg = '#f1f5f9'; $badgeFg = '#475569';
            }

            // One pass (KD-596): the captured URL in {urlText} is visitor data and must not be
            // re-scanned for {badgeBg}, {hits} or {created}.
            $tableRows .= strtr($rowTemplate, array(
                '{rowBg}'   => $rowBg,
                '{urlText}' => $urlText,
                '{badgeBg}' => $badgeBg,
                '{badgeFg}' => $badgeFg,
                '{hits}'    => (string) $hits,
                '{created}' => esc_html($created),
            ));
        }
        return $tableRows;
    }

    /**
     * @param int $resolved
     * @param int $totalAll
     * @return array<string, string>
     */
    private function getDigestTranslations(int $resolved, int $totalAll): array {
        return [
            'digest'      => esc_html__('404 Solution Digest', '404-solution'),
            'report'      => esc_html__('Digest Report', '404-solution'),
            'summary'     => esc_html__('Summary', '404-solution'),
            'captured'    => esc_html__('Captured', '404-solution'),
            'urls404'     => esc_html__('404 URLs', '404-solution'),
            'auto'        => esc_html__('Auto', '404-solution'),
            'redirected'  => esc_html__('Redirected', '404-solution'),
            'manual'      => esc_html__('Manual', '404-solution'),
            'configured'  => esc_html__('Configured', '404-solution'),
            'resolution'  => esc_html__('Resolution Rate', '404-solution'),
            'handled'     => sprintf(
                /* translators: 1: resolved count, 2: total count */
                esc_html__('%1$d of %2$d URLs handled', '404-solution'),
                $resolved,
                $totalAll
            ),
            'top_urls'    => esc_html__('Top Captured 404 URLs', '404-solution'),
            'url'         => esc_html__('URL', '404-solution'),
            'hits'        => esc_html__('Hits', '404-solution'),
            'first_seen'  => esc_html__('First Seen', '404-solution'),
            'view_cta'    => esc_html__('View Captured 404s', '404-solution'),
            'settings'    => esc_html__('Manage Settings', '404-solution'),
            'unsubscribe' => esc_html__('To stop these emails, update your notification settings.', '404-solution'),
            'manage'      => esc_html__('Manage settings', '404-solution'),
        ];
    }

    /**
     * Send the digest email. Returns a description of what happened.
     *
     * Fires the `abj404_digest_sent` action (arg: int Unix timestamp of the send) once wp_mail()
     * has accepted the digest, the cooldown timestamp having been stored before the send; never on a skipped or failed send.
     *
     * @return string
     */
    public function sendDigest(): string {
        $options = self::getOptions();
        $frequency = self::readFrequencyOption($options);

        if ($frequency === 'instant' || $frequency === 'never') {
            return 'Digest skipped: frequency is ' . $frequency . '.';
        }

        // Centralized cadence gate: sendDigest() is reachable from more than
        // one trigger (the dedicated abj404_send_digest WP-Cron event, and
        // the plugin's daily maintenance cron via
        // emailCaptured404Notification()). Without this check here, ANY
        // trigger firing more often than the configured frequency (e.g. the
        // daily maintenance cron running while frequency=weekly) sends a
        // digest every time it runs, regardless of what the admin selected.
        $previousStamp = ABJ404_Solution_EmailDigestSendClaim::readStoredStamp();
        $cooldownSkip = ABJ404_Solution_EmailDigestSendClaim::cooldownSkipMessage($frequency, $previousStamp);
        if ($cooldownSkip !== '') {
            return $cooldownSkip;
        }

        $to = isset($options['admin_notification_email']) && is_string($options['admin_notification_email'])
            ? trim($options['admin_notification_email'])
            : '';

        if ($to === '') {
            $to = self::readAdminEmail();
        }

        if ($to === '') {
            return 'Digest skipped: no recipient email address configured.';
        }

        $limit = ABJ404_Solution_ExactInteger::readOr(
            $options['admin_notification_digest_limit'] ?? null,
            1,
            10
        );

        // Pre-check rollup availability so the email distinguishes "rollup is
        // being rebuilt" from "no captured 404s." Without this, a missing
        // rollup silently produces an "No captured 404s in this period" cell
        // even when captured rows exist — misleading to the admin.
        $rollupAvailable = $this->logsRepo->logsHitsTableExists();
        if (!$rollupAvailable) {
            // Schedule a rebuild now so the next digest run has data.
            $this->logsRepo->scheduleHitsTableRebuild();
            $topCaptured = array();
        } else {
            $topCaptured = $this->statsRepo->getTopCapturedForDigest($limit);
        }
        $stats = $this->statsRepo->getDigestSummaryStats();

        // Skip the email entirely only when there is genuinely nothing to report
        // AND the rollup is healthy. If the rollup is unavailable but stats show
        // captured rows exist, ship the email with a "top URLs unavailable" note
        // so the admin learns about the rebuild rather than hearing silence.
        if ($rollupAvailable && intval($stats['total_captured']) === 0 && empty($topCaptured)) {
            return 'Digest skipped: no captured 404s to report.';
        }

        $dateRange = ABJ404_Solution_SiteLocalTimestamp::format('Y-m-d', ABJ404_Solution_ServiceLocator::clock()->now());
        $body = $this->generateDigestHTML($topCaptured, $stats, $dateRange, $rollupAvailable);

        $subject = sprintf(
            /* translators: %s: current date */
            __('404 Solution Digest: %s', '404-solution'),
            $dateRange
        );

        $adminEmail = self::readAdminEmail();
        $headers = array(
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $adminEmail . ' <' . $adminEmail . '>',
        );

        // Claim the cadence period BEFORE mailing (see EmailDigestSendClaim): a stamp written after the mail
        // is lost whenever its write fails or the process stops in between, and the gate then re-sends.
        $claim = ABJ404_Solution_EmailDigestSendClaim::claim(ABJ404_Solution_ServiceLocator::clock()->now(), $previousStamp);
        if ($claim === null) {
            $cooldownSkip = ABJ404_Solution_EmailDigestSendClaim::cooldownSkipMessage(
                $frequency, ABJ404_Solution_EmailDigestSendClaim::readStoredStamp()
            );
            if ($cooldownSkip !== '') {
                return $cooldownSkip;
            }
            $this->logger->warn('404 digest not sent to: ' . $to . ' (the send period could not be recorded in the stored settings).');
            return 'Digest not sent to: ' . $to . ' (the send period could not be recorded).';
        }

        $this->logger->debugMessage('Sending 404 digest email to: ' . $to);
        try {
            $sent = wp_mail($to, $subject, $body, $headers);
        } catch (\Throwable $e) {
            $claim->release();
            throw $e;
        }

        if (!$sent) {
            // Give the claim back: keeping it would suppress the cooldown gate's retry for up to a
            // week even though nothing went out. Restoring this claim's previous stamp lets the
            // next daily-maintenance-cron trigger retry, unless a newer claim already took over.
            $claim->release();
            $this->logger->warn('404 digest email failed to send to: ' . $to . ' (wp_mail() reported failure).');
            return 'Digest email failed to send to: ' . $to;
        }

        $this->logger->debugMessage('404 digest email sent.');
        $claim->publishToExternalReaders();

        // After the stamp, so a subscriber can never skip the cooldown stamp.
        $this->extensionPoints()->notifySent($claim->claimedAt());

        return 'Digest email sent to: ' . $to;
    }

    private function extensionPoints(): ABJ404_Solution_EmailDigestExtensionPoints {
        return new ABJ404_Solution_EmailDigestExtensionPoints($this->logger);
    }

    private static function readAdminEmail(): string {
        $adminEmail = function_exists('get_option') ? get_option('admin_email') : '';
        return is_string($adminEmail) ? $adminEmail : '';
    }

    /**
     * Schedule the next digest send based on the frequency option.
     * Reschedules or clears WP-Cron as needed.
     *
     * The dedicated `abj404_send_digest` WP-Cron event always runs at a
     * fixed `daily` recurrence, regardless of the configured
     * admin_notification_frequency (daily/weekly). WP-Cron only fires
     * opportunistically on page loads with no guaranteed exact timing, so
     * tying this event's OWN recurrence to the desired send interval means
     * a single missed `weekly`-recurrence firing silently doubles the wait
     * to two weeks. EmailDigestSendClaim::cooldownSkipMessage() (called from sendDigest(), the
     * actual send boundary) is the single source of truth for cadence,
     * keyed off `admin_notification_last_sent`. A daily trigger just needs
     * to check in often enough that a missed firing costs at most a day,
     * never a week -- the same pattern LoggingFeedbackDispatcher uses for
     * its weekly heartbeat (frequent trigger, elapsed-time gate).
     *
     * The frequency is always read from the stored options: callers run this once the new value is stored
     * (SettingsNotificationPolicy::syncDigestScheduleAfterStore()), and there is deliberately no way to
     * schedule from a value that is not stored yet.
     *
     * @param string|null $releasedFrequency Upgrade-only: 4.4.2's SettingsNotificationPolicy, still in memory during an
     *     update, passes the value it has not stored yet. It is ignored; runtime-config.php schedules the stored
     *     value on a later request. Delete with 4.4.2 update support.
     * @return void
     */
    public function scheduleNextDigest(?string $releasedFrequency = null): void {
        $hook = ABJ404_Solution_CronScheduler::HOOK_SEND_DIGEST;
        if (!self::hasDigestSchedule()) {
            ABJ404_Solution_ServiceLocator::cronScheduler()->clearHook($hook);
            return;
        }
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime !== null) {
            $runtime->cron()->ensure($hook);
        }
    }

    /** The daily wake serves both saved digest cadences. */
    public static function hasDigestSchedule(): bool {
        return in_array(self::readFrequencyOption(self::getOptions()), ['daily', 'weekly'], true);
    }

    /** @param array<string, mixed> $options */
    private static function readFrequencyOption(array $options): string {
        return isset($options['admin_notification_frequency']) && is_string($options['admin_notification_frequency'])
            ? $options['admin_notification_frequency']
            : 'instant';
    }

    /** @return array<string, mixed> */
    private static function getOptions(): array {
        return ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
    }

    /**
     * Hook callback for the WP-Cron event 'abj404_send_digest'.
     *
     * @return void
     */
    public function onCronSendDigest(): void {
        $result = $this->sendDigest();
        $this->logger->debugMessage('onCronSendDigest: ' . $result);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_EmailDigest::class);
}
