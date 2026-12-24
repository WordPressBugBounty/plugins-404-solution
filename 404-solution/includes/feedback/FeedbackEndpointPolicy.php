<?php
/** Resolve the configured feedback service endpoints. */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_FeedbackEndpointPolicy {

    /** Resolve the configured report URL at attempt time. */
    public static function reportUrl(): string {
        self::loadEndpointConfiguration();
        $default = ABJ404_REPORT_ENDPOINT;
        if (!self::isHttpUrl($default)) {
            throw new ABJ404_Solution_FeedbackReportError(
                'report_endpoint_invalid', 'The report endpoint constant is invalid.',
                'Set ABJ404_REPORT_ENDPOINT to an HTTP or HTTPS URL without credentials.'
            );
        }
        $filtered = apply_filters('abj404_report_endpoint', $default);
        if (self::isHttpUrl($filtered)) {
            return $filtered;
        }
        ABJ404_Solution_FeedbackTransportLog::log('warn',
            'abj404_transport: abj404_report_endpoint filter returned an invalid value; using default. got='
            . gettype($filtered));
        return $default;
    }

    /**
     * @param mixed $value A filter value or endpoint constant.
     * @phpstan-assert-if-true =string $value
     */
    public static function isHttpUrl($value): bool {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            return false;
        }
        $parts = wp_parse_url($value);
        return is_array($parts) && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** Resolve a sibling service path using the existing report URL suffix rule. */
    public static function relatedUrl(string $reportEndpoint, string $path): string {
        self::loadEndpointConfiguration();
        $suffix = ABJ404_REPORT_ENDPOINT_DEFAULTS['path'];
        $origin = substr($reportEndpoint, -strlen($suffix)) === $suffix
            ? substr($reportEndpoint, 0, -strlen($suffix)) : ABJ404_REPORT_ENDPOINT_DEFAULTS['origin'];
        return $origin . $path;
    }

    private static function loadEndpointConfiguration(): void {
        // DSR can resolve an endpoint even when the sending bundle is unavailable.
        if (!defined('ABJ404_REPORT_ENDPOINT_DEFAULTS')) {
            if (ABJ404_Solution_ReleaseBoundary::replaced()) {
                throw new RuntimeException('Plugin files were replaced before loading the feedback endpoint configuration');
            }
            require_once dirname(__DIR__) . '/runtime-config.php';
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackEndpointPolicy::class);
}
