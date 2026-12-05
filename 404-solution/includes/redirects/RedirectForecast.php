<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Answers "what would a visit to this address get?" for the tools that report it (the REST test route and
 * `wp abj404 test`), by running the front end's own walk instead of copying it.
 *
 * The address is read as a visit to it would be (doubled slashes, the home directory, tracking-parameter
 * order, a comment page: {@see ABJ_404_Solution_UserRequest::whileAnswering()}), WordPress's main query is the
 * one for that address, with core's verdict on whether it is a 404
 * ({@see ABJ_404_Solution_WordPressMainQuery}), and the visit's own
 * {@see ABJ_404_Solution_FrontendRequestPipeline::answerRequest()} walks it. An address WordPress answers
 * with a page is served, whatever rule is stored for it: the front end's listener walks only a 404 (and, with
 * "redirect all requests" on, applies the regex rules to a request that is not). For a 404 the walk is
 * {@see ABJ_404_Solution_FrontendRequestPipeline::answer404()}: the ignore list, the admin's own rule for the
 * address, the regex rules, the canonical pagination redirect, the automatic row held back until after them,
 * an automatic redirect the visit would file, WordPress's own guess, the ?p=N step and the 404 page. The order
 * lives in those methods; nothing here repeats it.
 *
 * What a visit does besides deciding is left undone by what the walk is built over: a repository that stores
 * nothing, a log writer that drops every hit, a cookie tracker that sets nothing, a dead-destination checker
 * that asks for no rebuild, and a response service that records the answer where a visit sends it
 * ({@see ABJ_404_Solution_ForecastNotFoundResponse}). The debug log is silent for the length of the walk and
 * the request context is put back afterwards. A visit is a GET, whatever method the tool asking was called
 * with, so the canonical redirect is answered for one.
 */
class ABJ_404_Solution_RedirectForecast {

    /**
     * Whether forUrl() can answer in this request without sending what it is asked about. The forecast walks a visit over a
     * response subclass that overrides the response service's send methods to record the answer, and the release before this
     * one declared those methods private. A request or WP-CLI process that booted on that release holds its response service
     * (the released PluginLogic.php requires it by path), the subclass cannot intercept the sends, and the released base
     * would send the redirect it is asked about and end the process. The callers (the REST tester, "wp abj404 test") answer
     * that case with a retryable refusal instead. Delete with 4.4.2 update support.
     *
     * @return bool
     */
    public function canAnswerInThisRequest(): bool {
        return (new ReflectionMethod(ABJ_404_Solution_NotFoundResponseService::class, 'sendHeaderRedirect'))->isProtected();
    }

    /**
     * @param string $address A path with an optional query, or a full address on this site, as typed.
     * @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int}
     *     matched: a rule answered the visit. kind: what answered: 'stored' (a row found by address), 'regex'
     *     (a pattern rule), 'canonical' (the canonical pagination redirect), 'auto' (an automatic redirect
     *     the visit would file), 'wp_guess' (WordPress's own guess) or 'page_id' (a ?p=N address), '' when
     *     none. ruleId: that rule's row id, 0 for a kind with no row. pattern: the pattern that matched, for a
     *     regex rule. from: the address as the front end reads it. to: where the visitor is sent, '' when the
     *     answer has no destination (a 410 or 451 response, or the theme's 404 page). code: the status the
     *     visitor gets. reason: why no rule answered, '' when one did: 'ignored' (the address is on the ignore
     *     list; code is 404 when WordPress found nothing at the address, else 200), 'served' (WordPress
     *     answers the address with a page and no rule applies to such a visit; code is 200 and to is ''),
     *     'no_match' (nothing matched; to and code are the 404 page the visitor gets) or 'loop' (a rule
     *     matched, but its redirect was refused because it would loop; kind, ruleId and pattern name that
     *     rule, and to and code are what it would have sent). status: that rule row's own status (manual,
     *     automatic or regex), 0 when none answered.
     */
    function forUrl(string $address): array {
        if (trim($address) === '') {
            return self::noMatch('', '', 0);
        }
        return ABJ_404_Solution_UserRequest::whileAnswering($address, function () {
            return ABJ_404_Solution_WordPressMainQuery::whileBuiltForThisRequest(function () {
                return $this->walkLeavingNothingBehind();
            });
        });
    }

    /**
     * The walk with the diary silent, no suggestions published for the 404 page and the request context put
     * back afterwards: the three things a walk leaves behind that no collaborator it is built over can hold.
     *
     * @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int}
     */
    private function walkLeavingNothingBehind(): array {
        return ABJ_404_Solution_LoggingMessageWriter::whileMuted(function () {
            return ABJ_404_Solution_SuggestionPublisher::whileDiscarding(function () {
                return ABJ_404_Solution_ServiceLocator::get('request_context')->whileUnchanged(function () {
                    return $this->forThisRequest();
                });
            });
        });
    }

    /** @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int} */
    private function forThisRequest(): array {
        $userRequest = ABJ_404_Solution_UserRequest::getInstance();
        if ($userRequest === null) {
            return self::noMatch('', '', 0);
        }
        $from = $userRequest->getPathWithSortedQueryString();

        $core = ABJ_404_Solution_ServiceLocator::get('db_core');
        $logging = ABJ_404_Solution_ServiceLocator::get('logging');
        $redirectsRepository = new ABJ_404_Solution_ReadOnlyRedirectsRepository(
            new ABJ_404_Solution_RedirectsRepository($core, ABJ_404_Solution_ServiceLocator::get('functions'), $logging)
        );
        $logsWriter = new ABJ_404_Solution_DiscardingLogWriter();
        $tracker = new ABJ_404_Solution_InertPreviousRequestCookieTracker();
        $response = new ABJ_404_Solution_ForecastNotFoundResponse($tracker, $redirectsRepository, $logsWriter);
        $trace = new ABJ_404_Solution_ForecastTrace();
        $dependencies = new ABJ_404_Solution_FrontendPipelineDependencies(
            ABJ_404_Solution_ServiceLocator::get('plugin_logic'),
            $redirectsRepository,
            $logging,
            ABJ_404_Solution_ServiceLocator::get('functions'),
            ABJ_404_Solution_ServiceLocator::get('spell_checker'),
            self::matchingEngines(),
            $logsWriter,
            $response,
            null,
            $tracker,
            ABJ_404_Solution_FrontendPipelineOverrides::none()
                ->withDeadDestinationChecker(new ABJ_404_Solution_ReadOnlyRedirectDeadDestinationChecker($core, $logging))
                ->withCanonicalUrlResolver(new ABJ_404_Solution_CanonicalPaginationUrlResolver('GET'))
                ->withTrace($trace)
        );
        $pipeline = new ABJ_404_Solution_FrontendRequestPipeline($dependencies);

        // A leaf that would end the visit (a redirect sent, a 410, the 404 page) throws instead of exiting.
        try {
            $pipeline->answerRequest($userRequest, false);
        } catch (ABJ_404_Solution_ForecastRequestEnded $visitEnded) { // allow-silent-catch: stands in for the exit a real visit would take (see ForecastRequestEnded); it carries no failure and the trace records how the visit ended
            return self::reportOf($trace, $response, $from);
        }
        return self::reportOf($trace, $response, $from);
    }

    /** @return array<int, mixed> The engines a visit runs, as the front end gets them. */
    private static function matchingEngines(): array {
        $engines = ABJ_404_Solution_ServiceContainer::safeGet('matching_engines');
        return is_array($engines) ? $engines : array();
    }

    /**
     * Reads how the walk ended: no end recorded means a step answered (the rule it applied and what the
     * response service would have sent are the report), an end means no step did.
     *
     * @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int}
     */
    private static function reportOf(ABJ_404_Solution_ForecastTrace $trace, ABJ_404_Solution_ForecastNotFoundResponse $response, string $from): array {
        $outcome = $response->outcome();
        $rule = $trace->appliedRule();
        $end = $trace->end();
        if ($end === ABJ_404_Solution_ForecastTrace::END_IGNORED) {
            // The visitor gets what WordPress made of the address: the 404 page, or the page it found.
            $report = self::noMatch($from, '', is_404() ? 404 : 200);
            $report['reason'] = 'ignored';
            return $report;
        }
        if ($end === ABJ_404_Solution_ForecastTrace::END_SERVED) {
            $report = self::noMatch($from, '', 200);
            $report['reason'] = 'served';
            return $report;
        }
        if ($end === null) {
            if ($rule === null || $outcome === null) {
                return self::noMatch($from, '', 0);
            }
            $report = self::ruleReport($rule, $from);
            $report['matched'] = true;
            $report['to'] = $outcome['kind'] === ABJ_404_Solution_ForecastNotFoundResponse::REDIRECTED ? $outcome['location'] : '';
            $report['code'] = $outcome['status'];
            return $report;
        }
        $refusal = $response->refusal();
        if ($rule !== null && $refusal !== null) {
            $report = self::ruleReport($rule, $from);
            $report['to'] = $refusal['location'];
            $report['code'] = $refusal['status'];
            $report['reason'] = 'loop';
            return $report;
        }
        $to = ($outcome !== null && $outcome['kind'] === ABJ_404_Solution_ForecastNotFoundResponse::REDIRECTED) ? $outcome['location'] : '';
        return self::noMatch($from, $to, $outcome !== null ? $outcome['status'] : 0);
    }

    /**
     * @param array{kind: string, id: int, pattern: string, status: int} $rule
     * @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int}
     */
    private static function ruleReport(array $rule, string $from): array {
        return array(
            'matched' => false,
            'kind' => $rule['kind'],
            'ruleId' => $rule['id'],
            'pattern' => $rule['pattern'],
            'from' => $from,
            'to' => '',
            'code' => 0,
            'reason' => '',
            'status' => $rule['status'],
        );
    }

    /** @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int} */
    private static function noMatch(string $from, string $to, int $code): array {
        return array('matched' => false, 'kind' => '', 'ruleId' => 0, 'pattern' => '', 'from' => $from, 'to' => $to, 'code' => $code, 'reason' => 'no_match', 'status' => 0);
    }
}
