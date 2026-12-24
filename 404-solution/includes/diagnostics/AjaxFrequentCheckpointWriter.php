<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Writes lightweight checkpoint records and caches their resolved request path.
 *
 * The cache lets callbacks executing inside wpdb reuse the path resolved by
 * the pre-query probe. Re-entering wp_upload_dir() or WordPress filters from a
 * query callback can issue nested SQL and recursively dispatch the callback
 * being measured.
 */
final class ABJ404_Solution_AjaxFrequentCheckpointWriter {

    /** @var string */
    private static $resolvedRequestId = '';

    /** @var string */
    private static $resolvedDirectory = '';

    /** @var int */
    private static $checkpointSequence = 0;

    public static function rememberResolvedDirectory(string $requestId, string $directory): void {
        if ($requestId === '') {
            return;
        }
        self::$resolvedRequestId = $requestId;
        self::$resolvedDirectory = $directory;
    }

    public static function resolvedDirectoryForRequest(string $requestId): string {
        return $requestId !== '' && $requestId === self::$resolvedRequestId
            ? self::$resolvedDirectory
            : '';
    }

    /**
     * Whether directory resolution already ran for this request.
     *
     * Kept separate from resolvedDirectoryForRequest() because an empty
     * directory is a valid cached failure. Re-running WordPress filters after
     * that failure can recurse into the same database boundary being traced.
     */
    public static function hasResolvedDirectoryForRequest(string $requestId): bool {
        return $requestId !== '' && $requestId === self::$resolvedRequestId;
    }

    public static function resetForTests(): void {
        self::$resolvedRequestId = '';
        self::$resolvedDirectory = '';
        self::$checkpointSequence = 0;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function append(
        string $requestId,
        string $event,
        array $fields,
        string $directory,
        bool $directoryWasResolved,
        string $checkpointId = ''
    ): void {
        if ($checkpointId === '') {
            $checkpointId = self::checkpointId();
            ABJ404_Solution_CheckpointIntentStore::append(
                ABJ404_Solution_CheckpointRecordFactory::intent(array(
                    'request_id' => $requestId,
                    'event' => $event,
                    'checkpoint_id' => $checkpointId,
                    'hrtime_ns' => function_exists('hrtime') ? (int)hrtime(true) : null,
                    'pid' => PhpRuntime::processId(),
                ))
            );
        }
        if ($directory === '') {
            return;
        }
        if (!$directoryWasResolved
                && (!class_exists('ABJ404_Solution_FileSystemService')
                    || !ABJ404_Solution_FileSystemService::createDirectoryWithErrorMessages($directory))) {
            return;
        }
        $intentSkipped = $GLOBALS['abj404_checkpoint_intent_skipped'] ?? 0;
        if (is_int($intentSkipped) && $intentSkipped > 0) {
            $fields['intent_skipped'] = $intentSkipped;
        }
        ABJ404_Solution_CheckpointJournalWriter::append($directory, array_merge(
            $fields,
            ABJ404_Solution_CheckpointRecordFactory::frequent(array(
                'ts' => self::nowFloat(),
                'hrtime_ns' => function_exists('hrtime') ? (int)hrtime(true) : null,
                'request_id' => $requestId,
                'event' => $event,
                'checkpoint_id' => $checkpointId,
                'pid' => PhpRuntime::processId(),
            ))
        ));
    }

    private static function checkpointId(): string {
        self::$checkpointSequence++;
        $startedNs = function_exists('hrtime') ? (int)hrtime(true) : 0;
        return self::alphabeticHex(
            ABJ404_Solution_ProcessIdentity::processNumericToken()
        ) . '-'
            . self::alphabeticHex($startedNs) . '-f'
            . self::alphabeticHex(self::$checkpointSequence);
    }

    private static function alphabeticHex(int $value): string {
        return strtr(dechex($value), '0123456789abcdef', 'ghijklmnopqrstuv');
    }

    private static function nowFloat(): ?float {
        if (class_exists('ABJ404_Solution_ServiceLocator', false)) {
            return ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        }
        if (class_exists('ABJ404_Solution_SystemClock')) {
            return (new ABJ404_Solution_SystemClock())->nowFloat();
        }
        return null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxFrequentCheckpointWriter::class);
}
