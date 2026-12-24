<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the redactor of 4.4.2 and 4.4.3, whose callers can
 * still construct it after an update replaced their files. Nothing in the
 * current release uses it.
 * Delete with 4.4.3 update support: delete this file and its classmap entry.
 */
final class ABJ404_Solution_PiiRedactor {

    /**
     * @param string $text
     * @param array<string, mixed> $options 'redact_ips' => false keeps IP addresses.
     * @return string The masked text, or a notice. Never the unmasked text.
     */
    public function redact($text, $options = array()) {
        try {
            // An autoloader older than the bundled shared package cannot resolve its classes.
            $bundle = dirname(__DIR__) . '/vendor-prefixed/autoload.php';
            if (!class_exists('ABJ404_Solution_Vendor\\Forethought\\WpPluginShared\\Log\\Redactor') && is_file($bundle)) {
                require_once $bundle;
            }
            $redactIps = !isset($options['redact_ips']) || (bool)$options['redact_ips'];
            return (new \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor($redactIps))
                ->redact((string)$text);
        } catch (Throwable $error) {
            $code = $error instanceof \ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError
                ? $error->getCode() : get_class($error);
            return 'Details omitted because PII redaction failed (' . $code . ').';
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PiiRedactor::class);
}
