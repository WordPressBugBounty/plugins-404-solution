<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Registers persistence, view-data, upgrade, cache, and ngram data services.
 */
class ABJ404_Solution_DataServiceRegistration {

    /**
     * @param ABJ404_Solution_ServiceContainer $container
     * @return void
     */
    public static function register($container): void {
        $container->set('db_core', function($c) {
            return new ABJ404_Solution_DatabaseCore(
                $c->get('functions'),
                $c->get('logging')
            );
        });

        $daoModuleDeps = function($c) { return [$c->get('db_core'), $c->get('functions'), $c->get('logging')]; };
        $container->set('content_repository', function($c) use ($daoModuleDeps) {
            return new ABJ404_Solution_ContentRepository(...$daoModuleDeps($c));
        });
        $container->set('redirects_repository', function($c) use ($daoModuleDeps) {
            return new ABJ404_Solution_RedirectsRepository(...$daoModuleDeps($c));
        });
        $container->set('redirects_retention_service', function($c) {
            return new ABJ404_Solution_RedirectsRetentionService(
                $c->get('db_core'),
                $c->get('redirects_repository'),
                $c->get('functions'),
                $c->get('logging')
            );
        });
        $container->set('redirect_dead_destination_checker', function($c) {
            return new ABJ404_Solution_RedirectDeadDestinationChecker(
                $c->get('db_core'),
                $c->get('logging')
            );
        });
        $container->set('logs_repository', function($c) {
            $rollup = new ABJ404_Solution_LogsHitsRollupService(
                $c->get('db_core'),
                $c->get('logging'),
                $c->get('rebuild_health')
            );
            return new ABJ404_Solution_LogsRepository(
                $c->get('db_core'),
                $c->get('functions'),
                $c->get('logging'),
                $c->get('rebuild_health'),
                $rollup
            );
        });
        $container->set('stats_rollup', function($c) {
            $lock = new ABJ404_Solution_StatsRefreshLock($c->get('db_core'));
            $reads = new ABJ404_Solution_StatsReadRepository($c->get('db_core'), $c->get('logs_repository'), $c->get('logging'), $lock);
            $snapshots = new ABJ404_Solution_StatsDashboardSnapshotCache($c->get('logging'));
            return new ABJ404_Solution_StatsRollupService($c->get('db_core'), $snapshots, $reads, $c->get('logging'));
        });
        $container->set('stats_repository', function($c) {
            return new ABJ404_Solution_StatsRepository(
                $c->get('db_core'), $c->get('logs_repository'),
                $c->get('functions'), $c->get('logging')
            );
        });
        $container->set('internal_source_evidence_repository', function($c) {
            return new ABJ404_Solution_InternalSourceEvidenceRepository(
                $c->get('db_core'),
                $c->get('functions')
            );
        });
        $container->set('plugin_update_metadata_repository', function($c) {
            return new ABJ404_Solution_PluginUpdateMetadataRepository(
                $c->get('db_core'), $c->get('functions'), $c->get('logging')
            );
        });
        $container->set('view_read_service', function($c) use ($daoModuleDeps) {
            return self::createViewReadService($c, $daoModuleDeps);
        });
        $container->set('admin_table_reader', function() {
            return new ABJ404_Solution_AdminTableReadRepository(
                static fn(): ABJ404_Solution_DatabaseCore => ABJ404_Solution_ServiceLocator::get('db_core'));
        });
        $container->set('data_access', function($c) {
            return new ABJ404_Solution_DataAccess(new ABJ404_Solution_DataAccessDependencies(array(
                'functions' => $c->get('functions'),
                'logging' => $c->get('logging'),
                'dbCore' => $c->get('db_core'),
                'contentRepo' => $c->get('content_repository'),
                'redirectsRepo' => $c->get('redirects_repository'),
                'retentionService' => $c->get('redirects_retention_service'),
                'logsRepo' => $c->get('logs_repository'),
                'statsRepo' => $c->get('stats_repository'),
                'viewReadService' => $c->get('view_read_service'),
            )));
        });

        $container->set('database_upgrades', function($c) {
            $existing = ABJ404_Solution_DatabaseUpgradesEtc::peekInstance();
            if ($existing instanceof ABJ404_Solution_DatabaseUpgradesEtc) {
                return $existing;
            }
            $upgrades = new ABJ404_Solution_DatabaseUpgradesEtc(
                new ABJ404_Solution_DatabaseUpgradesDependencies(array(
                    'dataAccess' => $c->get('data_access'),
                    'logging' => $c->get('logging'),
                    'functions' => $c->get('functions'),
                    'permalinkCache' => $c->get('permalink_cache'),
                    'syncUtils' => $c->get('sync_utils'),
                    'pluginLogic' => $c->get('plugin_logic'),
                    'ngramFilter' => $c->get('ngram_filter'),
                    'ngramExtractor' => $c->get('ngram_extractor'),
                    'ngramCacheRepository' => $c->get('ngram_cache_repository'),
                    'ngramCoveragePolicy' => $c->get('ngram_coverage_policy'),
                    'ngramRebuilder' => $c->get('ngram_rebuilder'),
                ))
            );
            ABJ404_Solution_DatabaseUpgradesEtc::setInstance($upgrades);
            return $upgrades;
        });

        $container->set('permalink_cache', function($c) {
            return new ABJ404_Solution_PermalinkCache($c->get('content_repository'),
                $c->get('logging'), $c->get('stats_repository'));
        });

        $container->set('ngram_extractor', function($c) {
            return new ABJ404_Solution_NGramExtractor($c->get('functions'), $c->get('logging'));
        });

        $container->set('ngram_similarity', function($c) {
            return new ABJ404_Solution_NGramSimilarity();
        });

        $container->set('ngram_coverage_policy', function($c) {
            return new ABJ404_Solution_NGramCoveragePolicy($c->get('db_core'));
        });

        $container->set('ngram_cache_repository', function($c) {
            return new ABJ404_Solution_NGramCacheRepository(
                $c->get('db_core'),
                $c->get('logging'),
                // Lazy resolver: the policy invalidation hook fires on write but the
                // policy itself doesn't exist when the repo is constructed if both
                // are wired in the same pass. Resolve on demand.
                function() use ($c) { return $c->get('ngram_coverage_policy'); }
            );
        });

        $container->set('ngram_usage_telemetry', function($c) {
            return new ABJ404_Solution_NGramUsageTelemetry();
        });

        $container->set('ngram_cache_emptier', function($c) {
            return new ABJ404_Solution_NGramCacheEmptier(
                $c->get('db_core'),
                $c->get('ngram_coverage_policy'),
                $c->get('logging')
            );
        });

        $container->set('ngram_rebuilder', function($c) {
            return new ABJ404_Solution_NGramRebuilder(
                new ABJ404_Solution_NGramRebuilderDependencies(
                    $c->get('db_core'),
                    $c->get('logging'),
                    $c->get('functions'),
                    $c->get('ngram_extractor'),
                    $c->get('ngram_cache_repository'),
                    $c->get('ngram_coverage_policy')
                )
            );
        });

        $container->set('ngram_filter', function($c) {
            return new ABJ404_Solution_NGramFilter(
                $c->get('db_core'),
                $c->get('logging'),
                $c->get('functions'),
                $c->get('ngram_extractor'),
                $c->get('ngram_similarity'),
                $c->get('ngram_cache_repository'),
                $c->get('ngram_coverage_policy'),
                $c->get('ngram_usage_telemetry')
            );
        });

        $container->set('published_terms_provider', function($c) {
            return new ABJ404_Solution_PublishedTermsProvider(
                $c->get('db_core'),
                $c->get('logging')
            );
        });

        $container->set('term_ngram_coverage_policy', function($c) {
            return new ABJ404_Solution_TermNGramCoveragePolicy(
                $c->get('ngram_filter'),
                $c->get('published_terms_provider'),
                $c->get('logging')
            );
        });

        $container->set('term_candidate_source', function($c) {
            return new ABJ404_Solution_TermCandidateSource(
                $c->get('content_repository'),
                $c->get('ngram_filter'),
                $c->get('published_terms_provider'),
                $c->get('term_ngram_coverage_policy')
            );
        });
    }

    /**
     * @param ABJ404_Solution_ServiceContainer $container
     * @param callable $daoModuleDeps
     * @return ABJ404_Solution_ViewReadService
     */
    private static function createViewReadService($container, $daoModuleDeps) {
        /** @var array{0: ABJ404_Solution_DatabaseCore, 1: ABJ404_Solution_Functions, 2: ABJ404_Solution_Logging} $d */
        $d = $daoModuleDeps($container);
        /** @var ABJ404_Solution_LogsRepository $logsRepository */
        $logsRepository = $container->get('logs_repository');
        /** @var ABJ404_Solution_RedirectsRepository $redirectsRepository */
        $redirectsRepository = $container->get('redirects_repository');
        return new ABJ404_Solution_ViewReadService(
            $d[0], $logsRepository, $redirectsRepository, $d[1], $d[2]
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DataServiceRegistration::class);
}
