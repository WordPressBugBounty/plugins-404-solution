<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Parameter object for the add/edit redirect form renderer,
 * {@see ABJ404_Solution_View_RedirectForms::echoEditRedirect()}.
 *
 * Replaces a 9-positional-parameter method signature (criterion 220
 * Interface Size). Plain data carrier read directly by the consumer.
 */
// allow-no-test-found: pure parameter-object DTO (typed public fields, constructor-only assignment, no behavior); fields consumed by View_RedirectForms::echoEditRedirect(), exercised in ViewFormRenderingTest and EditRedirectNativeFormShapeTest.
class ABJ404_Solution_EditRedirectFormContext {

    /** @var string */
    public string $destination;

    /** @var string */
    public string $codeSelected;

    /** @var string */
    public string $label;

    /** @var string|null */
    public ?string $sourcePage;

    /** @var string|null */
    public ?string $filter;

    /** @var string|null */
    public ?string $orderby;

    /** @var string|null */
    public ?string $order;

    /** @var string */
    public string $startDate;

    /** @var string */
    public string $endDate;

    /**
     * @param string $destination
     * @param string $codeSelected
     * @param string $label
     * @param string|null $sourcePage
     * @param string|null $filter
     * @param string|null $orderby
     * @param string|null $order
     * @param string $startDate
     * @param string $endDate
     */
    public function __construct(string $destination, string $codeSelected, string $label,
            ?string $sourcePage = null, ?string $filter = null, ?string $orderby = null,
            ?string $order = null, string $startDate = '', string $endDate = '') {
        $this->destination = $destination;
        $this->codeSelected = $codeSelected;
        $this->label = $label;
        $this->sourcePage = $sourcePage;
        $this->filter = $filter;
        $this->orderby = $orderby;
        $this->order = $order;
        $this->startDate = $startDate;
        $this->endDate = $endDate;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_EditRedirectFormContext::class);
}
