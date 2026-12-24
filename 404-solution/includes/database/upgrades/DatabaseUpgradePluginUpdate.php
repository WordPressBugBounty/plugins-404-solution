<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

class ABJ404_Solution_DatabaseUpgradePluginUpdate extends ABJ404_Solution_DatabaseUpgradeComponent {

    /**
     * Number of redirect ids repaired per statement. Keeps each UPDATE's id list
     * short; it matches the denorm maintenance chunk size.
     */
    const ESCAPED_DESTINATION_REPAIR_CHUNK_SIZE = 1000;

    /**
     * Set while decodeEscapedExternalDestinations() was stopped by a failing
     * database before it finished; the next plugin upgrade runs it again.
     */
    const ESCAPED_DESTINATION_REPAIR_PENDING_OPTION = 'abj404_escaped_destination_repair_pending';

    /** Whether an earlier escaped-destination repair stopped before it finished. */
    static function escapedExternalDestinationRepairPending(): bool {
        return ABJ404_Solution_OptionShapeRead::scalar(self::ESCAPED_DESTINATION_REPAIR_PENDING_OPTION, '') === '1';
    }

    /**
     * Resolve the plugin-update metadata repository. Test subclasses can
     * preload `$this->pluginUpdateRepo` via reflection; production paths
     * read it from the service container; bare instantiation contexts
     * (no container) build a fresh repo from the carrier deps.
     *
     * @return ABJ404_Solution_PluginUpdateMetadataRepository
     */
    private function resolvePluginUpdateRepo(): ABJ404_Solution_PluginUpdateMetadataRepository {
        if ($this->pluginUpdateRepo instanceof ABJ404_Solution_PluginUpdateMetadataRepository) {
            return $this->pluginUpdateRepo;
        }
        if (class_exists('ABJ404_Solution_ServiceContainer')
                && ABJ404_Solution_ServiceContainer::getInstance()->has('plugin_update_metadata_repository')) {
            $repo = ABJ404_Solution_ServiceContainer::getInstance()->get('plugin_update_metadata_repository');
            if ($repo instanceof ABJ404_Solution_PluginUpdateMetadataRepository) {
                $this->pluginUpdateRepo = $repo;
                return $repo;
            }
        }
        $dbCore = $this->dbCore instanceof ABJ404_Solution_DatabaseCore
            ? $this->dbCore
            : ABJ404_Solution_ServiceLocator::get('db_core');
        $fresh = new ABJ404_Solution_PluginUpdateMetadataRepository(
            $dbCore, $this->f, $this->logger
        );
        $this->pluginUpdateRepo = $fresh;
        return $fresh;
    }

    /**
     * The redirect ids a `SELECT id` result carries.
     *
     * @param array<string, mixed> $result The query result envelope.
     * @return array<int, int> Positive ids, in the order read.
     */
    private static function redirectIdsOf(array $result): array {
        $ids = array();
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        foreach ($rows as $row) {
            $id = is_array($row) && isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Repair external destinations that the admin Add/Edit form stored
     * HTML-escaped (report 753).
     *
     * Those forms validated the typed URL with esc_url(), whose default 'display'
     * context rewrites "&" to "&#038;" and "'" to "&#039;". The value was stored
     * in final_dest and sent as the Location header, so the browser read the
     * rest of the URL after the first entity as a fragment and the target never
     * received any query parameter after the first. Saving through
     * the form again corrupted a redirect that older versions had stored
     * correctly. The save path now stores what was typed; this restores the rows
     * the old path wrote.
     *
     * Touches only final_dest of external-destination rows (type 4) that contain
     * one of the two entities esc_url() emits, so a row without them is never
     * written. Idempotent: a repaired row no longer matches. A run that a failing
     * database stops (the SELECT or any chunk) sets the pending marker, and the
     * next plugin upgrade runs the repair again to finish it. The derived display
     * columns (dest_for_view, dest_sort_key) are recomputed through the denorm
     * maintenance service, the one place that maps an external destination to its
     * display value. The redirects table is never dropped or truncated.
     *
     * @return int Number of external redirects whose final_dest was decoded.
     */
    function decodeEscapedExternalDestinations(): int {
        $redirects = '{wp_abj404_redirects}';
        $external = (int)ABJ404_TYPE_EXTERNAL;
        $hasEntity = "(LOCATE('&#038;', final_dest) > 0 OR LOCATE('&#039;', final_dest) > 0)";

        $found = $this->dbCore->queryAndGetResults(
            "SELECT id FROM " . $redirects . " WHERE type = " . $external . " AND " . $hasEntity
        );
        if (($found['query_succeeded'] ?? false) !== true) {
            // queryAndGetResults() already logged the error. Not knowing which
            // rows need it is not "nothing to repair": retry on the next upgrade.
            $this->markEscapedDestinationRepairPending(true);
            return 0;
        }
        $ids = self::redirectIdsOf($found);
        if (empty($ids)) {
            $this->markEscapedDestinationRepairPending(false);
            return 0;
        }

        $repaired = 0;
        $maintenance = new ABJ404_Solution_RedirectsDenormMaintenanceService($this->dbCore, $this->logger);
        foreach (array_chunk($ids, self::ESCAPED_DESTINATION_REPAIR_CHUNK_SIZE) as $chunk) {
            // The "''''" below is one SQL single quote.
            $result = $this->dbCore->queryAndGetResults(
                "UPDATE " . $redirects .
                " SET final_dest = REPLACE(REPLACE(final_dest, '&#038;', '&'), '&#039;', '''')" .
                " WHERE id IN (" . implode(',', $chunk) . ") AND type = " . $external . " AND " . $hasEntity
            );
            if (($result['query_succeeded'] ?? false) !== true) {
                // queryAndGetResults() already logged the error and classified an
                // infrastructure failure. The rows left still carry the entity, so
                // the next upgrade's run finds and finishes them.
                $this->logger->warn(sprintf(
                    'Could not decode escaped external redirect destinations after %d of %d row(s); ' .
                    'the next plugin update retries the rest: %s',
                    $repaired,
                    count($ids),
                    is_string($result['last_error'] ?? null) ? $result['last_error'] : '(no error text)'
                ));
                $this->markEscapedDestinationRepairPending(true);
                return $repaired;
            }
            $repaired += ABJ404_Solution_ExactInteger::readOr($result['rows_affected'] ?? null, 0, 0);
            // Per chunk, so a later chunk's failure (read-only, disk full) does not
            // skip the display columns of a chunk already written. These columns
            // are a display and sort cache: when the recompute itself cannot write,
            // the service logs why and its nightly reconcile (Step 3d) recomputes
            // them, so the result does not decide whether this repair is pending.
            $maintenance->recomputeByRedirectIds($chunk);
        }

        $this->logger->infoMessage(sprintf(
            'Decoded the HTML-escaped query string of %d external redirect destination(s) (report 753).',
            $repaired
        ));
        $this->markEscapedDestinationRepairPending(false);
        return $repaired;
    }

    /** Record whether the repair still has rows to finish; written only when the state changes. */
    private function markEscapedDestinationRepairPending(bool $pending): void {
        if ($pending === self::escapedExternalDestinationRepairPending()) {
            return;
        }
        if ($pending) {
            // @cache-write-audit: opt-out - stores a retry marker for an unfinished upgrade step, not a query result
            update_option(self::ESCAPED_DESTINATION_REPAIR_PENDING_OPTION, '1', false);
            return;
        }
        delete_option(self::ESCAPED_DESTINATION_REPAIR_PENDING_OPTION);
    }


    /** @return void */
    function updatePluginCheck() {

        $pluginInfo = $this->resolvePluginUpdateRepo()->getLatestPluginVersion();

        $shouldUpdate = $this->shouldUpdate($pluginInfo);
        
        if ($shouldUpdate) {
            $this->doUpdatePlugin($pluginInfo);
        }
    }
    
    /**
     * @param array<string, mixed> $pluginInfo
     * @return void
     */
    function doUpdatePlugin($pluginInfo) {

        $targetVersion = isset($pluginInfo['version']) && is_scalar($pluginInfo['version'])
            ? (string)$pluginInfo['version']
            : '';
        $this->logger->infoMessage("Attempting update to " . $targetVersion);

        $callerLevel = ob_get_level();
        $cleanupError = null;
        $upgrader = null;
        ob_start();
        try {
            // This runs from cron and public page visits too, where none of wp-admin is loaded.
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $filesystemMethod = get_filesystem_method();
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            // @hook-lifecycle: opt-out - plugin.php above defines is_plugin_active for cron and public requests too.
            $this->logger->infoMessage("Updating... plugin active: " . (is_plugin_active(ABJ404_NAME) ? 'yes' : 'no'));
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
            $upgrader = new Plugin_Upgrader($this->unattendedUpgraderSkin());
            $upret = $upgrader->upgrade(ABJ404_SOLUTION_BASENAME);
            $this->settleUpgrade($upgrader, $upret, $targetVersion, $filesystemMethod);
        } finally {
            $output = '';
            // Reading and closing sit together so a handler that throws cannot lose the buffer's text.
            $closeLeftover = static function () use (&$output, &$cleanupError): void {
                $output = (string)ob_get_contents() . $output;
                try {
                    /** @throws \Throwable PHP invokes the buffer's output handler when closing it. */
                    @ob_end_clean();
                } catch (\Throwable $error) {
                    // PHP can remove the buffer before propagating its handler's exception.
                    $cleanupError ??= $error;
                }
            };
            // Close what the upgrade left open above this method's buffer. The snapshot of the
            // active buffers bounds the number of close attempts.
            foreach (ob_get_status(true) as $unusedStatus) {
                $levelBeforeClose = ob_get_level();
                if ($levelBeforeClose <= $callerLevel + 1) {
                    break;
                }
                $closeLeftover();
                if (ob_get_level() >= $levelBeforeClose) {
                    break;
                }
            }
            if (ob_get_level() === $callerLevel + 1) {
                $output = (string)ob_get_clean() . $output;
            }
            if ($upgrader !== null && $upgrader->skin instanceof Automatic_Upgrader_Skin) {
                $output = implode("\n", $upgrader->skin->get_upgrade_messages()) . "\n" . $output;
            }
            if ($this->f->strlen(trim($output)) > 0) {
                $this->logger->infoMessage("Upgrade output: " . $output);
            }
            if (ob_get_level() > $callerLevel) {
                $this->logger->warn("Could not close all output buffers opened during the plugin upgrade.");
            }
            if ($cleanupError !== null) {
                $this->logger->warnCaught("Closing a plugin upgrade output buffer failed", $cleanupError);
            }
        }
        // An exception from the upgrade propagates before this point.
        if ($cleanupError !== null) {
            throw $cleanupError;
        }
        
        $activateResult = activate_plugin(ABJ404_NAME);
        if ($activateResult instanceof WP_Error) {
            $this->logger->errorMessage("Plugin activation error " .
                json_encode($activateResult->get_error_codes()) . ": " . json_encode($activateResult->get_error_messages()));
            
        } elseif ($upret === true) {
            $this->logger->infoMessage("Plugin is active after upgrading to version " . $targetVersion . ".");
        } else {
            $this->logger->infoMessage("Plugin is active; the upgrade to version " . $targetVersion .
                " did not complete.");
        }
    }

    /**
     * End what an unfinished install left behind, and record how the upgrade went.
     *
     * @param mixed $upret What Plugin_Upgrader::upgrade() returned.
     */
    private function settleUpgrade(Plugin_Upgrader $upgrader, $upret, string $targetVersion, string $filesystemMethod): void {
        if ($upret === true) {
            $this->logger->infoMessage("Plugin successfully upgraded to " . $targetVersion);
            return;
        }
        // From cron WordPress starts maintenance mode before installing and ends it only on success.
        // Its own auto-updater ends it after every attempt. A filesystem that failed to connect
        // never started it, and cannot be used to end it.
        global $wp_filesystem;
        if (wp_doing_cron() && $wp_filesystem && !$wp_filesystem->errors->get_error_code()) {
            $upgrader->maintenance_mode(false);
        }
        // WordPress returns no error object for some failures (no filesystem credentials).
        $this->logger->warn("The plugin upgrade to version " . $targetVersion .
            " did not complete (filesystem method: " . $filesystemMethod . "): " .
            ($upret instanceof WP_Error
                ? json_encode($upret->get_error_codes()) . " " . json_encode($upret->get_error_messages())
                : "no error object was returned. Any messages are in the upgrade output."));
    }

    /**
     * The automatic skin collects its messages. The default skin prints them and flushes every
     * output buffer on the way, the caller's included. Call only after the upgrader classes are loaded.
     *
     * Older WordPress (5.0) prints its credential form with submit_button(), which only admin
     * screens load, so asking for credentials nobody has fatals in cron and public requests.
     * There is nobody to fill in that form: the answer is that there are no credentials.
     */
    private function unattendedUpgraderSkin(): Automatic_Upgrader_Skin {
        return new class extends Automatic_Upgrader_Skin {
            /**
             * @param bool|WP_Error $error
             * @param string $context
             * @param bool $allow_relaxed_file_ownership
             */
            public function request_filesystem_credentials($error = false, $context = '', $allow_relaxed_file_ownership = false) {
                $level = ob_get_level();
                try {
                    return parent::request_filesystem_credentials($error, $context, $allow_relaxed_file_ownership);
                } catch (Error $failure) {
                    // The half-printed form holds the FTP host and user name. Keep it out of the log.
                    foreach (ob_get_status(true) as $unusedStatus) {
                        $levelBeforeClose = ob_get_level();
                        if ($levelBeforeClose <= $level) {
                            break;
                        }
                        @ob_end_clean();
                        if (ob_get_level() >= $levelBeforeClose) {
                            break;
                        }
                    }
                    $this->feedback('Could not get filesystem credentials: ' . get_class($failure) . ': ' .
                        $failure->getMessage());
                    return false;
                }
            }
        };
    }
    
    /**
     * @param array<string, mixed> $pluginInfo
     * @return bool
     */
    function shouldUpdate($pluginInfo) {


        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
        $latestVersion = isset($pluginInfo['version']) && is_string($pluginInfo['version']) ? $pluginInfo['version'] : '';

        if (ABJ404_VERSION == $latestVersion) {
            $this->logger->debugMessage("The latest plugin version is already installed (" .
                    ABJ404_VERSION . ").");
            return false;
        }

        // don't overwrite development versions.
        if (version_compare(ABJ404_VERSION, $latestVersion) == 1) {
            $this->logger->infoMessage("Development version: A more recent version is installed than " . 
                    "what is available on the WordPress site (" . ABJ404_VERSION . " / " . 
                     $latestVersion . ").");
            return false;
        }
        
        $server = RequestInput::server();
        $serverName = $server->line('SERVER_NAME') ?? $server->line('HTTP_HOST') ?? '';
        if (in_array($serverName, array('127.0.0.1', '::1', 'localhost'), true)) {
            $this->logger->infoMessage("Update narrowly avoided on localhost.");
            return false;
        }        
        
        // 1.12.0 becomes array("1", "12", "0")
        $myVersionArray = explode(".", ABJ404_VERSION);
        $latestVersionArray = explode(".", $latestVersion);

        // check the latest date to see if it's been long enough to update.
        $lastUpdated = isset($pluginInfo['last_updated']) && is_string($pluginInfo['last_updated']) ? $pluginInfo['last_updated'] : '';
        $lastReleaseDate = new DateTime($lastUpdated);
        $todayDate = new DateTime('@' . ABJ404_Solution_ServiceLocator::clock()->now());
        $dateInterval = $lastReleaseDate->diff($todayDate);
        $daysDifference = $dateInterval->days;
        
        // if there's a new minor version then update.
        // only update if it was released at least 3 days ago.
        if ($myVersionArray[0] == $latestVersionArray[0] && 
        	$myVersionArray[1] == $latestVersionArray[1] && 
        	intval($myVersionArray[2]) < intval($latestVersionArray[2]) &&
        	$daysDifference >= 3) {
        		
            $this->logger->infoMessage("A new minor version is available (" . 
                    $latestVersion . "), currently version " . ABJ404_VERSION . " is installed.");
            return true;
        }

        // An unreadable stored wait falls back to the shipped default, never to
        // 0: the settings page defines 0 as "update immediately", so a corrupt
        // value would otherwise switch this safety delay off.
        $minDaysDifference = ABJ404_Solution_ExactInteger::readOr(
            $options['days_wait_before_major_update'] ?? null,
            0,
            ABJ404_Solution_ExactInteger::readOr(
                ABJ404_Solution_PluginLogicDefaults::defaults()['days_wait_before_major_update'] ?? null,
                0,
                PHP_INT_MAX
            )
        );
        if ($daysDifference >= $minDaysDifference) {
            $this->logger->infoMessage("The latest major version is old enough for updating automatically (" . 
                    $minDaysDifference . "days minimum, version " . $latestVersion . " is " . $daysDifference . 
                    " days old), currently version " . ABJ404_VERSION . " is installed.");
            return true;
        }

        return false;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradePluginUpdate::class);
}
