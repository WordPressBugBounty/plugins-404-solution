<?php


if (!defined('ABSPATH')) {
    exit;
}

/** Redirect count for the deactivation preview. */
class ABJ_404_Solution_UninstallDiagnostics {

    /**
     * Get the count of redirects for display in the modal preview.
     *
     * @return int Number of active non-trashed redirects, or 0 if the table is missing.
     */
    public static function getRedirectCount(): int {
        return (new ABJ_404_Solution_UninstallStatisticsReader())->getRedirectCount();
    }
}
