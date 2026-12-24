<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** WordPress option persistence for the canonical-redirect hook census. */
final class ABJ404_Solution_CanonicalHookCensusStore {

    const OPTION_NAME = 'abj404_canonical_hook_census';

    /**
     * @return array<string, mixed>
     */
    public function read(): array {
        try {
            if (!function_exists('get_option')) {
                return array();
            }
            $raw = ABJ404_Solution_OptionShapeRead::scalar(self::OPTION_NAME, '');
            if ($raw === '') {
                return array();
            }
            if (!is_string($raw)) {
                abj404_logPhpFallback('canonical-hook-census',
                    'canonical hook census option has a malformed non-string value. Recovery: delete the '
                    . self::OPTION_NAME . ' option and retry from a front-end 404.');
                return array();
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                abj404_logPhpFallback('canonical-hook-census',
                    'canonical hook census option contains malformed JSON: ' . json_last_error_msg()
                    . '. Recovery: delete the ' . self::OPTION_NAME
                    . ' option and retry from a front-end 404.');
                return array();
            }
            $record = array();
            foreach ($decoded as $key => $value) {
                if (!is_string($key)) {
                    abj404_logPhpFallback('canonical-hook-census',
                        'canonical hook census option contains a non-string field name. Recovery: delete the '
                        . self::OPTION_NAME . ' option and retry from a front-end 404.');
                    return array();
                }
                $record[$key] = $value;
            }
            return $record;
        } catch (Throwable $e) {
            abj404_logPhpFallback('canonical-hook-census',
                'canonical hook census read failed (code ' . $e->getCode() . '): ' . $e->getMessage());
            return array();
        }
    }

    /** @param array<string, mixed> $record */
    public function write(array $record): void {
        if (!function_exists('update_option')) {
            return;
        }
        // encode() reports the JSON error on the durable WARN channel itself.
        $encoded = ABJ404_Solution_Utf8SafeRecord::encode($record, 'canonical hook census');
        if ($encoded === '') {
            return;
        }
        if (!update_option(self::OPTION_NAME, $encoded, false)) {
            abj404_logPhpFallback('canonical-hook-census',
                'canonical hook census option write was not persisted. Recovery: inspect the WordPress '
                . 'options table and object-cache error logs, then retry from a front-end 404.');
        }
    }

    /** Drop cached values that can hide a concurrent refresh. */
    public function refreshReads(): void {
        if (!function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete(self::OPTION_NAME, 'options');
        wp_cache_delete('notoptions', 'options');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CanonicalHookCensusStore::class);
}
