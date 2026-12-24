<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * KD-565: how the current rollup and rebuild code asks a rebuild budget for a statement timeout, for the length of a plugin
 * update.
 *
 * WordPress replaces the plugin directory underneath a request that is already running, and WP-Cron can run several events
 * in one process. A request that booted on 4.4.2 builds its logs hits rebuild budget from whichever file is on disk when the
 * budget is first needed. The 4.4.2 budget has timeoutSeconds(), an int that was always a fixed 4 second kill, and no
 * statementTimeout(); the current budget has statementTimeout(), which ends at the request's own deadline (the 20 second
 * safety net, never a short kill). When a released pass declared the budget class earlier in the process, the current
 * statistics rollup repository, rollup service, read repository, rebuild query runner and table rebuilder (each autoloaded
 * after the swap) meet that released budget and used to end on "Call to undefined method
 * ABJ404_Solution_LogsHitsRebuildBudget::statementTimeout()". The budget class cannot hold this code: it is a class
 * 4.4.2 also shipped, so it can be 4.4.2's in memory. This class is new in the current release, so it always loads from
 * the current files.
 *
 * A budget that has statementTimeout() answers it. A released budget answers through the one question it has, which is also
 * its admission gate: timeoutSeconds() yields (ABJ404_Solution_LogsHitsRebuildYield, code 408) when the slice has no
 * headroom left, and otherwise returns the constant 4. The gate is honored and the constant is dropped: the statement gets
 * the 20 second safety net, as every current statement without a deadline does. A released budget exposes no request
 * deadline, so the statement is not clamped to one (the released gate already required a margin of its own).
 *
 * Delete with 4.4.2 update support: delete this file and its classmap and deptrac entries, and have each caller call
 * $budget->statementTimeout() directly again.
 */
// allow-no-test-found: update-window shim, covered by tests/PluginUpdateReleasedRebuildBudgetTest.php through a child process whose budget class in memory is the frozen 4.4.2 file.
final class ABJ404_Solution_RebuildBudgetStatementTimeout {

    /**
     * The statement timeout the next statement of a rebuild unit may use.
     *
     * @param ABJ404_Solution_LogsHitsRebuildBudget $budget The budget in memory, current or released.
     * @return ABJ404_Solution_StatementTimeout
     * @throws ABJ404_Solution_LogsHitsRebuildYield When the budget has no headroom left for another statement.
     */
    public static function of(ABJ404_Solution_LogsHitsRebuildBudget $budget): ABJ404_Solution_StatementTimeout {
        if (is_callable(array($budget, 'statementTimeout'))) {
            return $budget->statementTimeout();
        }
        // A budget built from the 4.4.2 file: its only question is the gate, and its answer (4 seconds) is not used.
        $budget->timeoutSeconds();
        return ABJ404_Solution_StatementTimeout::safetyNet();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RebuildBudgetStatementTimeout::class);
}
