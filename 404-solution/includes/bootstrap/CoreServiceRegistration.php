<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Registers low-level infrastructure services used by all later bootstrap layers.
 */
class ABJ404_Solution_CoreServiceRegistration {

    /**
     * @param ABJ404_Solution_ServiceContainer $container
     * @return void
     */
    public static function register($container): void {
        $container->set('mb_string_adapter', function($c) {
            if (extension_loaded('mbstring')) {
                return ABJ404_Solution_MbStringAdapterMb::getInstance();
            }
            return ABJ404_Solution_MbStringAdapterPreg::getInstance();
        });

        $container->set('regex_helper', function($c) {
            if (extension_loaded('mbstring')) {
                return ABJ404_Solution_RegexHelperMb::getInstance();
            }
            return ABJ404_Solution_RegexHelperPreg::getInstance();
        });

        $container->set('functions', function($c) {
            return new ABJ404_Solution_Functions(
                $c->get('logging'),
                $c->get('request_context'),
                $c->get('mb_string_adapter'),
                $c->get('regex_helper')
            );
        });

        $container->set('url_encoder', function($c) {
            return new ABJ404_Solution_UrlEncoder($c->get('mb_string_adapter'), $c->get('regex_helper'));
        });

        $container->set('sanitizer', function($c) {
            return new ABJ404_Solution_Sanitizer($c->get('mb_string_adapter'));
        });

        $container->set('query_string_helper', function($c) {
            return new ABJ404_Solution_QueryStringHelper($c->get('sanitizer'), $c->get('logging'));
        });

        $container->set('logging', function($c) {
            return ABJ404_Solution_Logging::createForContainer();
        });

        $container->set('clock', function($c) {
            return new ABJ404_Solution_SystemClock();
        });

        $container->set('cron_scheduler', function($c) {
            return new ABJ404_Solution_CronScheduler(
                $c->get('clock'),
                $c->get('logging')
            );
        });

        $container->set('rebuild_health', function($c) {
            return new ABJ404_Solution_RebuildHealthState(
                $c->get('clock'),
                $c->get('logging')
            );
        });
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CoreServiceRegistration::class);
}
