<?php
/** Detect another installed copy before loading a plugin's prefixed autoloader. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

// Several copies can be uninstalled in the same request and share a Strauss prefix.
if (!class_exists(OtherCopies::class, false)) {
    final class OtherCopies
    {
        private static ?array $checked = null;

        /** Check another folder for the configured combination of main filename and Text Domain. */
        public static function besides(string $pluginDir, array $mainFiles, array $textDomains, string $match = 'both'): bool
        {
            self::$checked = null;
            if ($match !== 'both' && $match !== 'either') {
                return true;
            }
            if (!\function_exists('get_plugins')) {
                if (!\defined('ABSPATH')) {
                    return true;
                }
                require_once \constant('ABSPATH') . 'wp-admin/includes/plugin.php';
            }
            \wp_clean_plugins_cache(false);
            // The folder name is the same on every host. plugin_basename() would map a symlinked plugins directory only
            // for a plugin WordPress loaded; an uninstall runs for an inactive or deleted one, whose __DIR__ PHP has resolved.
            $folder = basename(rtrim($pluginDir, '/\\'));
            foreach (\get_plugins() as $file => $headers) {
                if (dirname($file) === $folder) {
                    continue;
                }
                $fileMatches = in_array(basename($file), $mainFiles, true);
                $domainMatches = in_array($headers['TextDomain'] ?? '', $textDomains, true);
                if ($match === 'either' ? ($fileMatches || $domainMatches) : ($fileMatches && $domainMatches)) {
                    return true;
                }
            }
            self::$checked = self::identity($mainFiles, $textDomains, $match);
            return false;
        }

        /** Verify the uninstall inventory against the identities that passed the registry check. */
        public static function matches(array $identity): bool
        {
            return self::$checked === self::identity($identity['mainFiles'], $identity['textDomains'], $identity['match'] ?? 'both');
        }

        private static function identity(array $mainFiles, array $textDomains, string $match): array
        {
            $mainFiles = array_values(array_unique($mainFiles));
            $textDomains = array_values(array_unique($textDomains));
            sort($mainFiles, SORT_STRING);
            sort($textDomains, SORT_STRING);
            return ['mainFiles' => $mainFiles, 'textDomains' => $textDomains, 'match' => $match];
        }
    }
}
