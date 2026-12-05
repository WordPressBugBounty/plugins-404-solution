<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads frontend runtime options and normalizes malformed provider responses.
 */
class ABJ_404_Solution_FrontendRuntimeOptions {

    /**
     * @param bool $skipDbCheck
     * @return array<string, mixed>
     */
    function get(bool $skipDbCheck = false): array {
        $options = ABJ_404_Solution_ServiceLocator::get('options_repository')->getOptions($skipDbCheck);
        return is_array($options) ? $options : array();
    }

    /**
     * Whether the "redirect all requests" setting sends requests WordPress answers (not only 404s) through the
     * regex rules. This is the boot flag the front end's listener reads to decide that, so a caller that
     * decides the way the listener does reads the same answer, not the option again.
     *
     * @return bool
     */
    function redirectsEveryRequest(): bool {
        $flags = $GLOBALS['abj404_frontend_runtime_flags'] ?? null;
        return is_array($flags) && !empty($flags['redirect_all_requests']);
    }
}
