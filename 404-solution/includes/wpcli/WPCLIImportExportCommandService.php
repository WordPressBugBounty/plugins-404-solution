<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered through public WP-CLI command entry points in tests/WPCLICommandsTest.php

/**
 * Application service for WP-CLI import and export file workflows.
 */
class ABJ404_Solution_WPCLIImportExportCommandService {

    /** @var ABJ404_Solution_DataAccess|null Injected aggregate root; null => resolve via the service locator. */
    private $dataAccess;

    /** @var ABJ404_Solution_Logging|null Injected logger; null => resolve via the service locator. */
    private $logging;

    /**
     * @param ABJ404_Solution_DataAccess|null $dataAccess Data-access aggregate root. When provided, the
     *     import/export collaborators (redirects + content repositories, view read service) are taken
     *     from it instead of the global service locator. Defaults to
     *     ABJ404_Solution_ServiceLocator::get('data_access') so production wiring is unchanged. This injection seam exists so
     *     callers (WP-CLI, tests) can run the import/export workflow against an explicit DataAccess
     *     without mutating global container state.
     * @param ABJ404_Solution_Logging|null $logging Logger. Defaults to ABJ404_Solution_ServiceLocator::get('logging').
     */
    public function __construct($dataAccess = null, $logging = null) {
        $this->dataAccess = $dataAccess instanceof ABJ404_Solution_DataAccess ? $dataAccess : null;
        $this->logging = $logging instanceof ABJ404_Solution_Logging ? $logging : null;
    }

    /**
     * Resolve the redirects repository: from the injected DataAccess when present, else the
     * service-locator singleton (the exact resolution the original code used). Resolving the
     * individual collaborator rather than the whole DataAccess aggregate is deliberate: building
     * the full aggregate would also construct unrelated sub-services (retention/cleanup) that this
     * workflow never uses, changing construction-time behavior.
     * @return ABJ404_Solution_RedirectsRepository
     */
    private function redirectsRepository() {
        if ($this->dataAccess instanceof ABJ404_Solution_DataAccess) {
            return $this->dataAccess->getRedirectsRepo();
        }
        /** @var ABJ404_Solution_RedirectsRepository $repo */
        $repo = ABJ404_Solution_ServiceLocator::get('redirects_repository');
        return $repo;
    }

    /**
     * Resolve the content repository: from the injected DataAccess when present, else the
     * service-locator singleton.
     * @return ABJ404_Solution_ContentRepository
     */
    private function contentRepository() {
        if ($this->dataAccess instanceof ABJ404_Solution_DataAccess) {
            return $this->dataAccess->getContentRepo();
        }
        /** @var ABJ404_Solution_ContentRepository $repo */
        $repo = ABJ404_Solution_ServiceLocator::get('content_repository');
        return $repo;
    }

    /**
     * Resolve the view read service: from the injected DataAccess when present, else the
     * service-locator singleton.
     * @return ABJ404_Solution_ViewReadService
     */
    private function viewReadService() {
        if ($this->dataAccess instanceof ABJ404_Solution_DataAccess) {
            return $this->dataAccess->getViewReadService();
        }
        /** @var ABJ404_Solution_ViewReadService $svc */
        $svc = ABJ404_Solution_ServiceLocator::get('view_read_service');
        return $svc;
    }

    /**
     * Resolve the logger: the injected instance when present, else the service-locator singleton.
     * @return ABJ404_Solution_Logging
     */
    private function loggingService() {
        if ($this->logging instanceof ABJ404_Solution_Logging) {
            return $this->logging;
        }
        /** @var ABJ404_Solution_Logging $logging */
        $logging = ABJ404_Solution_ServiceLocator::get('logging');
        return $logging;
    }

    /**
     * @param string $filePath
     * @param bool $dryRun
     * @return array<string, mixed>
     */
    public function importRedirects(string $filePath, bool $dryRun): array {
        if ($filePath === '') {
            return $this->error('Please provide a path to the CSV file. Usage: wp abj404 import <file>');
        }
        if (!file_exists($filePath)) {
            return $this->error("File not found: {$filePath}");
        }

        $opened = ABJ404_Solution_HostFilesystemCall::fopen($filePath, 'r');
        $fileHandle = $opened['result'];
        if ($fileHandle === false) {
            return $this->error("Could not open file: {$filePath}" .
                ($opened['warning'] !== null ? ' ' . $opened['warning'] : ''));
        }

        $svc = new ABJ404_Solution_ImportService(
            $this->redirectsRepository(),
            $this->contentRepository(),
            $this->loggingService()
        );
        // The file handle must close even if detectCsvDelimiterFromFile(),
        // the deferred-invalidation callback, or loadDataArrayFromFile()
        // (called per-row below with no per-row exception guard, unlike the
        // browser-upload path in ImportService::processDataArray()) throws.
        // See includes/import/ImportService.php::doImportFile() for the
        // reference fix of this same resource-lifecycle shape.
        try {
            $parser = new ABJ404_Solution_ImportCsvParser();
            $delimiter = $parser->detectCsvDelimiterFromFile($fileHandle);
            rewind($fileHandle);

            $rowResult = $this->viewReadService()->runWithDeferredInvalidation(function () use (
                    $svc, $parser, $fileHandle, $delimiter, $dryRun) {
                $local = array(
                    'processedRows' => 0,
                    'validRows' => 0,
                    'invalidRows' => 0,
                    'issueSummary' => new ABJ404_Solution_ImportIssueSummary(),
                    'error' => null,
                );

                $rows = $parser->readRows($fileHandle, $delimiter);
                $options = array('dryRun' => $dryRun, 'overwriteExisting' => false);
                $batchError = $svc->runImportBatches($rows, function (array $batch) use ($svc, $options, &$local): bool {
                    foreach ($batch as $entry) {
                        $dataArray = $entry['data'];
                        if (isset($dataArray['error'])) { $local['error'] = $dataArray['error']; return false; }
                        if (isset($dataArray['from_url']) &&
                                ($dataArray['from_url'] === 'from_url' || $dataArray['from_url'] === 'request')) {
                            continue;
                        }
                        $local['processedRows']++;
                        $issues = $svc->loadDataArrayFromFile($dataArray, $options);
                        if (count($issues) > 0) { $local['invalidRows']++; }
                        else { $local['validRows']++; }
                        foreach ($issues as $issue) {
                            if (is_scalar($issue)) {
                                $local['issueSummary']->add((string)$issue);
                            }
                        }
                    }
                    return true;
                }, $dryRun);
                if ($batchError !== '') { $local['error'] = $batchError; }
                return $local;
            });
        } finally {
            fclose($fileHandle);
        }

        if (!empty($rowResult['error'])) {
            return $this->error((string)$rowResult['error']);
        }

        $validRows = (int)$rowResult['validRows'];
        $invalidRows = (int)$rowResult['invalidRows'];
        $processedRows = (int)$rowResult['processedRows'];
        $warnings = $rowResult['issueSummary']->messages(20);

        if ($dryRun) {
            return $this->line(
                "Dry run: valid={$validRows}, invalid={$invalidRows}, total={$processedRows}",
                $warnings
            );
        }

        return $this->success(
            "Import complete. Valid={$validRows}, invalid={$invalidRows}, total={$processedRows}",
            $warnings
        );
    }

    /**
     * @param string $format
     * @param string $output
     * @return array<string, mixed>
     */
    public function exportRedirects(string $format, string $output): array {
        $svc = new ABJ404_Solution_ExportService(
            $this->viewReadService(),
            $this->loggingService(),
            $this->redirectsRepository()
        );

        // abj404-update-window-unreachable: a WP-CLI process runs one command on the files present at its boot and never swaps the plugin directory under it
        $rules = $svc->serverFormatContent($format);
        if ($rules instanceof WP_Error) {
            $message = 'Export failed (' . $rules->get_error_code() . '): ' . $rules->get_error_message();
            $this->loggingService()->warn($message);
            return $this->error($message);
        }
        if ($rules !== null) {
            // A redirect the format cannot write is not in the file; the export still succeeds, with a warning.
            $warnings = $this->leftOutWarnings($format, $rules['left_out']);
            if ($output !== '') {
                if (file_put_contents($output, $rules['body']) === false) {
                    return $this->error("Could not write to file: {$output}");
                }
                return $this->success("Exported {$format} rules to: {$output}", $warnings);
            }
            return $this->exportContent($rules['body'], $warnings);
        }

        $workspace = ABJ404_Solution_RedirectExportWorkspace::create();
        if ($workspace instanceof WP_Error) {
            $message = 'Export failed (' . $workspace->get_error_code() . '): ' . $workspace->get_error_message();
            $this->loggingService()->warn($message);
            return $this->error($message);
        }
        $warnings = array();
        try {
            $tempFile = $workspace->csvPath($format);
            if ($format === 'redirection') {
                $nativeTemp = $workspace->csvPath();
                $failure = $svc->writeNativeCsv($nativeTemp);
                if ($failure instanceof WP_Error) {
                    return $this->error('Export failed (' . $failure->get_error_code() . '): ' . $failure->get_error_message());
                }
                $converted = $svc->convertExportCsvToRedirectionFormat($nativeTemp, $tempFile);
                if ($converted['error'] !== '') {
                    return $this->error("Export conversion failed: {$converted['error']}");
                }
                $warnings = $this->leftOutWarnings($format, $converted['left_out']);
            } else {
                $failure = $svc->writeNativeCsv($tempFile);
                if ($failure instanceof WP_Error) {
                    return $this->error('Export failed (' . $failure->get_error_code() . '): ' . $failure->get_error_message());
                }
            }

            if (!file_exists($tempFile)) {
                return $this->line('No redirects to export.');
            }

            if ($output !== '') {
                if (!rename($tempFile, $output) && !copy($tempFile, $output)) {
                    return $this->error("Could not write to file: {$output}");
                }
                return $this->success("Exported {$format} redirects to: {$output}", $warnings);
            }

            $csv = file_get_contents($tempFile);
            if ($csv === false) {
                return $this->error('Could not read export temp file.');
            }
            return $this->exportContent($csv, $warnings);
        } finally {
            $workspace->close();
        }
    }

    /**
     * The warning for an export that is shorter than the redirect list, worded like the plugin-screen notice.
     *
     * @param string $format The requested export format key.
     * @param int $leftOut How many redirects the export left out.
     * @return array<int, string> One warning, or none when nothing was left out.
     */
    private function leftOutWarnings(string $format, int $leftOut): array {
        return $leftOut > 0
            ? array(ABJ404_Solution_ServerRedirectRuleFormats::leftOutMessage($format, $leftOut))
            : array();
    }

    /**
     * An export printed to standard output, with its warnings only when there are any.
     *
     * @param string $content The export body.
     * @param array<int, string> $warnings
     * @return array<string, mixed>
     */
    private function exportContent(string $content, array $warnings): array {
        return $warnings === array()
            ? array('type' => 'content', 'content' => $content)
            : array('type' => 'content', 'content' => $content, 'warnings' => $warnings);
    }

    /**
     * @param array<int, string> $warnings
     * @return array{type: string, message: string, warnings: array<int, string>}
     */
    private function error(string $message, array $warnings = array()): array {
        return array('type' => 'error', 'message' => $message, 'warnings' => $warnings);
    }

    /**
     * @param array<int, string> $warnings
     * @return array{type: string, message: string, warnings: array<int, string>}
     */
    private function line(string $message, array $warnings = array()): array {
        return array('type' => 'line', 'message' => $message, 'warnings' => $warnings);
    }

    /**
     * @param array<int, string> $warnings
     * @return array{type: string, message: string, warnings: array<int, string>}
     */
    private function success(string $message, array $warnings = array()): array {
        return array('type' => 'success', 'message' => $message, 'warnings' => $warnings);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WPCLIImportExportCommandService::class);
}
