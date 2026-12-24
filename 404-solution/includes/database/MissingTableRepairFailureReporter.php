<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * What is said, and for how long, when a missing-table repair did not work.
 *
 * {@see ABJ404_Solution_DatabaseRepairPolicy} decides whether a repair is attempted, creates the table and runs the
 * caller's statement again. When that run still fails this class owns the three consequences:
 *   - the WARN line that names the table and whether CREATE TABLE materialized it,
 *   - the 1 hour cooldown that stops the next request from repeating the attempt,
 *   - the single admin notice on the plugin's own screen (never email, never wp-admin-wide).
 *
 * The WARN is deliberately not an ERROR: errorMessage() feeds the daily digest email, and a permanently broken table
 * would send one every cooldown expiry (the email storm in Bruno's and the kstal-site logs).
 */
class ABJ404_Solution_MissingTableRepairFailureReporter {

    /** Runtime-flag key of the cooldown that follows a failed repair. */
    public const COOLDOWN_KEY = 'abj404_missing_table_repair_cooldown';

    /**
     * How long the cooldown lasts: 1 hour, not 24 (a transient race during the repair, such as a concurrent wp-cron
     * firing, can cause one failure that would clear by the next page load, and a 24 hour lockout would disable
     * self-healing for the rest of the admin session).
     */
    public const COOLDOWN_TTL_SECONDS = 3600;

    /** @var ABJ404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $core
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct(ABJ404_Solution_DatabaseCore $core, $logger) {
        $this->core = $core;
        $this->logger = $logger;
    }

    /**
     * Log the failure, engage the cooldown and raise the admin notice.
     *
     * @param array<string, mixed> $result The failed retry's result; its last_error is the retry error.
     * @param ABJ404_Solution_MissingTableRepairTrigger $trigger What started the repair: the error and the table.
     * @param string $prefixDiag Prefix-mismatch diagnosis appended to the log line and the notice, or ''.
     * @return void
     */
    public function report(array $result, ABJ404_Solution_MissingTableRepairTrigger $trigger, string $prefixDiag): void {
        $missingTable = $trigger->missingTable();
        // Include the specific table that failed plus an explicit post-CREATE
        // existence check so the debug log distinguishes "CREATE didn't materialize
        // the table" (concurrency race, swallowed SQL error in queryAndGetResults,
        // insufficient privileges) from other retry-failure modes.
        $tableStillMissing = ($missingTable !== '' && !$this->core->tableNameResolver()->tableExists($missingTable));
        $tableContext = ($missingTable !== '')
            ? " Table: " . $missingTable . "."
            : '';
        $existenceContext = $tableStillMissing
            ? ' Table is still missing after CREATE TABLE ran. '
            . 'repairMissingTables() did not materialize this table '
            . '(likely a concurrent DROP, swallowed SQL error in queryAndGetResults, '
            . 'or insufficient CREATE TABLE privileges).'
            : '';
        $this->logger->warn("Missing plugin table auto-repair failed."
            . $tableContext
            . $existenceContext
            . " Original error: " . $trigger->originalSqlError()
            . ", Retry error: " . (isset($result['last_error']) && is_scalar($result['last_error'])
                ? (string)$result['last_error'] : '')
            . $prefixDiag);
        // Engage 1h cooldown and surface a single admin notice on
        // the plugin screen so the admin knows to investigate.
        // Never email; never show on all wp-admin pages.
        $this->engageCooldown();
        $this->setPluginDbNotice($result, $trigger, $prefixDiag);
    }

    /**
     * Stop the next requests from repeating the repair for {@see self::COOLDOWN_TTL_SECONDS}.
     *
     * @return void
     */
    public function engageCooldown(): void {
        $this->core->noticeState()->setRuntimeFlag(
            self::COOLDOWN_KEY,
            $this->core->clock()->now() + self::COOLDOWN_TTL_SECONDS,
            self::COOLDOWN_TTL_SECONDS
        );
    }

    /**
     * Construct and store the missing-table admin notice that surfaces on the
     * plugin's own admin screens (gated; never wp-admin-wide, never email).
     *
     * @param array<string, mixed> $result The failed retry's result; its last_error is the error the notice shows.
     * @param ABJ404_Solution_MissingTableRepairTrigger $trigger What started the repair: the table the notice names.
     * @param string $prefixDiag Prefix-mismatch diagnosis appended to the notice, or ''.
     * @return void
     */
    public function setPluginDbNotice(array $result, ABJ404_Solution_MissingTableRepairTrigger $trigger, string $prefixDiag): void {
        $missingTable = $trigger->missingTable();
        $tableLabel = ($missingTable !== '') ? "'" . $missingTable . "'" : 'a plugin database table';
        $rawError = is_string($result['last_error']) ? $result['last_error'] : '';
        $timestamp = $this->core->clock()->now();
        ABJ404_Solution_DeferredTranslation::whenReady(function () use ($tableLabel, $rawError, $prefixDiag, $missingTable, $timestamp): void {
            $adminMsg = sprintf(
                /* translators: %s: name of the missing database table. */
                __('404 Solution cannot function correctly: the database table %s is missing, and the plugin tried to recreate it but the CREATE TABLE statement could not be executed. This almost always means the WordPress database user does not have permission to run CREATE TABLE (and likely ALTER TABLE / CREATE INDEX) on this database. Until this is fixed, the plugin cannot record 404s, serve redirects, or generate suggestions. To fix it: ask your hosting provider or database administrator to grant CREATE, ALTER, and INDEX privileges to the WordPress database user for this site, then reload this page. Alternatively, restore the missing table from a recent database backup.', '404-solution'),
                $tableLabel
            );
            if ($rawError !== '') {
                $adminMsg .= ' ' . sprintf(
                    /* translators: %s: the error reported by the database. */
                    __('Original database error: %s', '404-solution'),
                    $rawError
                );
            }
            if ($prefixDiag !== '') {
                $adminMsg .= ' ' . $prefixDiag;
            }
            $noticePayload = array(
                'type'         => 'missing_table',
                'message'      => $adminMsg,
                'guidance'     => '',
                'timestamp'    => $timestamp,
                'error_string' => $rawError,
                'table_name'   => $missingTable,
            );
            $this->core->noticeState()->setRuntimeFlag('abj404_plugin_db_notice', $noticePayload, 86400);
        });
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MissingTableRepairFailureReporter::class);
}
