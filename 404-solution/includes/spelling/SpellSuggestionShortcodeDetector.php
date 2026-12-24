<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Compatibility policy for spell checkers already linked before a self-update.
 * Retain this class AND path: a preceding release's retained classmap requires
 * it while constructing SpellChecker (production reports 615 and 616).
 * Suggestion work now belongs to shortcode rendering and its reader's poll.
 */
// allow-no-test-found: real released-caller boot is covered by PluginUpdateClassmapCompatibilityTest.
class ABJ404_Solution_SpellSuggestionShortcodeDetector {

    // No constructor is needed. PHP userland classes accept the preceding
    // caller's constructor arguments without retaining a retired dependency.

    /** @return bool False declines the preceding release's per-404 precompute. */
    public function does404PageHaveSuggestionsShortcode(): bool {
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellSuggestionShortcodeDetector::class);
}
