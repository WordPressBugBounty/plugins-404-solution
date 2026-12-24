<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Writes the native redirect CSV, the round-trip-able shape this plugin's own
 * importer reads, from a stream of getRedirectsExportPage.sql rows.
 *
 * The rows arrive one at a time (ViewReadService::redirectsExportRows()) and
 * are written as they come, so memory stays bounded on large redirect tables.
 * Each row's destination is decided by
 * ABJ404_Solution_RedirectExportDestination::csvColumns().
 *
 * Does NOT query the database. See ABJ404_Solution_ExportService, which
 * pairs this writer with the row source.
 */
class ABJ404_Solution_NativeRedirectCsvWriter {

    /** Header row of the native CSV; the importer matches columns by these names. */
    const HEADER = array('from_url', 'status', 'type', 'to_url', 'wp_type', 'engine', 'code', 'query_mode');

    /**
     * Write the native CSV to $tempFile, replacing any file already there.
     *
     * A WP_Error preserves a failed query for the caller: any old file is
     * removed and none is created. Legacy null sources also create no file. An
     * empty $rows (a query that ran and returned no redirects) still writes
     * the header-only file.
     *
     * @param string $tempFile Path of the CSV to create.
     * @param iterable<int, array<string, mixed>>|WP_Error|null $rows Raw export rows, or
     *        the database error when the query failed.
     * @return WP_Error|null The original failure, or a later page's read failure, or null on success.
     */
    public static function write(string $tempFile, $rows): ?WP_Error {
        if (file_exists($tempFile)) {
            ABJ404_Solution_FileSystemService::safeUnlink($tempFile);
        }
        if ($rows instanceof WP_Error) {
            return $rows;
        }
        if ($rows === null) {
            return null;
        }

        $opened = ABJ404_Solution_HostFilesystemCall::fopen($tempFile, 'w');
        $fh = $opened['result'];
        if ($fh === false || $opened['warning'] !== null) {
            if (is_resource($fh)) {
                ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($fh));
                ABJ404_Solution_FileSystemService::safeUnlink($tempFile);
            }
            return new WP_Error('export_write_failed', 'Could not open the native export file: ' .
                ($opened['warning'] ?? 'open failed'));
        }

        $readFailure = null;
        $writeFailure = null;
        try {
            $writeFailure = self::writeCsvRow($fh, self::HEADER);
            if ($writeFailure === null) {
                foreach ($rows as $row) {
                    $writeFailure = self::writeCsvRow($fh, ABJ404_Solution_RedirectExportDestination::csvColumns($row));
                    if ($writeFailure !== null) {
                        break;
                    }
                }
            }
        } catch (ABJ404_Solution_ViewQueryFailureException $failure) {
            $readFailure = $failure;
        } finally {
            $closed = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($fh));
        }
        if ($readFailure !== null) {
            ABJ404_Solution_FileSystemService::safeUnlink($tempFile);
            return new WP_Error(ABJ404_Solution_RedirectExportFailure::CODE,
                $readFailure->getMessage(), $readFailure->getDiagnostics());
        }
        if ($writeFailure === null && ($closed['result'] === false || $closed['warning'] !== null)) {
            $writeFailure = $closed['warning'] ?? 'close failed';
        }
        if ($writeFailure !== null) {
            ABJ404_Solution_FileSystemService::safeUnlink($tempFile);
            return new WP_Error('export_write_failed', 'Could not write the native export file: ' . $writeFailure);
        }
        return null;
    }

    /**
     * Write one CSV row, retaining warnings even when PHP reports a positive short write.
     * @param resource $handle
     * @param array<int, bool|float|int|string|null> $row
     * @return string|null Host failure, or null on success.
     */
    public static function writeCsvRow($handle, array $row): ?string {
        $written = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static fn() => fputcsv($handle, $row, ',', '"', '\\')
        );
        return $written['warning'] ?? ($written['result'] === false ? 'write failed' : null);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NativeRedirectCsvWriter::class);
}
