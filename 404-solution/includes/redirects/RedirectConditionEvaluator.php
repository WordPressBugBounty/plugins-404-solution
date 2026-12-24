<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Evaluates optional conditions attached to a manual redirect.
 *
 * Conditions are stored in abj404_redirect_conditions and evaluated at
 * request time, after URL matching. Each condition has a `logic` field
 * (AND or OR) that controls how it combines with the previous result.
 *
 * Evaluation proceeds left-to-right (ordered by sort_order):
 *   - The first condition initialises the running result.
 *   - Each subsequent condition's `logic` field determines whether its
 *     outcome is ANDed or ORed into the running result.
 *
 * If no conditions are stored the redirect always fires (return true).
 */
class ABJ404_Solution_RedirectConditionEvaluator {

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $dao;

    /** @var array<int, array{type: string, result: bool}> */
    private $lastTrace = [];

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface $dao
     */
    public function __construct($dao) {
        $this->dao = $dao;
    }

    /**
     * Return details of the most recent shouldApplyRedirect() call.
     *
     * @return array<int, array{type: string, result: bool}>
     */
    public function getLastEvaluationTrace(): array {
        return $this->lastTrace;
    }

    /**
     * Evaluate whether conditions allow this redirect to fire.
     *
     * @param int $redirectId
     * @return bool true if redirect should proceed, false if conditions block it
     */
    public function shouldApplyRedirect(int $redirectId): bool {
        $this->lastTrace = [];

        $read = $this->readConditionsForEvaluation($redirectId);
        if (!is_array($read)
                || ($read['query_succeeded'] ?? null) !== true
                || ($read['timed_out'] ?? null) !== false
                || ($read['table_available'] ?? null) !== true
                || !array_key_exists('last_error', $read)
                || !is_string($read['last_error']) || $read['last_error'] !== ''
                || !isset($read['rows']) || !is_array($read['rows'])) {
            return false;
        }
        $conditions = $this->validatedConditions($read['rows']);
        if ($conditions === null) {
            return false;
        }

        // No conditions = always redirect.
        if (empty($conditions)) {
            return true;
        }

        return $this->combineConditions($conditions);
    }

    /**
     * @param mixed $rows
     * @return array<int,array<string,mixed>>|null
     */
    private function validatedConditions($rows): ?array {
        if (!is_array($rows)) {
            return null;
        }
        $conditions = [];
        foreach ($rows as $condition) {
            if (!is_array($condition)) {
                return null;
            }
            // Project the fields evaluation reads instead of passing arbitrary
            // driver keys into the string-keyed condition contract.
            $conditions[] = [
                'condition_type' => $condition['condition_type'] ?? null,
                'operator' => $condition['operator'] ?? null,
                'value' => $condition['value'] ?? null,
                'logic' => $condition['logic'] ?? null,
            ];
        }
        return $conditions;
    }

    /** @param array<int,array<string,mixed>> $conditions */
    private function combineConditions(array $conditions): bool {
        $result = null;
        foreach ($conditions as $condition) {
            $outcome = $this->evaluateCondition($condition);
            $condType = isset($condition['condition_type']) && is_string($condition['condition_type'])
                ? $condition['condition_type'] : 'unknown';
            $this->lastTrace[] = ['type' => $condType, 'result' => $outcome];
            if ($result === null) {
                // First condition initialises the running result.
                $result = $outcome;
                continue;
            }
            $logic = isset($condition['logic']) && is_string($condition['logic'])
                ? strtoupper(trim($condition['logic'])) : 'AND';
            // Default to AND.
            $result = $logic === 'OR' ? ($result || $outcome) : ($result && $outcome);
        }
        return (bool)$result;
    }

    /**
     * Get conditions for a redirect from the database.
     *
     * @param int $redirectId
     * @return array<int, array<string, mixed>>
     */
    public function getConditionsForRedirect(int $redirectId): array {
        return $this->dao->getRedirectConditions($redirectId);
    }

    /**
     * Unsupported collaborators cannot prove that an empty condition set was
     * read successfully, so they fail closed instead of receiving a synthetic
     * success acknowledgement.
     *
     * @param int $redirectId
     * @return mixed
     */
    private function readConditionsForEvaluation(int $redirectId) {
        if (is_callable(array($this->dao, 'readRedirectConditions'))) {
            return $this->dao->readRedirectConditions($redirectId);
        }

        return array(
            'rows' => array(),
            'last_error' => 'The redirect conditions read capability is unavailable.',
            'query_succeeded' => false,
            'timed_out' => false,
            'table_available' => false,
        );
    }

    /**
     * Evaluate a single condition against the current request.
     *
     * @param array<string, mixed> $condition
     * @return bool
     */
    private function evaluateCondition(array $condition): bool {
        $type     = isset($condition['condition_type']) && is_string($condition['condition_type'])
            ? $condition['condition_type'] : '';
        $operator = isset($condition['operator']) && is_string($condition['operator'])
            ? $condition['operator'] : 'equals';
        $value    = isset($condition['value']) && is_string($condition['value'])
            ? $condition['value'] : '';

        switch ($type) {
            case 'login_status':
                return $this->evaluateLoginStatus($operator, $value);
            case 'user_role':
                return $this->evaluateUserRole($operator, $value);
            case 'referrer':
                return $this->evaluateReferrer($operator, $value);
            case 'user_agent':
                return $this->evaluateUserAgent($operator, $value);
            case 'ip_range':
                return $this->evaluateIpRange($value);
            case 'http_header':
                return $this->evaluateHttpHeader($operator, $value);
            default:
                // Unknown condition type — treat as blocking to be safe.
                return false;
        }
    }

    /**
     * Evaluate a login_status condition.
     *
     * Expected value: 'logged_in' or 'logged_out'.
     *
     * @param string $operator (unused — login status is a boolean)
     * @param string $value
     * @return bool
     */
    private function evaluateLoginStatus(string $operator, string $value): bool {
        $isLoggedIn = function_exists('is_user_logged_in') ? is_user_logged_in() : false;

        if ($value === 'logged_in') {
            return $isLoggedIn;
        }
        if ($value === 'logged_out') {
            return !$isLoggedIn;
        }

        // Unknown value — fail safe (block redirect).
        return false;
    }

    /**
     * Evaluate a user_role condition.
     *
     * Expected operator: 'equals' (user has this role) or 'not_equals'.
     * Expected value: a WordPress role slug, e.g. 'administrator', 'editor'.
     *
     * @param string $operator
     * @param string $value
     * @return bool
     */
    private function evaluateUserRole(string $operator, string $value): bool {
        if (!function_exists('wp_get_current_user')) {
            return false;
        }

        $currentUser = ABJ404_Solution_UserRef::fromWpUser(wp_get_current_user());
        if ($currentUser === null || !$currentUser->exists()) {
            $hasRole = false;
        } else {
            $hasRole = $currentUser->hasRole($value);
        }

        if ($operator === 'not_equals') {
            return !$hasRole;
        }

        // 'equals' (default)
        return $hasRole;
    }

    /**
     * Evaluate a referrer condition.
     *
     * @param string $operator  equals|contains|regex|not_equals|not_contains
     * @param string $value
     * @return bool
     */
    private function evaluateReferrer(string $operator, string $value): bool {
        $referrer = RequestInput::server()->literal('HTTP_REFERER') ?? '';

        return $this->matchStringValue($referrer, $operator, $value);
    }

    /**
     * Evaluate a user_agent condition.
     *
     * @param string $operator  equals|contains|regex|not_equals|not_contains
     * @param string $value
     * @return bool
     */
    private function evaluateUserAgent(string $operator, string $value): bool {
        $userAgent = RequestInput::server()->literal('HTTP_USER_AGENT') ?? '';

        return $this->matchStringValue($userAgent, $operator, $value);
    }

    /**
     * Evaluate an ip_range condition using CIDR notation.
     *
     * Falls back to exact-match when no prefix length is specified.
     * IPv6 addresses are not in CIDR scope; they use exact match.
     *
     * @param string $value  e.g. "192.168.1.0/24" or "10.0.0.1"
     * @return bool
     */
    private function evaluateIpRange(string $value): bool {
        $clientIp = RequestInput::server()->literal('REMOTE_ADDR') ?? '';

        if ($clientIp === '') {
            return false;
        }

        // No slash → exact IP match.
        if (strpos($value, '/') === false) {
            return $clientIp === $value;
        }

        $parts = explode('/', $value, 2);
        $subnet = $parts[0];
        $bits   = (int)$parts[1];

        $subnetLong = ip2long($subnet);
        $clientLong = ip2long($clientIp);

        // ip2long returns false for non-IPv4 addresses.
        if ($subnetLong === false || $clientLong === false) {
            return $clientIp === $subnet;
        }

        // Guard against invalid prefix lengths.
        if ($bits < 0 || $bits > 32) {
            return false;
        }

        if ($bits === 0) {
            // /0 matches everything.
            return true;
        }

        $mask = ~((1 << (32 - $bits)) - 1);
        return ($clientLong & $mask) === ($subnetLong & $mask);
    }

    /**
     * Evaluate an http_header condition.
     *
     * The value field must be formatted as "Header-Name: expected-value",
     * e.g. "X-Custom-Header: myvalue".
     *
     * @param string $operator  equals|contains|regex|not_equals|not_contains
     * @param string $value     "Header-Name: expected-value"
     * @return bool
     */
    private function evaluateHttpHeader(string $operator, string $value): bool {
        // Expect "Header-Name: expected-value"
        $colonPos = strpos($value, ':');
        if ($colonPos === false) {
            return false;
        }

        $headerName    = trim(substr($value, 0, $colonPos));
        $expectedValue = trim(substr($value, $colonPos + 1));

        // Convert header name to SERVER key format: e.g. "X-Custom" → "HTTP_X_CUSTOM"
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
        $actualValue = RequestInput::server()->literal($serverKey) ?? '';

        return $this->matchStringValue($actualValue, $operator, $expectedValue);
    }

    /**
     * Match a string value against an expected value using the given operator.
     *
     * @param string $actual
     * @param string $operator  equals|contains|regex|not_equals|not_contains
     * @param string $expected
     * @return bool
     */
    private function matchStringValue(string $actual, string $operator, string $expected): bool {
        switch ($operator) {
            case 'equals':
                return $actual === $expected;

            case 'not_equals':
                return $actual !== $expected;

            case 'contains':
                return $expected !== '' && strpos($actual, $expected) !== false;

            case 'not_contains':
                return $expected === '' || strpos($actual, $expected) === false;

            case 'regex':
                if ($expected === '') {
                    return false;
                }
                // Suppress errors for invalid patterns — treat as non-match.
                $matched = @preg_match($expected, $actual);
                return $matched === 1;

            default:
                // Unknown operator — fail safe.
                return false;
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectConditionEvaluator::class);
}
