<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * AJAX adapter for loading the deferred Google Search Console admin section.
 */
class ABJ404_Solution_Ajax_LoadGscSection {

    /** @return void */
    public static function loadGscSection() {
        ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce('abj404_gsc_deferred');

        if (ABJ404_Solution_Ajax_Php::consumeRateLimit('load_gsc_section', 30, 60)) {
            wp_send_json_error(array('message' => __('Rate limit exceeded. Please try again later.', '404-solution')), 429);
            return; // @phpstan-ignore deadCode.unreachable
        }

        try {
            $gscLogger = ABJ404_Solution_ServiceLocator::get('logging');
            $gsc = new ABJ404_Solution_GoogleSearchConsole($gscLogger);

            // One state read per load: each one may wait on a token renewal.
            $state = $gsc->oauthStore()->getState();
            $html = $gsc->renderer()->renderAdminSection($state);

            $refreshScheduled = false;
            if ($state === 'connected' && $gsc->searchAnalytics()->isRefreshNeeded()) {
                $gsc->searchAnalytics()->scheduleBackgroundRefresh();
                $refreshScheduled = true;
            }

            wp_send_json_success(array('html' => $html, 'refresh_scheduled' => $refreshScheduled), 200);
            return; // @phpstan-ignore deadCode.unreachable
        } catch (Throwable $e) {
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
            if (is_object($logger) && method_exists($logger, 'errorMessage')) {
                $logger->errorMessage('Error loading deferred GSC section: ' . $e->getMessage());
            }
            $detail = (string)$e->getMessage();
            $framing = __('Unable to load Google Search Console section.', '404-solution');
            $message = $detail !== '' ? $framing . ' (' . $detail . ')' : $framing;
            wp_send_json_error(array('message' => $message), 500);
            return; // @phpstan-ignore deadCode.unreachable
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_LoadGscSection::class);
}
