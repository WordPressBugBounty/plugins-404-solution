<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../services/OptionCacheInvalidator.php';

/**
 * Reads the stored settings together with the exact raw row they were read from.
 *
 * A guarded settings write (ABJ404_Solution_PluginLogicOptionsResolver::updateOptionsChecked()) only lands when the
 * row still holds the bytes its caller started from. This is how a caller gets a base that is paired with those
 * bytes: it drops the cached copies, reads the raw row, loads the options it will edit, and reads the raw row again.
 * The options read may repair or default-persist the row while the caller holds the settings lock, so when the
 * bytes moved it loads once more from the new row; if they move again there is no stable base to write against.
 *
 * Owns that pairing and nothing else. The caller acquires the lock, edits the options, and does the checked write;
 * the form save, the setup wizard and restore-defaults each did their own copy of this sequence before.
 */
final class ABJ404_Solution_BoundSettingsRead {

    /**
     * @param ABJ404_Solution_PluginLogicOptionsResolver $repository The settings repository (the `options_repository` service).
     * @param callable(): array<string, mixed> $load Loads the options the caller will edit, from the repository.
     * @return array{options: array<string, mixed>, expected: array{status:string,value:string}}|null
     *         The options with the raw row they came from, or null when the row changed during two reads in a row.
     */
    public static function read($repository, callable $load): ?array {
        self::discardCachedSettings($repository);
        $before = $repository->getRawSettingsSnapshot();
        $options = $load();
        $expected = $repository->getRawSettingsSnapshot();
        if (!self::sameRow($before, $expected)) {
            self::discardCachedSettings($repository);
            $before = $expected;
            $options = $load();
            $expected = $repository->getRawSettingsSnapshot();
            if (!self::sameRow($before, $expected)) {
                return null;
            }
        }
        return array('options' => $options, 'expected' => $expected);
    }

    /** @param ABJ404_Solution_PluginLogicOptionsResolver $repository */
    private static function discardCachedSettings($repository): void {
        ABJ404_Solution_OptionCacheInvalidator::site('abj404_settings');
        if (is_callable(array($repository, 'clearCache'))) {
            call_user_func(array($repository, 'clearCache'));
        }
    }

    /**
     * @param array{status:string,value:string} $left
     * @param array{status:string,value:string} $right
     */
    private static function sameRow(array $left, array $right): bool {
        return isset($left['status'], $left['value'], $right['status'], $right['value'])
            && $left['status'] === $right['status'] && $left['value'] === $right['value'];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_BoundSettingsRead::class);
}
