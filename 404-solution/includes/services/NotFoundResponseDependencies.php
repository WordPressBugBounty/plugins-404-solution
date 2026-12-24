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
 * {@see ABJ404_Solution_NotFoundResponseService::__construct()}.
 *
 * Replaces a 6-positional-parameter constructor (criterion 220 Interface
 * Size). Every field is nullable; the consumer keeps its per-field
 * `?? ABJ404_Solution_ServiceLocator::get(...)` resolution. Fields are untyped to preserve the
 * constructor's existing null-tolerant interface parameters.
 */
// allow-no-test-found: pure dependency-bundle DTO (nullable public fields, constructor-only assignment, no behavior); fields consumed by ABJ404_Solution_NotFoundResponseService, constructed and exercised in NotFoundResponseServiceTest.
class ABJ404_Solution_NotFoundResponseDependencies {

    /** @var ABJ404_Solution_Functions|null */
    public $functions;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface|null */
    public $redirectsRepo;

    /** @var ABJ404_Solution_LogWriteInterface|null */
    public $logsRepo;

    /** @var ABJ404_Solution_Logging|null */
    public $logging;

    /** @var ABJ404_Solution_PluginLogicOptionsResolver|null */
    public $optionsRepository;

    /** @var ABJ404_Solution_PreviousRequestCookieTracker|null */
    public $previousRequestCookieTracker;

    /** @var ABJ404_Solution_NearMissRecorder|null */
    public $nearMissRecorder;

    /**
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_RedirectsRepositoryInterface|null $redirectsRepo
     * @param ABJ404_Solution_LogWriteInterface|null $logsRepo
     * @param ABJ404_Solution_Logging|null $logging
     * @param ABJ404_Solution_PluginLogicOptionsResolver|null $optionsRepository
     * @param ABJ404_Solution_PreviousRequestCookieTracker|null $previousRequestCookieTracker
     * @param ABJ404_Solution_NearMissRecorder|null $nearMissRecorder
     */
    public function __construct($functions = null, $redirectsRepo = null, $logsRepo = null,
            $logging = null, $optionsRepository = null, $previousRequestCookieTracker = null,
            $nearMissRecorder = null) {
        $this->functions = $functions;
        $this->redirectsRepo = $redirectsRepo;
        $this->logsRepo = $logsRepo;
        $this->logging = $logging;
        $this->optionsRepository = $optionsRepository;
        $this->previousRequestCookieTracker = $previousRequestCookieTracker;
        $this->nearMissRecorder = $nearMissRecorder;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NotFoundResponseDependencies::class);
}
