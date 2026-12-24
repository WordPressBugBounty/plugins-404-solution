<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Registers frontend runtime, admin presentation, AJAX, and shortcode services.
 */
class ABJ404_Solution_RuntimeServiceRegistration implements ABJ404_Solution_Abj404ServiceRegistrationContract {

    /** @return string[] */
    public static function serviceNames(): array {
        return ABJ404_Solution_Abj404ServiceRegistrationContract::SERVICE_NAMES;
    }

    /**
     * @param ABJ404_Solution_ServiceContainer $container
     * @return void
     */
    public static function register($container): void {
        $container->set('maintenance_drain', function($c) {
            return new ABJ404_Solution_MaintenanceDrain([
                'store' => new ABJ404_Solution_MaintenancePassRepository(),
                'sync' => $c->get('sync_utils'), 'cron' => $c->get('cron_scheduler'),
                'logger' => $c->get('logging'),
                'retention' => $c->get('redirects_retention_service'),
                'database' => $c->get('database_upgrades')->components()->dailyMaintenanceUpgrade(),
            ]);
        });

        $container->set('previous_request_cookie_tracker', function($c) {
            return new ABJ404_Solution_PreviousRequestCookieTracker(
                $c->get('logging')
            );
        });

        $container->set('redirect_chain_walker', function($c) {
            return new ABJ404_Solution_RedirectChainWalker(null, null, $c->get('functions'));
        });

        // The legacy metadata repository owns source reads. This callback
        // composes the Core importer above that Data boundary without making
        // a repository construct its business-policy collaborator.
        $container->set('redirectioner_row_importer', function($c) {
            /**
             * @param array<int, array<string, mixed>> $rows
             * @param array{core: ABJ404_Solution_DatabaseCore, functions: ABJ404_Solution_Functions,
             *   logging: ABJ404_Solution_Logging} $dependencies The source reader's dependencies.
             * @return array{imported: int, issues: array<int, string>}
             */
            return static function(array $rows, array $dependencies): array {
                $core = $dependencies['core'];
                $logger = $dependencies['logging'];
                $importer = new ABJ404_Solution_CrossPluginImporter(
                    new ABJ404_Solution_RedirectsRepository($core, $dependencies['functions'], $logger),
                    $logger,
                    $core
                );
                return $importer->importRows($rows, 'redirectioner');
            };
        });

        $container->set('not_found_response', function($c) {
            return new ABJ404_Solution_NotFoundResponseService(
                new ABJ404_Solution_NotFoundResponseDependencies(
                    $c->get('functions'),
                    $c->get('redirects_repository'),
                    $c->get('logs_repository'),
                    $c->get('logging'),
                    $c->get('options_repository'),
                    $c->get('previous_request_cookie_tracker')
                )
            );
        });

        $container->set('wordpress_connector', function($c) {
            return new ABJ404_Solution_WordPress_Connector(
                new ABJ404_Solution_WordPressConnectorDependencies($c->get('plugin_logic'),
                    $c->get('redirects_repository'), $c->get('logging'), $c->get('functions'),
                    $c->get('spell_checker'), $c->get('logs_repository'), $c->get('stats_repository')));
        });

        $container->set('slug_change_handler', function($c) {
            $delivery = new ABJ404_Solution_PostChangeRedirectDelivery(array(
                'intents' => new ABJ404_Solution_RedirectIntentRepository($c->get('db_core')),
                'redirects' => $c->get('redirects_repository'),
                'transactions' => $c->get('db_core')->transactionExecutor(),
                'options' => $c->get('options_repository'),
                'requestContext' => $c->get('request_context'),
                'clock' => $c->get('clock'), 'logger' => $c->get('logging'),
            ));
            return new ABJ404_Solution_SlugChangeHandler($c->get('content_repository'),
                $c->get('redirects_repository'), $c->get('logging'), $delivery);
        });

        $container->set('auto_redirect_snapshot_service', function($c) {
            return new ABJ404_Solution_AutoRedirectSnapshotService(
                $c->get('redirects_repository'),
                $c->get('options_repository'),
                $c->get('logging'),
                $c->get('content_repository')
            );
        });

        // 'published_posts_provider' is intentionally NOT registered as a shared
        // service. Its only consumer (SpellPostListeners) builds a fresh provider
        // from the content repository it was injected with, because the provider
        // is stateful (batch cursor, restricted ids) and must scan the caller's
        // repository, not a globally-shared one. See
        // ABJ404_Solution_SpellPostListeners::initializePublishedPostsProvider.

        $container->set('sync_utils', function($c) {
            return new ABJ404_Solution_SynchronizationUtils();
        });

        $container->set('request_context', function($c) {
            // Reuse the per-process singleton so callers that reach the
            // context via the class accessor and callers that reach it via
            // this factory share the same intra-request message bus.
            // Producing a fresh instance here forks request-scoped state
            // between the two paths.
            return ABJ404_Solution_RequestContext::resolveForContainer();
        });

        $container->set('ajax_security_gate', function($c) {
            // Build with no captured dependencies: the gate resolves
            // admin_access_policy and logging from the container lazily on each
            // authorization. The container caches this gate instance, so
            // capturing those services here would pin whatever was registered
            // at first resolution and ignore any later re-registration.
            return self::buildAjaxSecurityGate();
        });

        $container->set('ajax_failure_logger', function($c) {
            return self::buildAjaxFailureLogger(ABJ404_Solution_ServiceLocator::get('logging'));
        });

        $container->set('view', function($c) {
            return new ABJ404_Solution_View(
                $c->get('functions'),
                $c->get('plugin_logic'),
                $c->get('view_read_service'),
                $c->get('logging'),
                $c->get('stats_repository')
            );
        });

        $container->set('view_suggestions', function($c) {
            return new ABJ404_Solution_View_Suggestions(
                $c->get('functions')
            );
        });

        $container->set('shortcode', function($c) {
            return new ABJ404_Solution_ShortCode();
        });
    }

    /**
     * Build the AJAX security gate. With no arguments the gate resolves
     * admin_access_policy and logging lazily from the container on each
     * authorization (the robust default). Explicit dependencies may still be
     * passed by callers that want a fixed wiring.
     *
     * @param object|null|string $adminAccessPolicy Service exposing isPluginAdmin().
     * @param object|null|string $logging Service exposing infoMessage().
     * @return ABJ404_Solution_AjaxSecurityGate
     */
    private static function buildAjaxSecurityGate(
        $adminAccessPolicy = ABJ404_Solution_AjaxSecurityGate::RESOLVE_FROM_CONTAINER,
        $logging = ABJ404_Solution_AjaxSecurityGate::RESOLVE_FROM_CONTAINER
    ) {
        return new ABJ404_Solution_AjaxSecurityGate($adminAccessPolicy, $logging);
    }

    /**
     * @param object|null $logging Service exposing writeLineToDebugFile().
     * @return ABJ404_Solution_AjaxFailureLogger
     */
    private static function buildAjaxFailureLogger($logging) {
        return new ABJ404_Solution_AjaxFailureLogger($logging);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RuntimeServiceRegistration::class);
}
