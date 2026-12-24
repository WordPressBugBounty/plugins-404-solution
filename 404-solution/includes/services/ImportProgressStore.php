<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Stores resumable import checkpoints keyed by uploaded CSV content hash.
 */
class ABJ404_Solution_ImportProgressStore {

    private const PROGRESS_OPTION = 'abj404_import_progress';

    function __construct(string $optionKey) {
        if ($optionKey !== self::PROGRESS_OPTION) {
            throw new InvalidArgumentException('Unsupported import checkpoint option: ' . esc_html($optionKey));
        }
    }

    /**
     * @param string $contentHash
     * @return array<string, mixed>|null
     */
    function getResumeProgress($contentHash) {
        if ($contentHash === '' || !function_exists('get_option')) {
            return null;
        }
        $progress = ABJ404_Solution_OptionShapeRead::arrayValue(self::PROGRESS_OPTION, null);
        if (!is_array($progress) || !isset($progress['hash']) || !is_string($progress['hash'])) {
            return null;
        }
        if ($progress['hash'] !== $contentHash) {
            return null;
        }
        /** @var array<string, mixed> $progress */
        return $progress;
    }

    /**
     * @param string $contentHash
     * @param array<string, mixed> $state
     * @return void
     */
    function persistImportProgress($contentHash, $state) {
        if ($contentHash === '' || !function_exists('update_option')) {
            return;
        }
        $state['hash'] = $contentHash;
        update_option(self::PROGRESS_OPTION, $state);
    }

    /**
     * @return void
     */
    function clearImportProgress() {
        if (function_exists('delete_option')) {
            delete_option(self::PROGRESS_OPTION);
        }
    }

    /**
     * @param array<string, mixed> $progress
     * @param string $key
     * @param int $default
     * @return int
     */
    static function progressInt(array $progress, string $key, int $default): int {
        if (!isset($progress[$key])) {
            return $default;
        }
        return ABJ404_Solution_ExactInteger::readOr(
            $progress[$key],
            PHP_INT_MIN,
            $default
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ImportProgressStore::class);
}
