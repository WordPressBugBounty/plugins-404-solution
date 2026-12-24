<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

class ABJ404_Solution_DatabaseUpgradeMultiSite extends ABJ404_Solution_DatabaseUpgradeComponent {

    /**
     * Schedule a background multisite batch operation.
     *
     * @param string $optionPrefix e.g. 'abj404_activation' or 'abj404_upgrade'
     * @param string $hookName     e.g. 'abj404_network_activation_background'
     * @param string $label        Human-readable label for log messages, e.g. 'activation'
     * @param int $alreadyProcessedBlogId Blog ID already processed on this request.
     * @return void
     */
    private function scheduleBackgroundMultisiteBatch(string $optionPrefix, string $hookName, string $label, int $alreadyProcessedBlogId): void {
        $key = ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY;
        $lock = $this->syncUtils->synchronizerAcquireLockTry($key);
        if ($lock !== '') {
            try {
                if (!ABJ404_Solution_OptionShapeRead::networkScalar($optionPrefix . '_in_progress', false)) {
                    $this->saveProcessedBlogs($optionPrefix, array($alreadyProcessedBlogId));
                    if ($optionPrefix === 'abj404_activation') {
                        update_site_option('abj404_activation_in_progress', true);
                    } else {
                        update_site_option('abj404_upgrade_in_progress', true);
                    }
                }
            } finally {
                $this->syncUtils->synchronizerReleaseLock($lock, $key);
            }
        }
        // When another network worker owns the lock, the event itself retains
        // the request. That worker or a later dispatch initializes it safely.
        $scheduled = ABJ404_Solution_ServiceLocator::cronScheduler()->scheduleNetworkMaintenanceWake($hookName, 30);
        if ($scheduled === false) {
            $this->logger->warn("Failed to schedule background multisite $label on the main site.");
        } else {
            $this->logger->infoMessage("Background multisite $label scheduled successfully.");
        }
    }

    /**
     * Process a batch of multisite sites with the given per-site action.
     *
     * @param string $optionPrefix e.g. 'abj404_activation' or 'abj404_upgrade'
     * @param string $hookName     e.g. 'abj404_network_activation_background'
     * @param string $label        Human-readable label for log messages, e.g. 'activation'
     * @param callable $perSiteAction Called for each site (receives int $siteId).
     * @return bool True if all sites are done, false if more batches needed.
     */
    public function processMultisiteBatch(string $optionPrefix, string $hookName, string $label, callable $perSiteAction, ?float $deadline = null): bool {
        if ($optionPrefix !== 'abj404_activation' && $optionPrefix !== 'abj404_upgrade') {
            throw new InvalidArgumentException('Unsupported multisite batch option prefix: ' . esc_html($optionPrefix));
        }
        $processedBlogs = ABJ404_Solution_OptionShapeRead::networkArrayValue($optionPrefix . '_processed_blogs', array());
        if (!is_array($processedBlogs)) {
            $processedBlogs = array();
        }

        $allSitesRaw = get_sites(array('fields' => 'ids', 'number' => 0));
        $allSites = array();
        if (is_array($allSitesRaw)) {
            foreach ($allSitesRaw as $siteId) {
                $siteIdInt = ABJ404_Solution_ExactInteger::read($siteId, 1);
                if ($siteIdInt !== null) {
                    $allSites[] = $siteIdInt;
                }
            }
        }
        $processedBlogIds = array();
        foreach ($processedBlogs as $blogId) {
            $blogIdInt = ABJ404_Solution_ExactInteger::read($blogId, 1);
            if ($blogIdInt !== null) {
                $processedBlogIds[] = $blogIdInt;
            }
        }
        $remainingSites = array_diff($allSites, $processedBlogIds);

        if (empty($remainingSites)) {
            delete_site_option($optionPrefix . '_processed_blogs');
            delete_site_option($optionPrefix . '_in_progress');
            $this->logger->infoMessage("Background multisite $label complete. All sites processed.");
            return true;
        }

        $batchSize = 10;
        $sitesToProcess = array_slice($remainingSites, 0, $batchSize);

        $this->logger->infoMessage(sprintf(
            "Processing multisite $label batch: %d sites (of %d remaining)",
            count($sitesToProcess),
            count($remainingSites)
        ));

        $processedThisRun = 0;
        foreach ($sitesToProcess as $siteId) {
            if ($deadline !== null && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) { break; }
            try {
                switch_to_blog($siteId);
                $this->logger->debugMessage(sprintf("Processing $label for site ID %d...", $siteId));

                $perSiteAction((int)$siteId);

                $processedBlogs[] = $siteId;
                $this->saveProcessedBlogs($optionPrefix, $processedBlogs);

                $this->logger->debugMessage(sprintf("Successfully processed $label for site ID %d", $siteId));
            } catch (Throwable $e) {
                $this->logger->errorMessage(sprintf(
                    "Failed to process $label for site ID %d: %s",
                    $siteId,
                    $e->getMessage()
                ));
                $processedBlogs[] = $siteId;
                $this->saveProcessedBlogs($optionPrefix, $processedBlogs);
            } finally {
                restore_current_blog();
            }
            $processedThisRun++;
        }

        $stillRemaining = count($remainingSites) - $processedThisRun;
        if ($stillRemaining > 0) {
            $this->logger->infoMessage(sprintf(
                "Batch complete. Rescheduling for %d remaining sites.",
                $stillRemaining
            ));
            ABJ404_Solution_ServiceLocator::cronScheduler()->scheduleNetworkMaintenanceWake($hookName, 30);
            return false;
        } else {
            delete_site_option($optionPrefix . '_processed_blogs');
            delete_site_option($optionPrefix . '_in_progress');
            $this->logger->infoMessage("Background multisite $label complete. All sites processed.");
            return true;
        }
    }

    /** @param array<mixed> $processedBlogs */
    private function saveProcessedBlogs(string $optionPrefix, array $processedBlogs): void {
        if ($optionPrefix === 'abj404_activation') {
            update_site_option('abj404_activation_processed_blogs', $processedBlogs);
        } else {
            update_site_option('abj404_upgrade_processed_blogs', $processedBlogs);
        }
    }

    /**
     * Schedule a background activation for all network sites except the one that
     * was just activated synchronously.
     *
     * @param int $alreadyProcessedBlogId Blog ID of the site already activated.
     * @return void
     */
    public function scheduleBackgroundMultisiteActivation(int $alreadyProcessedBlogId): void {
        $this->scheduleBackgroundMultisiteBatch(
            'abj404_activation',
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND,
            'activation',
            $alreadyProcessedBlogId
        );
    }

    /**
     * Process multisite activation in batches (called by WP-Cron).
     *
     * Processes remaining sites that weren't handled during initial activation.
     * Processes up to 10 sites per run to avoid timeouts, then reschedules itself
     * if more sites remain.
     *
     * @return bool True if all sites processed, false if more remain
     */
    public function processMultisiteActivationBatch(?float $deadline = null): bool {
        return $this->processMultisiteBatch(
            'abj404_activation',
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND,
            'activation',
            function (int $siteId): void {
                $this->upgrades()->bootstrapUpgrade()->runInitialCreateTables();
                $this->upgrades()->selfHealUpgrade()->repairTableStorage();
                $this->upgrades()->indexesUpgrade()->createIndexes();
                $this->upgrades()->canonicalUrlBackfillUpgrade()->backfillRedirectsCanonicalUrl();
                $this->upgrades()->bootstrapUpgrade()->renameAbj404TablesToLowerCase();

                // Canonical self-heal prologue runs after schema creation so
                // SelfHealingPrologueReachabilityTest sees per-subsite activation
                // reach the same recovery primitives as the daily cron.
                $this->upgrades()->selfHealUpgrade()->runSelfHealPrologue();

                $this->logic->registerCrons();

                ABJ404_Solution_ServiceLocator::get('version_upgrade')->stampDbVersion();
            }, $deadline
        );
    }

    /**
     * Schedule a background upgrade for all network sites except the one that
     * was just upgraded synchronously.
     *
     * @param int $alreadyProcessedBlogId Blog ID of the site already upgraded.
     * @return void
     */
    public function scheduleBackgroundMultisiteUpgrade(int $alreadyProcessedBlogId): void {
        $this->scheduleBackgroundMultisiteBatch(
            'abj404_upgrade',
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND,
            'upgrade',
            $alreadyProcessedBlogId
        );
    }

    /**
     * Process multisite plugin upgrade in batches (called by WP-Cron).
     *
     * Upgrades remaining sites that weren't handled during the initial upgrade.
     * Processes up to 10 sites per run to avoid timeouts, then reschedules itself
     * if more sites remain.
     *
     * @return bool True if all sites processed, false if more remain.
     */
    public function processMultisiteUpgradeBatch(?float $deadline = null): bool {
        return $this->processMultisiteBatch(
            'abj404_upgrade',
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND,
            'upgrade',
            function (int $siteId): void {
                // Run the full upgrade sequence for this site without going through
                // createDatabaseTables() — that would re-schedule more background tasks.
                $this->upgrades()->tableRepairUpgrade()->correctIssuesBefore();
                $this->upgrades()->bootstrapUpgrade()->runInitialCreateTables();
                $this->upgrades()->selfHealUpgrade()->repairTableStorage();
                $this->upgrades()->indexesUpgrade()->createIndexes();
                $this->upgrades()->canonicalUrlBackfillUpgrade()->backfillRedirectsCanonicalUrl();
                $this->upgrades()->bootstrapUpgrade()->renameAbj404TablesToLowerCase();
                $this->upgrades()->tableRepairUpgrade()->correctIssuesAfter();

                // Canonical self-heal prologue closes the per-subsite upgrade
                // batch so SelfHealingPrologueReachabilityTest can prove the
                // multisite upgrade path reaches the same recovery primitives
                // as the daily cron tick.
                $this->upgrades()->selfHealUpgrade()->runSelfHealPrologue();

                ABJ404_Solution_ServiceLocator::get('version_upgrade')->stampDbVersion();
            }, $deadline
        );
    }

    /**
     * Create tables for all sites in a multisite network.
     *
     * This function iterates through all sites in the network and creates
     * the plugin's database tables for each site. This ensures that when
     * the plugin is network-activated, all sites have the necessary tables.
     *
     * @since 3.0.1
     */
    /** @return void */
    public function createTablesForAllSites() {
        global $wpdb;

        // Get all sites in the network
        $sites = get_sites(array('fields' => 'ids', 'number' => 0));
        $totalSites = count($sites);
        $successCount = 0;
        $failureCount = 0;

        $this->logger->infoMessage(sprintf(
            "Starting network-wide table creation for %d sites.",
            $totalSites
        ));

        foreach ($sites as $siteId) {
            try {
                // Switch to the site
                switch_to_blog($siteId);

                $currentPrefix = $wpdb->prefix;
                $this->logger->debugMessage(sprintf(
                    "Creating tables for site ID %d (prefix: %s)...",
                    $siteId,
                    $currentPrefix
                ));

                // Create tables for this site
                $this->upgrades()->bootstrapUpgrade()->runInitialCreateTables();
                $this->upgrades()->selfHealUpgrade()->repairTableStorage();
                $this->upgrades()->indexesUpgrade()->createIndexes();
                $this->upgrades()->canonicalUrlBackfillUpgrade()->backfillRedirectsCanonicalUrl();

                $successCount++;
                $this->logger->debugMessage(sprintf(
                    "Successfully created tables for site ID %d (prefix: %s)",
                    $siteId,
                    $currentPrefix
                ));

            } catch (Throwable $e) {
                $failureCount++;
                $this->logger->errorMessage(sprintf(
                    "Failed to create tables for site ID %d (prefix: %s): %s",
                    $siteId,
                    $wpdb->prefix,
                    $e->getMessage()
                ));
            } finally {
                // Always restore blog context
                restore_current_blog();
            }
        }

        // Log summary
        $this->logger->infoMessage(sprintf(
            "Network-wide table creation complete: %d successful, %d failed out of %d total sites.",
            $successCount,
            $failureCount,
            $totalSites
        ));

        if ($failureCount > 0) {
            $this->logger->errorMessage(sprintf(
                "Warning: Table creation failed for %d sites. Check error logs for details.",
                $failureCount
            ));
        }
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeMultiSite::class);
}
