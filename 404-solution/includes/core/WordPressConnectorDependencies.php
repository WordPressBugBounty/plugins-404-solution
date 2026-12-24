<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Optional dependency bundle for
 * {@see ABJ404_Solution_WordPress_Connector::__construct()}.
 *
 * Replaces a 7-positional-parameter constructor (criterion 220 Interface
 * Size). Every field is nullable; the connector keeps its per-field
 * ?? ABJ404_Solution_ServiceLocator::get(...) resolution and its duck-typed logsRepository /
 * statsRepository fallbacks (which inspect the raw redirectsRepository).
 * Fields are untyped to preserve the existing null-tolerant parameters.
 */
// allow-no-test-found: pure dependency-bundle DTO (nullable public fields, constructor-only assignment, no behavior); fields consumed by ABJ404_Solution_WordPress_Connector, which is constructed and exercised in WordPressConnectorStaticMethodsTest and WordPressConnectorAdminLinkFilterTest.
class ABJ404_Solution_WordPressConnectorDependencies {

    /** @var ABJ404_Solution_PluginLogic|null */
    public $pluginLogic;

    /** @var ABJ404_Solution_RedirectsRepository|null */
    public $redirectsRepository;

    /** @var ABJ404_Solution_Logging|null */
    public $logging;

    /** @var ABJ404_Solution_Functions|null */
    public $functions;

    /** @var ABJ404_Solution_SpellChecker|null */
    public $spellChecker;

    /** @var mixed|null */
    public $logsRepository;

    /** @var mixed|null */
    public $statsRepository;

    /**
     * @param ABJ404_Solution_PluginLogic|null $pluginLogic
     * @param ABJ404_Solution_RedirectsRepository|null $redirectsRepository
     * @param ABJ404_Solution_Logging|null $logging
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_SpellChecker|null $spellChecker
     * @param mixed|null $logsRepository
     * @param mixed|null $statsRepository
     */
    public function __construct($pluginLogic = null, $redirectsRepository = null, $logging = null,
            $functions = null, $spellChecker = null, $logsRepository = null, $statsRepository = null) {
        $this->pluginLogic = $pluginLogic;
        $this->redirectsRepository = $redirectsRepository;
        $this->logging = $logging;
        $this->functions = $functions;
        $this->spellChecker = $spellChecker;
        $this->logsRepository = $logsRepository;
        $this->statsRepository = $statsRepository;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WordPressConnectorDependencies::class);
}
