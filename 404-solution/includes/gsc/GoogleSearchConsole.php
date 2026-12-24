<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/GscConfig.php';
require_once __DIR__ . '/GscRenewalFailure.php';
require_once __DIR__ . '/GscOAuthTokenStore.php';
require_once __DIR__ . '/GscSearchAnalyticsClient.php';
require_once __DIR__ . '/GscAdminSectionRenderer.php';

/**
 * Composition root for the Google Search Console integration.
 *
 * Wires the three collaborators that do the real work and exposes them through
 * accessors. OAuth/token state, Search Analytics querying, and admin rendering
 * live in those collaborators; callers reach the behaviour they need via
 * {@see oauthStore()}, {@see searchAnalytics()}, and {@see renderer()}.
 *
 * Config constants are re-exported here as a stable reference surface for
 * callers and tests (the values themselves live in ABJ404_Solution_GscConfig).
 */
class ABJ404_Solution_GoogleSearchConsole {

    const OPTION_KEY        = ABJ404_Solution_GscConfig::OPTION_KEY;
    const TOKEN_OPTION_KEY  = ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY;
    const ERROR_OPTION_KEY  = ABJ404_Solution_GscConfig::ERROR_OPTION_KEY;
    const TRANSIENT_KEY     = ABJ404_Solution_GscConfig::TRANSIENT_KEY;
    const TRANSIENT_TTL     = ABJ404_Solution_GscConfig::TRANSIENT_TTL;

    const CRON_HOOK               = ABJ404_Solution_GscConfig::CRON_HOOK;
    const BACKGROUND_REFRESH_HOOK = ABJ404_Solution_GscConfig::BACKGROUND_REFRESH_HOOK;
    const LOCK_TRANSIENT_KEY      = ABJ404_Solution_GscConfig::LOCK_TRANSIENT_KEY;
    const LOCK_TTL                = ABJ404_Solution_GscConfig::LOCK_TTL;
    const LAST_FETCH_OPTION_KEY   = ABJ404_Solution_GscConfig::LAST_FETCH_OPTION_KEY;
    const STALE_THRESHOLD         = ABJ404_Solution_GscConfig::STALE_THRESHOLD;

    const OAUTH_AUTH_URL  = ABJ404_Solution_GscConfig::OAUTH_AUTH_URL;
    const OAUTH_TOKEN_URL = ABJ404_Solution_GscConfig::OAUTH_TOKEN_URL;
    const API_BASE_URL    = ABJ404_Solution_GscConfig::API_BASE_URL;
    const SCOPE           = ABJ404_Solution_GscConfig::SCOPE;

    /** Base URL of the centralized OAuth proxy Worker. */
    const CENTRALIZED_AUTH_URL = ABJ404_Solution_GscConfig::CENTRALIZED_AUTH_URL;

    const CENTRALIZED_CALLBACK_SECRET_TRANSIENT_PREFIX = ABJ404_Solution_GscConfig::CENTRALIZED_CALLBACK_SECRET_TRANSIENT_PREFIX;
    const CENTRALIZED_CALLBACK_SECRET_TTL              = ABJ404_Solution_GscConfig::CENTRALIZED_CALLBACK_SECRET_TTL;

    /** @var ABJ404_Solution_GscOAuthTokenStore */
    private $oauthStore;

    /** @var ABJ404_Solution_GscSearchAnalyticsClient */
    private $searchAnalytics;

    /** @var ABJ404_Solution_GscAdminSectionRenderer */
    private $renderer;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger) {
        $this->oauthStore = new ABJ404_Solution_GscOAuthTokenStore($logger);
        $this->searchAnalytics = new ABJ404_Solution_GscSearchAnalyticsClient($logger, $this->oauthStore);
        $this->renderer = new ABJ404_Solution_GscAdminSectionRenderer($this->oauthStore, $this->searchAnalytics);
    }

    /**
     * OAuth credentials, token lifecycle, integration state, and last-error storage.
     *
     * @return ABJ404_Solution_GscOAuthTokenStore
     */
    public function oauthStore(): ABJ404_Solution_GscOAuthTokenStore {
        return $this->oauthStore;
    }

    /**
     * Search Analytics querying, cache reads/writes, fetch locking, and background refresh.
     *
     * @return ABJ404_Solution_GscSearchAnalyticsClient
     */
    public function searchAnalytics(): ABJ404_Solution_GscSearchAnalyticsClient {
        return $this->searchAnalytics;
    }

    /**
     * Renders the GSC admin settings/status card.
     *
     * @return ABJ404_Solution_GscAdminSectionRenderer
     */
    public function renderer(): ABJ404_Solution_GscAdminSectionRenderer {
        return $this->renderer;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GoogleSearchConsole::class);
}
