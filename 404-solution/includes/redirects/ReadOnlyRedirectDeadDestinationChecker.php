<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The dead-destination checker for a caller that asks what a visit would get without being one
 * ({@see ABJ_404_Solution_RedirectForecast}): it answers from the same rollup, and when the rollup is
 * missing it fails open as the real checker does but does not ask for it to be rebuilt.
 */
class ABJ_404_Solution_ReadOnlyRedirectDeadDestinationChecker extends ABJ_404_Solution_RedirectDeadDestinationChecker {

    /** @inheritDoc */
    protected function scheduleRollupRebuild(): void {
    }
}
