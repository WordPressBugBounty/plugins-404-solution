<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves legacy class-name lookups against the service container.
 */
class ABJ404_Solution_LegacyInstanceResolver {

    /**
     * @param string $className The class name to get an instance of
     * @return mixed The service instance
     * @throws Exception when no service or singleton fallback can resolve the class
     */
    public static function resolve($className) {
        $className = ABJ404_Solution_PluginClassLoader::canonicalName($className);
        $container = ABJ404_Solution_ServiceContainer::getInstance();

        // Map class names to service names.
        $serviceMap = array(
            'ABJ404_Solution_Functions' => 'functions',
            'ABJ404_Solution_Logging' => 'logging',
            'ABJ404_Solution_DataAccess' => 'data_access',
            'ABJ404_Solution_PluginLogic' => 'plugin_logic',
            'ABJ404_Solution_View' => 'view',
            'ABJ404_Solution_SpellChecker' => 'spell_checker',
            'ABJ404_Solution_WordPress_Connector' => 'wordpress_connector',
            // Error handler is static; no instance.
            'ABJ404_Solution_DatabaseUpgradesEtc' => 'database_upgrades',
            'ABJ404_Solution_PermalinkCache' => 'permalink_cache',
            'ABJ404_Solution_NGramFilter' => 'ngram_filter',
            'ABJ404_Solution_SlugChangeHandler' => 'slug_change_handler',
            // PublishedPostsProvider is intentionally not a shared service; its
            // getInstance() builds a fresh instance, so legacy resolution falls
            // through to that below rather than a container lookup.
            'ABJ404_Solution_SynchronizationUtils' => 'sync_utils',
            'ABJ404_Solution_View_Suggestions' => 'view_suggestions',
            'ABJ404_Solution_ShortCode' => 'shortcode',
            'ABJ404_Solution_RequestContext' => 'request_context',
            'ABJ404_Solution_NotFoundResponseService' => 'not_found_response',
            'ABJ404_Solution_PreviousRequestCookieTracker' => 'previous_request_cookie_tracker',
            'ABJ404_Solution_RequestIgnoreNormalizer' => 'request_ignore_normalizer',
        );

        if (isset($serviceMap[$className])) {
            return $container->get($serviceMap[$className]);
        }

        // Fallback to calling the class's getInstance() method.
        if (method_exists($className, 'getInstance')) {
            /** @var callable(): mixed $callback */
            $callback = array($className, 'getInstance');
            return call_user_func($callback);
        }

        throw new Exception('Cannot get instance of class: ' . \esc_html($className)); // allow-raw-error: pre-existing programmer assertion
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LegacyInstanceResolver::class);
}
