<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Validates and normalizes the counts and optional keyset cursor returned by
 * one n-gram rebuild batch.
 *
 * A rebuilder that does not report a processed count is a broken
 * collaborator. Substituting 0 is indistinguishable from "this batch found
 * no more rows", which is the runners' end-of-data signal. Both runners use
 * this policy so unreadable results cannot publish an unfinished cache.
 * Count-only legacy collaborators remain supported; when last_id is present,
 * it must describe progress from the requested cursor.
 */
final class ABJ404_Solution_NGramRebuildBatchResult {

    /**
     * Normalize one collaborator result using the requested batch bounds.
     *
     * @param mixed $stats
     * @param array{size:int, afterId:int} $batch
     * @return array{processed:int, success:int, failed:int, last_id?:int}
     * @throws RuntimeException When the result cannot describe the requested batch.
     */
    public static function normalize($stats, array $batch): array {
        $size = $batch['size'];
        $afterId = $batch['afterId'];

        if (!is_array($stats) || !isset($stats['processed']) || !is_numeric($stats['processed'])) {
            throw new RuntimeException(
                'N-gram rebuilder returned no readable processed count at offset ' . esc_html((string)$afterId) .
                ' (got ' . esc_html(gettype($stats)) . '); refusing to read that as end-of-data.'
            );
        }

        // Range-check, not just presence-check. A negative count would walk the
        // cursor BACKWARDS into an endless loop, and a count larger than the
        // batch we asked for means the collaborator did something other than
        // what was requested. Preserve integer casting for numeric values.
        $processed = (int)$stats['processed'];
        if ($processed < 0 || $processed > $size) {
            throw new RuntimeException(
                'N-gram rebuilder reported ' . esc_html((string)$processed) . ' rows processed for a batch of '
                . esc_html((string)$size) . ' at offset ' . esc_html((string)$afterId) . '; refusing to advance on a count '
                . 'that cannot describe this batch.'
            );
        }

        // The failed count is REQUIRED, not defaulted. Defaulting it to 0 makes
        // an unreadable result look like a clean batch, and a clean batch is
        // what lets the caller publish the cache as complete.
        if (!isset($stats['failed']) || !is_numeric($stats['failed'])) {
            throw new RuntimeException(
                'N-gram rebuilder returned no readable failed count at offset ' . esc_html((string)$afterId)
                . '; refusing to read an unreadable batch as a clean one.'
            );
        }
        $success = ABJ404_Solution_ExactInteger::readOr($stats['success'] ?? null, 0, 0);
        $failed = (int)$stats['failed'];
        if ($failed < 0 || $failed > $processed) {
            throw new RuntimeException('N-gram rebuilder returned an invalid failed count; refusing to advance.');
        }

        $result = [
            'processed' => $processed,
            // Clamped rather than trusted: these counts only drive reporting
            // and the completion guard, so cannot make a run look cleaner than it was.
            'success' => max(0, min($success, $processed)),
            'failed' => max(0, min($failed, $processed)),
        ];
        if (array_key_exists('last_id', $stats)) {
            $lastId = ABJ404_Solution_ExactInteger::read($stats['last_id'], 0);
            if ($lastId === null || ($processed > 0 && $lastId <= $afterId)
                || ($processed === 0 && $lastId !== $afterId)) {
                throw new RuntimeException('N-gram rebuilder returned an invalid last ID; refusing to advance.');
            }
            $result['last_id'] = $lastId;
        }
        return $result;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramRebuildBatchResult::class);
}
