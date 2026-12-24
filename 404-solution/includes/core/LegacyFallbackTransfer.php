<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Hands the lines of a legacy fallback file, already taken from the plugin folder, to the diagnostic log.
 *
 * The previous release appends to that file without a lock, so the migration never reads it where it lies (see
 * ABJ404_Solution_LegacyStorageLayout::takenName). This class works on the file after it was taken: it offers the lines
 * to the log one at a time, in order, and after each line the log accepted it records how far it got in the file's name.
 * A refusal, a deadline or a killed request therefore leaves the file naming the first line not yet handed on, and the
 * next pass starts there: no line is handed on twice and none is deleted unread. The one line in flight when a request
 * is killed between the log accepting it and the rename can be handed on again; the log has no way to ask it twice.
 */
final class ABJ404_Solution_LegacyFallbackTransfer {

    /**
     * @param string $directory The plugin folder, with its trailing separator.
     * @param string $name The fallback file's original name.
     * @param int $transferred The bytes of the taken file already handed on.
     * @return 'moved'|'pending' Moved means every line was handed on and the file was removed.
     */
    public static function drain(string $directory, string $name, int $transferred, float $deadline): string {
        $cursor = $transferred;
        $taken = $directory . ABJ404_Solution_LegacyStorageLayout::takenName($name, $cursor);
        while (true) {
            $size = ABJ404_Solution_LegacyFilesystem::size($taken);
            if ($size === null) {
                return 'pending';
            }
            if ($cursor >= $size) {
                // A writer that opened the file before it was taken may have added to it meanwhile; the size just read
                // is after that, so nothing it wrote is deleted unread.
                return ABJ404_Solution_LegacyFilesystem::unlink($taken) ? 'moved' : 'pending';
            }
            $lines = self::linesFrom($taken, $cursor, $size);
            if ($lines === null) {
                return 'pending';
            }
            $cursor = max($cursor, $lines[0][1]);
            foreach ($lines as list($line, , $end)) {
                if ($line !== '') {
                    if (!self::handOn($line, $deadline)) {
                        return 'pending';
                    }
                    $renamed = $directory . ABJ404_Solution_LegacyStorageLayout::takenName($name, $end);
                    if (!ABJ404_Solution_LegacyFilesystem::rename($taken, $renamed)) {
                        return 'pending';
                    }
                    $taken = $renamed;
                }
                $cursor = $end;
            }
        }
    }

    private static function handOn(string $line, float $deadline): bool {
        if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return false;
        }
        $logger = ABJ404_Solution_ServiceLocator::optional('logging');
        return is_object($logger) && is_callable(array($logger, 'importFallbackLines'))
            && $logger->importFallbackLines(array($line)) === true;
    }

    /**
     * The next lines of the taken file, with where each starts and ends. A file nobody has transferred from yet is read
     * from its newest bytes and gives at most the newest lines the database buffer holds, as the legacy fallback always
     * did, so a file of any size costs the same.
     *
     * @return non-empty-list<array{0: string, 1: int, 2: int}>|null Line text, its first byte, the byte after its end.
     */
    private static function linesFrom(string $taken, int $cursor, int $size): ?array {
        $window = ABJ404_Solution_LogFallbackStore::MAX_BYTES + ABJ404_Solution_LogFallbackStore::MAX_LINE_BYTES;
        $offset = $cursor === 0 ? max(0, $size - $window) : $cursor;
        $length = max(0, min($window, $size - $offset));
        $bytes = ABJ404_Solution_LegacyFilesystem::run(
            static fn() => file_get_contents($taken, false, null, $offset, $length), 'read legacy fallback lines', $taken);
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        $pieces = explode("\n", $bytes);
        $lines = array();
        $start = $offset;
        foreach ($pieces as $index => $piece) {
            $end = $start + strlen($piece) + ($index < count($pieces) - 1 ? 1 : 0);
            if ($piece !== '' || $index < count($pieces) - 1) {
                $lines[] = array(rtrim($piece, "\r"), $start, $end);
            }
            $start = $end;
        }
        if ($lines === array()) {
            return null;
        }
        if ($offset + $length < $size && end($pieces) !== '' && count($lines) > 1) {
            array_pop($lines); // cut by the window: read whole from the next one
        }
        if ($cursor === 0 && $offset > 0 && count($lines) > 1) {
            array_shift($lines); // starts inside a line
        }
        $kept = array_keys(array_filter($lines, static fn(array $line): bool => $line[0] !== ''));
        $newest = ABJ404_Solution_LogFallbackStore::MAX_LINES;
        $wanted = $cursor === 0 && count($kept) > $newest ? array_slice($lines, $kept[count($kept) - $newest]) : $lines;
        return $wanted === array() ? null : $wanted;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LegacyFallbackTransfer::class);
}
