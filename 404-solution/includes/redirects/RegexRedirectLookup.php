<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The one answer to "which regex rule serves this URL to this visitor, and where does it lead".
 *
 * The front end acts on the answer (RedirectDispatcher sends the redirect) and the tools that
 * predict it report it (the REST test route and `wp abj404 test`), so all three ask here and
 * cannot drift apart. The answer is the first stored rule that
 *
 *  - lies inside its Active From / Active Until window (decided where the rules are read),
 *  - matches one of the request strings its query mode defines (see RegexRuleSubjects::forRequest()),
 *  - is right for THIS visitor: its destination is healthy and its conditions pass
 *    (RedirectCandidateEvaluator::isActionable(), the same two checks an exact-lookup row gets), and
 *  - keeps its destination's origin intact once the captured groups are filled in.
 *
 * A rule that fails any of these is skipped, so a later rule can still answer. The visitor is the
 * live request ($_SERVER): a tool answers for the person who asked it.
 */
final class ABJ404_Solution_RegexRedirectLookup {

    /** @var ABJ404_Solution_SpellChecker */
    private $spellChecker;

    /** @var ABJ404_Solution_RedirectCandidateEvaluator */
    private $candidateEvaluator;

    /**
     * @param ABJ404_Solution_SpellChecker $spellChecker Owns the rule matching (getPermalinkUsingRegEx()).
     * @param ABJ404_Solution_RedirectCandidateEvaluator $candidateEvaluator Decides whether a matched rule may be served to this visitor.
     */
    public function __construct($spellChecker, ABJ404_Solution_RedirectCandidateEvaluator $candidateEvaluator) {
        $this->spellChecker = $spellChecker;
        $this->candidateEvaluator = $candidateEvaluator;
    }

    /**
     * @param string $requestedURL The request path with its query string, as the front end sees it.
     * @param array<string, mixed>|null $options The plugin's options; null reads the saved ones.
     * @param ABJ404_Solution_FrontendPipelineTrace|null $trace Receives the per-rule steps (destination health, conditions); null keeps none.
     * @return array<string, mixed>|null The matched rule's permalink: `link` (destination with its captures
     *     filled in), `type`, `code` (the status to send, the plugin's default when the rule has none),
     *     `rule_id`, `matching_regex` and `query_mode`. Null when no rule serves the URL, or the rules cannot be read.
     */
    public function find(string $requestedURL, ?array $options = null, ?ABJ404_Solution_FrontendPipelineTrace $trace = null): ?array {
        $trace = $trace ?? new ABJ404_Solution_FrontendPipelineTrace();
        if ($options === null) {
            $saved = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
            $options = is_array($saved) ? $saved : array();
        }

        $isServable = function (array $rule) use ($trace, $options): bool {
            // The evaluator a request that began on 4.4.2 holds has no isActionable(); its evaluate() makes the same
            // two checks for a rule that has a destination. Delete with 4.4.2 update support.
            if (!method_exists($this->candidateEvaluator, 'isActionable')) {
                return $this->candidateEvaluator->evaluate($rule, '', $options, $trace) !== null;
            }
            return $this->candidateEvaluator->isActionable($rule, '', $trace);
        };
        $permalink = $this->spellChecker->getPermalinkUsingRegEx($requestedURL, $options, $isServable);
        if (empty($permalink) || !empty($permalink['last_error'])) {
            return null;
        }

        $defaultCode = isset($options['default_redirect']) && is_scalar($options['default_redirect'])
            ? (int)$options['default_redirect'] : 0;
        $permalink['code'] = ABJ404_Solution_ExactInteger::readOr($permalink['code'] ?? null, 1, $defaultCode);
        return $permalink;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RegexRedirectLookup::class);
}
