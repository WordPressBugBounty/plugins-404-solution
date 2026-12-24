<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The trace of one redirect forecast: the front end's own trace plus what the forecast reads back from the walk,
 * which rule answered and how a walk that no step answered ended.
 *
 * The visitor's trace is {@see ABJ404_Solution_FrontendPipelineTrace} exactly as the previous release shipped it. A
 * request that is running while the plugin updates creates that trace once, with the old class, and hands it to every
 * step loaded afterwards, so a method added to it would be missing on the copy the request already holds. What only
 * the forecast needs therefore lives on this subclass, and the steps tell it through the static notes below, which do
 * nothing for any other trace (PluginUpdateReleasedClassConstantsTest holds the carrier to its released members).
 */
final class ABJ404_Solution_ForecastTrace extends ABJ404_Solution_FrontendPipelineTrace {

    /** The walk ended at the ignore list: the request is one the admin put off limits. */
    const END_IGNORED = 'ignored';

    /** The walk went through every step and no step answered: the visitor gets the 404 page. */
    const END_NO_RULE = 'no_rule';

    /**
     * WordPress found the address (it is not a 404) and no rule redirected it: the visitor gets the page
     * WordPress found. Only a visit that does not reach the 404 walk ends here.
     */
    const END_SERVED = 'served';

    /** @var string|null */
    private $end = null;

    /** @var array{kind: string, id: int, pattern: string, status: int}|null */
    private $appliedRule = null;

    /**
     * Note the rule the dispatcher is answering the request with, when the walk is a forecast. A later rule
     * replaces it: a rule whose redirect is refused (it would loop) hands the request on to the next step, which
     * may apply another.
     *
     * Keep the 4.4.3 signature for requests that already loaded a dispatcher before WordPress replaced the plugin.
     * Current steps record their named fields through {@see ABJ404_Solution_ForecastRule}.
     *
     * @param ABJ404_Solution_FrontendPipelineTrace $trace The trace held by the current walk.
     * @param string $kind The step that answered the request.
     * @param int $id The rule's row ID.
     * @param string $pattern The matching pattern for a regex rule.
     * @param int $status The rule row's own status (manual, automatic or regex).
     */
    public static function noteAppliedRule(ABJ404_Solution_FrontendPipelineTrace $trace, string $kind, int $id, string $pattern = '', int $status = 0): void {
        if ($trace instanceof self) {
            $trace->appliedRule = array('kind' => $kind, 'id' => $id, 'pattern' => $pattern, 'status' => $status);
        }
    }

    /**
     * Note that the walk ended without a step answering the request, when the walk is a forecast. A walk in which
     * a step answered records no end.
     *
     * @param ABJ404_Solution_FrontendPipelineTrace $trace The walk's trace; any trace but a forecast's ignores the note.
     * @param string $end One of the END_* constants.
     */
    public static function noteEnd(ABJ404_Solution_FrontendPipelineTrace $trace, string $end): void {
        if ($trace instanceof self) {
            $trace->end = $end;
        }
    }

    /** @return array{kind: string, id: int, pattern: string, status: int}|null The rule last applied, or null when none was. */
    public function appliedRule(): ?array {
        return $this->appliedRule;
    }

    /** @return string|null The END_* constant the walk ended with, null when a step answered the request. */
    public function end(): ?string {
        return $this->end;
    }

    public function reset(): void {
        parent::reset();
        $this->appliedRule = null;
        $this->end = null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ForecastTrace::class);
}
