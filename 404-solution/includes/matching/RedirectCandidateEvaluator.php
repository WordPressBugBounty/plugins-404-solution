<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decides whether an already-fetched redirect row is actionable. Three checks:
 *   1. Row well-formed (id != 0, final_dest != 0 unless the type has no destination: HOME, or the
 *      admin's own "show the 404 page" rule).
 *   2. Destination not dead -- a bounded on-demand check asks the
 *      redirect_dead_destination_checker whether THIS redirect's destination
 *      shows recent failed hits in the logs_hits rollup.
 *   3. RedirectConditionEvaluator passes (any per-row conditions like
 *      time-of-day, country, user-agent, referrer rules).
 *
 * Records a trace step at each step so the debug interstitial can show why
 * an existing redirect was skipped.
 */
class ABJ404_Solution_RedirectCandidateEvaluator {

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_RedirectDeadDestinationChecker|null */
    private $deadDestinationChecker;

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_RedirectDeadDestinationChecker|null $deadDestinationChecker The checker to ask;
     *     null asks the site's own ('redirect_dead_destination_checker').
     */
    function __construct($redirectsRepository, $deadDestinationChecker = null) {
        $this->redirectsRepository = $redirectsRepository;
        $this->deadDestinationChecker = $deadDestinationChecker;
    }

    /**
     * @param array<string, mixed>|null $redirect
     * @param string $labelSuffix Appended to trace step labels (e.g. ' (without comments)').
     * @param array<string, mixed> $options
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return array<string, mixed>|null The redirect row if actionable, null otherwise.
     */
    function evaluate(?array $redirect, string $labelSuffix, array $options, ABJ404_Solution_FrontendPipelineTrace $trace): ?array {
        if ($redirect === null) {
            if ($labelSuffix === '') {
                $trace->add('Redirect lookup', 'No matching redirect');
            }
            return null;
        }

        $typeHomeInt = (int)ABJ404_TYPE_HOME;
        $typeShow404Int = (int)ABJ404_TYPE_404_DISPLAYED;
        $redirectType = isset($redirect['type']) && is_scalar($redirect['type']) ? (int)$redirect['type'] : 0;

        // A "show the 404 page" rule has no destination by design (final_dest is 0), and neither has a 410 or 451
        // rule made from the command line, which is stored the same way. Dropping them here would hand the visitor
        // to the automatic guesses the rule exists to stop.
        $hasNoDestinationByDesign = $redirectType === $typeHomeInt || $redirectType === $typeShow404Int;
        if ($redirect['id'] == '0' || ($redirect['final_dest'] == '0' && !$hasNoDestinationByDesign)) {
            if ($labelSuffix === '') {
                $trace->add('Redirect lookup', 'No matching redirect');
            }
            return null;
        }

        return $this->isActionable($redirect, $labelSuffix, $trace) ? $redirect : null;
    }

    /**
     * Whether a redirect row that already matched the request may be served: its destination is
     * not dead and its per-row conditions (time of day, country, user agent, referrer, IP range)
     * pass for THIS visitor. The one owner of both checks, for a row found by exact lookup and for a
     * regex rule whose pattern matched.
     *
     * @param array<string, mixed> $redirect A redirects table row.
     * @param string $labelSuffix Appended to trace step labels; only suffixes the trace-label translator knows may be used.
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return bool
     */
    function isActionable(array $redirect, string $labelSuffix, ABJ404_Solution_FrontendPipelineTrace $trace): bool {
        $trace->add('Redirect lookup' . $labelSuffix, 'Found existing redirect',
            'rule #' . (is_scalar($redirect['id'] ?? null) ? (string)$redirect['id'] : '?'));

        $redirectId = is_scalar($redirect['id'] ?? null) ? (int) $redirect['id'] : 0;
        $checker = $this->deadDestinationChecker ?? ABJ404_Solution_ServiceLocator::get('redirect_dead_destination_checker');
        $deadIds = $checker->findDeadDestinationIds(array($redirectId));
        if (!empty($deadIds)) {
            $trace->add('Health check' . $labelSuffix, 'Destination unreachable - skipped');
            return false;
        }

        $condEvaluator = new ABJ404_Solution_RedirectConditionEvaluator($this->redirectsRepository);
        if ($condEvaluator->shouldApplyRedirect($redirectId)) {
            $trace->add('Conditions' . $labelSuffix, 'All conditions met');
            return true;
        }

        $condTrace = $condEvaluator->getLastEvaluationTrace();
        $condDetail = implode(', ', array_map(function ($c) {
            $label = str_replace('_', ' ', $c['type']);
            return $label . ': ' . ($c['result'] ? 'passed' : 'failed');
        }, $condTrace));
        $trace->add('Conditions' . $labelSuffix, 'Blocked by conditions', $condDetail);
        return false;
    }

    /**
     * @param array<string, mixed> $redirect
     * @return bool
     */
    function isAutoRedirect(array $redirect): bool {
        return isset($redirect['status']) && is_scalar($redirect['status']) &&
            (int)$redirect['status'] === (int)ABJ404_STATUS_AUTO;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectCandidateEvaluator::class);
}
