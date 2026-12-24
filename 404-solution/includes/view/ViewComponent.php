<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Abstract base for the concrete View_* components that replaced
 * the legacy ViewTrait_* family. Each component holds:
 *   - typed back-reference to the owning View facade (for external code paths)
 *   - typed sibling references for every other component (for cross-component
 *     calls). Sibling references are set after View constructs all components
 *     via setSiblingComponents(); access via $this->shared, $this->ui, etc.
 *   - the shared dependency graph (functions, plugin logic, logging, the four
 *     repository interfaces, plus the view-build orchestrator)
 *
 * Cross-component access goes through typed sibling properties so PHPStan
 * can fully resolve calls such as $this->optionsPresenter->getCheckedAttr(...). The View facade
 * keeps its __call dispatcher for the (smaller) set of EXTERNAL callers
 * that hold a View instance rather than a component.
 */
abstract class ABJ404_Solution_ViewComponent {

    /** @var ABJ404_Solution_View */
    protected $view;

    /** @var ABJ404_Solution_Functions */
    protected $f;

    /** @var ABJ404_Solution_PluginLogic */
    protected $logic;

    /** @var ABJ404_Solution_Logging */
    protected $logger;

    /** @var ABJ404_Solution_ViewReadServiceInterface */
    protected $viewReadService;

    /** @var ABJ404_Solution_LogsRepositoryInterface */
    protected $logsRepository;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    protected $redirectsRepository;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    protected $contentRepository;

    /** @var ABJ404_Solution_StatsRepositoryInterface */
    protected $statsRepository;

    /** @var ABJ404_Solution_View_Shared */
    protected $shared;

    /** @var ABJ404_Solution_View_UI */
    protected $ui;

    /** @var ABJ404_Solution_View_AdminChrome */
    protected $adminChrome;

    /** @var ABJ404_Solution_View_OptionsPresenter */
    protected $optionsPresenter;

    /** @var ABJ404_Solution_View_Stats */
    protected $stats;

    /** @var ABJ404_Solution_View_Tools */
    protected $tools;

    /** @var ABJ404_Solution_View_Settings */
    protected $settings;

    /** @var ABJ404_Solution_View_SettingsSections */
    protected $settingsSections;

    /** @var ABJ404_Solution_View_SimpleSettings */
    protected $simpleSettings;

    /** @var ABJ404_Solution_View_Redirects */
    protected $redirects;

    /** @var ABJ404_Solution_View_RedirectsTable */
    protected $redirectsTable;

    /** @var ABJ404_Solution_View_CapturedURLsTable */
    protected $capturedURLsTable;

    /** @var ABJ404_Solution_View_RedirectForms */
    protected $redirectForms;

    /** @var ABJ404_Solution_View_ListTableChrome */
    protected $listTableChrome;

    /** @var ABJ404_Solution_View_RedirectTypeUI */
    protected $redirectTypeUI;

    /** @var ABJ404_Solution_View_RedirectConditions */
    protected $redirectConditions;

    /** @var ABJ404_Solution_View_Logs */
    protected $logs;

    /**
     * @param ABJ404_Solution_View $view
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_PluginLogic $pluginLogic
     * @param ABJ404_Solution_Logging $logging
     * @param ABJ404_Solution_ViewReadServiceInterface $viewReadService
     * @param ABJ404_Solution_LogsRepositoryInterface $logsRepository
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepository
     * @param ABJ404_Solution_StatsRepositoryInterface $statsRepository
     */
    public function __construct(
        ABJ404_Solution_View $view,
        $functions,
        $pluginLogic,
        $logging,
        $viewReadService,
        $logsRepository,
        $redirectsRepository,
        $contentRepository,
        $statsRepository
    ) {
        $this->view = $view;
        $this->f = $functions;
        $this->logic = $pluginLogic;
        $this->logger = $logging;
        $this->viewReadService = $viewReadService;
        $this->logsRepository = $logsRepository;
        $this->redirectsRepository = $redirectsRepository;
        $this->contentRepository = $contentRepository;
        $this->statsRepository = $statsRepository;
    }

    /**
     * Wire up sibling component references after all components are constructed.
     * Called once by ABJ404_Solution_View::buildComponents().
     */
    public function setSiblingComponents(
        ABJ404_Solution_View_Shared $shared,
        ABJ404_Solution_View_UI $ui,
        ABJ404_Solution_View_AdminChrome $adminChrome,
        ABJ404_Solution_View_OptionsPresenter $optionsPresenter,
        ABJ404_Solution_View_Stats $stats,
        ABJ404_Solution_View_Tools $tools,
        ABJ404_Solution_View_Settings $settings,
        ABJ404_Solution_View_SettingsSections $settingsSections,
        ABJ404_Solution_View_SimpleSettings $simpleSettings,
        ABJ404_Solution_View_Redirects $redirects,
        ABJ404_Solution_View_RedirectsTable $redirectsTable,
        ABJ404_Solution_View_CapturedURLsTable $capturedURLsTable,
        ABJ404_Solution_View_RedirectForms $redirectForms,
        ABJ404_Solution_View_ListTableChrome $listTableChrome,
        ABJ404_Solution_View_RedirectTypeUI $redirectTypeUI,
        ABJ404_Solution_View_RedirectConditions $redirectConditions,
        ABJ404_Solution_View_Logs $logs
    ): void {
        $this->shared = $shared;
        $this->ui = $ui;
        $this->adminChrome = $adminChrome;
        $this->optionsPresenter = $optionsPresenter;
        $this->stats = $stats;
        $this->tools = $tools;
        $this->settings = $settings;
        $this->settingsSections = $settingsSections;
        $this->simpleSettings = $simpleSettings;
        $this->redirects = $redirects;
        $this->redirectsTable = $redirectsTable;
        $this->capturedURLsTable = $capturedURLsTable;
        $this->redirectForms = $redirectForms;
        $this->listTableChrome = $listTableChrome;
        $this->redirectTypeUI = $redirectTypeUI;
        $this->redirectConditions = $redirectConditions;
        $this->logs = $logs;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ViewComponent::class);
}
