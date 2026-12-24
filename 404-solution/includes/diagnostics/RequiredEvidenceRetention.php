<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the latest record of each required evidence identity past the
 * checkpoint journal's rotation.
 *
 * The journal is a volume-bounded window: one debug-mode Redirects load
 * writes about 2 MB of write-ahead brackets, so a few ordinary page loads
 * rotate the oldest generation away. Required identities (row-loop activity,
 * the same-site census, browser receipts, ...) are single records that are
 * read back by identity, never by volume, so their retention must not depend
 * on how much unrelated traffic follows them. The invariant kept here is:
 * rotation never discards the latest complete record of any required
 * identity.
 *
 * The journal writer seals each generation as it moves it out of the active
 * path, then hands over the immutable generation it is about to delete.
 * Which records count is
 * ABJ404_Solution_RequiredCheckpointIdentityEvidence's decision; this class
 * folds the doomed generation into one small file of at most one line per
 * identity. Readers treat that file as the oldest part of the journal, so a
 * newer record of the same identity still wins.
 */
final class ABJ404_Solution_RequiredEvidenceRetention {

    /** The retained journal read by support collection. */
    public const REQUIRED_EVIDENCE_FILE = 'abj404_ajax_required_evidence.jsonl';
    private const REQUIRED_EVIDENCE_LOCK_FILE = 'abj404_ajax_required_evidence.lock';

    /** One line per identity; the largest identity record is a few KB. */
    const MAX_FILE_BYTES = 262144;
    /** Lines folded per step, so memory does not scale with the generation size. */
    const FOLD_CHUNK_LINES = 500;

    /**
     * Fold the latest record of each required identity in a doomed journal
     * generation into the retained file, then delete the generation.
     *
     * The writer leaves an occupied slot alone. A later rotation can retry
     * an interrupted fold or publication using the same pending generation.
     *
     * @param string $directory With a trailing separator.
     * @param string $doomedPath The generation the journal has already renamed away.
     */
    public static function retain(string $directory, string $doomedPath): void {
        try {
            $lockPath = $directory . self::REQUIRED_EVIDENCE_LOCK_FILE;
            $acquired = ABJ404_Solution_DiagnosticAppendStream::acquireExclusive(
                $lockPath,
                0
            );
            if ($acquired['status'] === 'lock_timeout') {
                // The lock holder can finish the fold while appends continue.
                return;
            }
            if ($acquired['status'] === 'failed') {
                self::reportFailure('required-evidence lock could not be opened: ' . $lockPath
                    . ($acquired['warning'] !== '' ? ' (' . $acquired['warning'] . ')' : ''));
                return;
            }
            try {
                clearstatcache(true, $doomedPath);
                if (!ABJ404_Solution_HostFilesystemCall::fileExists($doomedPath)['result']) {
                    return;
                }
                $retainedPath = $directory . self::REQUIRED_EVIDENCE_FILE;
                clearstatcache(true, $retainedPath);
                $latest = ABJ404_Solution_HostFilesystemCall::fileExists($retainedPath)['result']
                    ? self::foldFile($retainedPath, array()) : array();
                if ($latest === null) {
                    return;
                }
                $latest = self::foldFile($doomedPath, $latest);
                if ($latest === null || !self::replaceFile($retainedPath, $latest)) {
                    return;
                }
                // Keep cleanup under the same lock as publication. Once the
                // name is free, the writer can park the next generation here.
                $removed = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                    static function () use ($doomedPath) { return unlink($doomedPath); }
                );
                if (!$removed['result']) {
                    self::reportFailure('rotated checkpoint generation could not be deleted: ' . $doomedPath
                        . ($removed['warning'] !== null ? ' (' . $removed['warning'] . ')' : ''));
                }
            } finally {
                if (ABJ404_Solution_DiagnosticAppendStream::release($lockPath)['status'] === 'failed') {
                    self::reportFailure('required-evidence lock could not be released: ' . $lockPath);
                }
            }
        } catch (Throwable $e) {
            self::reportFailure('required-evidence retention failed: ' . $e->getMessage());
        }
    }

    /**
     * Latest line per required identity across the carried lines and a file,
     * reading the file in bounded chunks. Later lines win.
     *
     * @param array<int, string> $carried Lines already folded, oldest first.
     * @return array<int, string>|null Null if the source cannot be read.
     */
    private static function foldFile(string $path, array $carried): ?array {
        $opened = ABJ404_Solution_HostFilesystemCall::fopen($path, 'rb');
        $handle = $opened['result'];
        if ($handle === false) {
            self::reportFailure('required-evidence source could not be opened: ' . $path
                . ($opened['warning'] !== null ? ' (' . $opened['warning'] . ')' : ''));
            return null;
        }
        try {
            $chunk = $carried;
            while (true) {
                $read = ABJ404_Solution_HostFilesystemCall::fgets($handle);
                $line = $read['result'];
                if ($read['warning'] !== null || ($line === false && !feof($handle))) {
                    self::reportFailure('required-evidence source could not be read: ' . $path
                        . ($read['warning'] !== null ? ' (' . $read['warning'] . ')' : ''));
                    return null;
                }
                if ($line !== false) {
                    $line = rtrim($line, "\r\n");
                    if ($line !== '') {
                        $chunk[] = $line;
                    }
                }
                if ($line === false || count($chunk) >= count($carried) + self::FOLD_CHUNK_LINES) {
                    // One record can prove two identities; it is kept once.
                    $carried = array_values(array_unique(
                        ABJ404_Solution_RequiredCheckpointIdentityEvidence::select($chunk)
                    ));
                    $chunk = $carried;
                }
                if ($line === false) {
                    return $carried;
                }
            }
        } finally {
            ABJ404_Solution_HostFilesystemCall::fclose($handle);
        }
    }

    /**
     * Atomically replace the retained file with the given lines, keeping the
     * file under its byte bound.
     *
     * @param array<int, string> $lines
     */
    private static function replaceFile(string $path, array $lines): bool {
        $kept = array();
        $bytes = 0;
        foreach ($lines as $line) {
            if ($bytes + strlen($line) + 1 > self::MAX_FILE_BYTES) {
                self::reportFailure('required-evidence record dropped to stay within '
                    . self::MAX_FILE_BYTES . ' bytes (' . strlen($line) . ' bytes)');
                continue;
            }
            $kept[] = $line;
            $bytes += strlen($line) + 1;
        }
        $payload = $kept === array() ? '' : implode("\n", $kept) . "\n";
        $temporary = $path . '.' . (PhpRuntime::processId() ?? bin2hex(random_bytes(4))) . '.tmp';
        $written = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($temporary, $payload) { return file_put_contents($temporary, $payload); }
        );
        if ($written['result'] !== strlen($payload)) {
            self::reportFailure('required-evidence file could not be written: ' . $temporary
                . ($written['warning'] !== null ? ' (' . $written['warning'] . ')' : ''));
            ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static function () use ($temporary) { return unlink($temporary); }
            );
            return false;
        }
        $renamed = ABJ404_Solution_HostFilesystemCall::rename($temporary, $path);
        if (!$renamed['result']) {
            self::reportFailure('required-evidence file could not be replaced: ' . $path
                . ($renamed['warning'] !== null ? ' (' . $renamed['warning'] . ')' : ''));
            ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static function () use ($temporary) { return unlink($temporary); }
            );
        }
        return $renamed['result'];
    }

    private static function reportFailure(string $message): void {
        abj404_logPhpFallback('ajax-checkpoint', $message);
    }
}
