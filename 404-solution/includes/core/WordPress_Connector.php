<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\Outbox;

/* Functions in this class should only be for plugging into WordPress listeners (filters, actions, etc).  */

class ABJ404_Solution_WordPress_Connector {

	/** @var self|null */
	private static $instance = null;
	/**
	 * Test seam: install or clear the cached singleton instance without
	 * private-field reflection. Pass null to reset between tests; pass a
	 * configured instance (or double) to install it. Mirrors the setInstance()
	 * contract on DataAccess / PluginLogic (M105 singleton-reset seam).
	 *
	 * @param self|null $instance
	 * @return void
	 */
	public static function setInstance($instance) {
	    self::$instance = $instance;
	}


	/** @var ABJ404_Solution_PluginLogic */
	private $logic;

		/** @var ABJ404_Solution_RedirectsRepository */ private $redirectsRepository;

		/** @var mixed */ private $logsRepository;

		/** @var mixed */ private $statsRepository;

	/** @var ABJ404_Solution_Logging */
	private $logger;

	/** @var ABJ404_Solution_Functions */
	private $f;

	/** @var ABJ404_Solution_SpellChecker */
	private $spellChecker;

	/** @var ABJ404_Solution_FrontendRequestPipeline|null */
	private $frontendPipeline = null;

	/**
	 * Constructor with dependency injection.
	 *
	 * @param ABJ404_Solution_WordPressConnectorDependencies|null $deps
	 */
	public function __construct(?ABJ404_Solution_WordPressConnectorDependencies $deps = null) {
		$deps = $deps ?? new ABJ404_Solution_WordPressConnectorDependencies();
		$redirectsRepository = $deps->redirectsRepository;
		$this->logic = $deps->pluginLogic !== null ? $deps->pluginLogic : ABJ404_Solution_ServiceLocator::get('plugin_logic');
		$this->redirectsRepository = $redirectsRepository !== null ? $redirectsRepository : ABJ404_Solution_ServiceLocator::get('redirects_repository');
		$this->logger = $deps->logging !== null ? $deps->logging : ABJ404_Solution_ServiceLocator::get('logging');
		$this->f = $deps->functions !== null ? $deps->functions : ABJ404_Solution_ServiceLocator::get('functions');
		$this->spellChecker = $deps->spellChecker !== null ? $deps->spellChecker : ABJ404_Solution_ServiceLocator::get('spell_checker');
		$this->logsRepository = $deps->logsRepository !== null ? $deps->logsRepository :
			(is_object($redirectsRepository) && method_exists($redirectsRepository, 'logRedirectHit') ? $redirectsRepository : ABJ404_Solution_ServiceLocator::get('logs_repository'));
		$this->statsRepository = $deps->statsRepository !== null ? $deps->statsRepository :
			(is_object($redirectsRepository) && method_exists($redirectsRepository, 'getCapturedCountForNotification')
				? $redirectsRepository
				: ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__));
	}

	/** @return ABJ404_Solution_FrontendRequestPipeline */
	private function getFrontendPipeline() {
		if ($this->frontendPipeline !== null) {
			return $this->frontendPipeline;
		}

		$matchingEngines = [];
		if (class_exists('ABJ404_Solution_ServiceContainer')) {
			$engines = ABJ404_Solution_ServiceContainer::safeGet('matching_engines');
			if (is_array($engines)) {
				$matchingEngines = $engines;
			}
		}

		$dependencies = new ABJ404_Solution_FrontendPipelineDependencies(
			$this->logic,
			$this->redirectsRepository,
			$this->logger,
			$this->f,
			$this->spellChecker,
			$matchingEngines,
			$this->logsRepository,
			ABJ404_Solution_ServiceLocator::get('not_found_response'),
			ABJ404_Solution_ServiceLocator::get('request_ignore_normalizer'),
			ABJ404_Solution_ServiceLocator::get('previous_request_cookie_tracker')
		);
		$this->frontendPipeline = new ABJ404_Solution_FrontendRequestPipeline($dependencies);
		return $this->frontendPipeline;
	}

	public function getCapturedCountForNotification(): int {
		if (!is_object($this->statsRepository) || !method_exists($this->statsRepository, 'getCapturedCountForNotification')) { return 0; } try { return (int)call_user_func(array($this->statsRepository, 'getCapturedCountForNotification')); } catch (Throwable $e) {
			if (is_object($this->logger) && method_exists($this->logger, 'errorMessage')) { $this->logger->errorMessage('Captured-count notification lookup failed: ' . $e->getMessage(), $e instanceof Exception ? $e : null); } else { $this->logWarning('Captured-count notification lookup failed: ' . $e->getMessage()); } return 0; }
	}

	/** @return ABJ404_Solution_PluginLogic */
	public function getPluginLogic() {
		return $this->logic;
	}

	/** @return ABJ404_Solution_Logging */
	public function getLogger() {
		return $this->logger;
	}

	/** @return self */
	public static function getInstance() {
		if (self::$instance !== null) {
			return self::$instance;
		}

		// If the DI container is initialized, prefer it.
		if (class_exists('ABJ404_Solution_ServiceContainer')) {
			$svc = ABJ404_Solution_ServiceContainer::safeGet('wordpress_connector');
			if ($svc instanceof self) {
				self::$instance = $svc;
				return self::$instance;
			}
		}

		self::$instance = new ABJ404_Solution_WordPress_Connector();

		return self::$instance;
	}

    /** Setup.
	 * @return void
	 */
    static function init() {
        ABJ404_Solution_WordPressHookRegistrar::registerAll(self::wordpressHookCallbacks());
    }

    /**
     * @return array<string, callable-string>
     */
    private static function wordpressHookCallbacks(): array {
        return array(
            'settings_link' => __CLASS__ . '::addSettingsLinkToPluginPage',
            'plugin_row_meta' => __CLASS__ . '::addPluginRowMeta',
            'review_notice' => 'ABJ404_Solution_ReviewFeedback::echoDashboardNotification',
            'review_redirects' => 'ABJ404_Solution_ReviewFeedback::handleResponseRedirects',
            'settings_page' => __CLASS__ . '::addMainSettingsPageLink',
            'admin_assets' => __CLASS__ . '::add_scripts',
            'plugins_page_assets' => __CLASS__ . '::enqueueSupportRequestAssetsOnPluginsPage',
            'admin_theme_css' => 'ABJ404_Solution_AdminThemeManager::outputCriticalThemeCSS',
            'ajax_view_logs' => 'ABJ404_Solution_Ajax_ViewLogs::echoViewLogsFor',
            'ajax_trash_link' => 'ABJ404_Solution_Ajax_TrashLink::trashAction',
            'ajax_redirect_to_pages' => 'ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::echoRedirectToPages',
            'ajax_update_options' => 'ABJ404_Solution_Ajax_UpdateOptions::updateOptions',
            'ajax_load_gsc_section' => 'ABJ404_Solution_Ajax_LoadGscSection::loadGscSection',
            'ajax_trend_data' => 'ABJ404_Solution_Ajax_TrendData::echoTrendData',
            'ajax_cross_plugin_preview' => 'ABJ404_Solution_Ajax_CrossPluginImporter::handlePreview',
            'ajax_gsc_oauth_callback' => 'ABJ404_Solution_GscOAuthHandler::handleCallback',
            'ajax_gsc_revoke' => 'ABJ404_Solution_GscOAuthHandler::handleRevoke',
            // A retained old registrar still requests this key during an update.
            'ajax_compute_suggestions' => 'ABJ404_Solution_Ajax_SuggestionCompute::computeSuggestions',
            'ajax_poll_suggestions' => 'ABJ404_Solution_Ajax_SuggestionPolling::pollSuggestions',
        );
    }

    /** Include things necessary for ajax.
     * @param string $hook
     * @return void
     */
    static function add_scripts($hook) {
        ABJ404_Solution_AdminAssetEnqueuer::addScripts($hook, array('ABJ404_Solution_AdminRuntimeErrorNotice', 'reportAdminRuntimeError'));
    }

    /**
     * Enqueue the reusable support-request button assets. Loaded on
     * every plugin admin page so any screen can drop a
     * SupportRequestButton::render() mount-point without a per-screen
     * enqueue checklist that drifts as new mount points are added.
     *
     * The inline bootstrap exposes window.ABJ404.ajaxurl plus
     * window.ABJ404.nonces.{support_request, support_request_preview}
     * so the JS client and the modal component can both reach the
     * nonces without wp_localize_script's per-handle binding.
     *
     * @return void
     */
    /**
     * Enqueue the support-request button assets specifically for the
     * wp-admin/plugins.php screen so the row-meta link added by
     * `addPluginRowMeta()` can open its consent modal in-place. The
     * plugin's main `add_scripts()` enqueue is gated to the plugin's
     * settings page and would skip plugins.php otherwise.
     *
     * Scope: this hook runs on every admin page but no-ops unless the
     * current screen is plugins.php, keeping the asset footprint tight.
     *
     * @param string $hook the admin page slug WP passes to admin_enqueue_scripts
     * @return void
     */
    static function enqueueSupportRequestAssetsOnPluginsPage($hook) {
        ABJ404_Solution_AdminAssetEnqueuer::enqueueSupportRequestAssetsOnPluginsPage(
            $hook,
            array('ABJ404_Solution_AdminRuntimeErrorNotice', 'reportAdminRuntimeError')
        );
    }

    /**
     * @param string $content
     * @return string
     */
    static function remove_admin_footer_text($content) {
        return '';
    }

    /** Add the "Settings" link to the WordPress plugins page (next to activate/deactivate and edit).
     * @param array<int|string, string> $links
     * @param string $pluginFile The plugin basename supplied by the Plugins screen.
     * @return array<int|string, string>
     */
    static function addSettingsLinkToPluginPage($links, $pluginFile = ABJ404_NAME) {
        if ($pluginFile !== ABJ404_NAME) {
            return $links;
        }
        $instance = class_exists('ABJ404_Solution_ServiceContainer', false)
            && ABJ404_Solution_ServiceContainer::isInitialized() ? self::getInstance() : null;

        if (!is_array($links)) {
            if ($instance !== null) {
                $instance->logger->infoMessage('Expected an array of plugin action links (received type ' .
                    gettype($links) . '). Check plugins modifying the plugin_action_links filter.');
            }
            $links = array();
        }

        $isPluginAdmin = $instance === null ? ABJ404_Solution_LeanBootRegistrar::showsSettingsLink()
            : ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin();
        if (!is_admin() || !$isPluginAdmin) {
            if ($instance !== null) {
                $instance->logger->logUserCapabilities("addSettingsLinkToPluginPage");
            }
            return $links;
        }

        $settings_link = self::renderPluginRowLink(
            esc_url('options-general.php?page=' . ABJ404_PP . '&subpage=abj404_options'),
            esc_html__('Settings', '404-solution')
        );
        array_unshift($links, $settings_link);

        $debugExplanation = __('Debug Log', '404-solution');
        $debugLogLink = '?page=' . ABJ404_PP . '&subpage=abj404_debugfile';
        $debugExplanation = self::renderPluginRowLink(
            esc_url('options-general.php' . $debugLogLink),
            esc_html($debugExplanation),
            ' target="_blank"'
        );
        array_push($links, $debugExplanation);

        return $links;
    }

    /**
     * Adds a "Send debug log to developer" link to the plugin row on
     * the Plugins page. The link opens the support-request consent
     * modal in-place on wp-admin/plugins.php (handled by
     * support-request-button.js, which attaches to elements matching
     * .abj404-support-request-link). Opening in-place is deliberate:
     * the Plugins listing is the screen an admin reaches when the
     * plugin's own Settings page is broken, so the modal must not
     * depend on Settings rendering correctly.
     *
     * The href falls back to the same-page anchor `#abj404-support-request`
     * so the link is still well-formed if support-request-button.js
     * fails to load. The modal itself is the only path that transmits
     * the support-request payload; clicking the link never POSTs.
     *
     * @param array<int|string, string> $links
     * @param string $file
     * @return array<int|string, string>
     */
    static function addPluginRowMeta($links, $file) {
        if ($file !== ABJ404_NAME) {
            return $links;
        }
        $links[] = self::renderTemplate('supportRequestInlineLink.html', array(
            '{triggered_from}'       => esc_attr('plugins_row_action'),
            '{context_summary_attr}' => '',
            '{label}'                => esc_html__('Send debug log to developer', '404-solution'),
        ));
        return $links;
    }

    /**
     * @param string $href
     * @param string $label
     * @param string $targetAttr
     * @return string
     */
    private static function renderPluginRowLink(string $href, string $label, string $targetAttr = ''): string {
        return self::renderTemplate('pluginRowLink.html', array(
            '{href}'        => $href,
            '{target_attr}' => $targetAttr,
            '{label}'       => $label,
        ));
    }

    /**
     * @param string $templateName
     * @param array<string, string> $replacements
     * @return string
     */
    private static function renderTemplate(string $templateName, array $replacements): string {
        $template = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/' . $templateName,
            false
        );
        // One pass (KD-596): a value is never re-scanned for the other tokens.
        return strtr($template, $replacements);
    }

    /** This is called directly by php code inserted into the page by the user.
     * Code: <?php if (!empty($abj404connector)) {$abj404connector->suggestions(); } ?>
     * @global type $abj404shortCode
     */
    /** @return void */
    function suggestions() {
        if (is_404()) {
            echo do_shortcode('[' . ABJ404_SHORTCODE_NAME . ']');
        }
    }

    /** @return void */
    function processRedirectAllRequests() {
        $this->getFrontendPipeline()->processRedirectAllRequests();
    }
    /**
     * Process the 404s
     */
    /** @return void */
    function process404() {
        $this->getFrontendPipeline()->process404();
    }

    /** Adds a link under the "Settings" link to the plugin page.
     * @global string $menu
     * @global type $abj404dao
     * @global type $abj404logic
     * @global type $abj404logging
     */
    /** @return void */
    static function addMainSettingsPageLink() {
        // The menu must ALWAYS be registered so the admin page is accessible.
        // Wrap all pre-registration logic in try/catch — if anything fails
        // (missing tables, broken service container, etc.), fall through to
        // register the menu with safe defaults.
        $menuBadge = '';
        $menuLocation = '';

        try {
            $instance = self::getInstance();

            if (!is_admin() || !ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin()) {
                $instance->logger->logUserCapabilities("addMainSettingsPageLink");
                return;
            }

            // Use skip_db_check=true so menu registration never triggers
            // updateToNewVersion() — that can hang on slow database upgrades
            // and block the entire admin page from rendering.
            $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
            $menuLocation = isset($options['menuLocation']) ? $options['menuLocation'] : '';

            // Admin notice badge
            if (isset($options['admin_notification']) && $options['admin_notification'] != '0'
                && !ABJ404_Solution_CoreAdminListRequest::isRequested()) {
                $captured = $instance->getCapturedCountForNotification();
                if ($captured >= $options['admin_notification']) {
                    $menuBadge = self::capturedCountBadge($captured);
                }
            }
        } catch (\Throwable $e) {
            // Something failed before menu registration. Continue with defaults
            // so the admin page is still accessible for debugging. Surface the
            // failure through the plugin log so it isn't completely invisible.
            self::logWarningUsingLogger(
                isset($instance) && $instance instanceof self ? $instance->logger : null,
                'addMainSettingsPageLink pre-registration failed: ' . $e->getMessage()
            );
        }

        self::registerSettingsMenu($menuLocation === 'settingsLevel', $menuBadge);
    }

    /**
     * The Plugins list owns row links, support assets and the shared deactivation survey.
     */
    public static function registerPluginsScreen(): void {
        if (!empty($GLOBALS['abj404_full_boot_started'])) {
            return;
        }
        $runtime = ABJ404_Solution_SharedRuntime::get();
        ABJ404_Solution_BootCapture::complete($runtime);
        $outbox = $runtime !== null ? $runtime->outbox() : null;
        if ($outbox instanceof Outbox) {
            // Delivery needs the full app's consent reader and runs on its own hooks.
            $outbox->stopShutdownDrain();
        }
        ABJ404_Solution_GuardedHooks::addFilter('plugin_action_links',
            array(self::class, 'addSettingsLinkToPluginPage'), 10, 2);
        ABJ404_Solution_GuardedHooks::addFilter('plugin_row_meta', array(self::class, 'addPluginRowMeta'), 10, 2);
        ABJ404_Solution_GuardedHooks::addAction('admin_enqueue_scripts',
            array(self::class, 'enqueueSupportRequestAssetsOnPluginsPage'), 11);
    }

    private static function registerSettingsMenu(bool $topLevel, string $menuBadge): void {
        global $menu;
        $pluginName = defined('ABJ404_PLUGIN_NAME') ? ABJ404_PLUGIN_NAME : PLUGIN_NAME;
        $pageCallback = 'abj404_admin_page_callback';
        // The menu title carries the badge; the page title becomes the browser tab title and stays plain text.
        if ($topLevel) {
            // this adds the settings link at the same level as the "Tools" and "Settings" menu items.
            $pageHook = add_menu_page($pluginName, $pluginName . $menuBadge, 'manage_options', ABJ404_PP, $pageCallback);
        } else {
            // this adds the settings link at Settings->404 Solution.
            $pageHook = add_submenu_page('options-general.php', $pluginName, $pluginName . $menuBadge, 'manage_options', ABJ404_PP, $pageCallback);
            // Like Plugins and Dashboard, the parent of an entry that has a badge shows the same badge.
            if ($menuBadge !== '' && is_array($menu)) {
                foreach ($menu as $position => $parentEntry) {
                    if (is_array($parentEntry) && isset($parentEntry[0], $parentEntry[2]) && $parentEntry[2] === 'options-general.php') {
                        $parentTitle = (string)$parentEntry[0];
                        if (strpos($parentTitle, 'update-plugins') === false) {
                            $parentEntry[0] = $parentTitle . $menuBadge;
                            $menu[$position] = $parentEntry;
                        }
                        break;
                    }
                }
            }
        }
        $GLOBALS['abj404_settingsPageName'] = $pageHook;
        ABJ404_Solution_GuardedHooks::contain((string)$pageHook, $pageCallback);
    }

    /**
     * The small count badge WordPress shows beside a menu entry that needs attention.
     * One place builds it, so the plugin's own entry and the Settings parent cannot disagree.
     *
     * @param int $captured The captured 404 count to show.
     * @return string HTML to append to a menu title, preceded by a space.
     */
    private static function capturedCountBadge(int $captured): string {
        $count = esc_html((string)$captured);
        return " <span class='update-plugins count-" . $count . "'><span class='update-count'>" . $count . "</span></span>";
    }

    private function logWarning(string $message): void {
        self::logWarningUsingLogger($this->logger, $message);
    }

    private static function logWarningUsingLogger(?object $logger, string $message): void {
        if (is_object($logger) && method_exists($logger, 'warn')) {
            $logger->warn($message);
            return;
        }

        $resolvedLogger = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('logging') : null;
        if (is_object($resolvedLogger) && method_exists($resolvedLogger, 'warn')) {
            $resolvedLogger->warn($message);
            return;
        }

        abj404_logPhpFallback('service-resolution-fallback', $message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WordPress_Connector::class);
}
