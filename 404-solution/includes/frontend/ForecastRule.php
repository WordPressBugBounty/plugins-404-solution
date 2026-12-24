<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Records an applied rule using named fields that keep the row ID and status distinct at call sites. */
final class ABJ404_Solution_ForecastRule {

    /**
     * Record the rule through the trace method available in both 4.4.3 and current requests.
     *
     * @param ABJ404_Solution_FrontendPipelineTrace $trace The trace held by the current walk.
     * @param array{kind: string, id: int, pattern: string, status: int} $rule The step that answered,
     *     its rule row ID, matching regex pattern and rule row status. Use 0 and '' for absent values.
     */
    public static function record(ABJ404_Solution_FrontendPipelineTrace $trace, array $rule): void {
        ABJ404_Solution_ForecastTrace::noteAppliedRule($trace, $rule['kind'], $rule['id'], $rule['pattern'], $rule['status']);
    }
}
