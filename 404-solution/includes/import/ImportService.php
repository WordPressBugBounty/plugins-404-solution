<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns upload-level redirect-import orchestration.
 *
 * This service validates the uploaded file, streams it through
 * ImportCsvParser, delegates each canonical row to ImportRedirectRowProcessor,
 * and coordinates ImportProgressStore checkpoints so interrupted imports can
 * resume by re-uploading the same file content.
 */
class ABJ404_Solution_ImportService {

    const IMPORT_PROGRESS_OPTION = 'abj404_import_progress';
    const IMPORT_PROGRESS_CHECKPOINT_INTERVAL = 50;
    /** Bound continuous graph ownership while retaining per-row persistence. */
    const MUTATION_BATCH_ROWS = 50;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepository;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_ImportCsvParser */
    private $parser;

    /** @var ABJ404_Solution_ImportProgressStore */
    private $progressStore;

    /** @var ABJ404_Solution_ImportUploadValidator */
    private $uploadValidator;

    /** @var ABJ404_Solution_ImportRedirectRowProcessor */
    private $rowProcessor;

    /**
     * Constructor supports two signatures for backward compatibility:
     *   (1) New: (RedirectsRepository, ContentRepository, Logging)
     *   (2) Legacy: (DataAccess, Logging) -- DataAccess delegates to modules
     *
     * @param mixed $redirectsRepoOrDataAccess RedirectsRepository or legacy DataAccess facade
     * @param mixed $contentRepoOrLogging ContentRepository or legacy Logging
     * @param ABJ404_Solution_Logging|null $logging
     */
    function __construct($redirectsRepoOrDataAccess, $contentRepoOrLogging, $logging = null) {
        if ($logging === null) {
            /** @var ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepoOrDataAccess */
            $this->redirectsRepository = $redirectsRepoOrDataAccess;
            $this->contentRepository = (is_object($redirectsRepoOrDataAccess) && method_exists($redirectsRepoOrDataAccess, 'getContentRepo'))
                ? $redirectsRepoOrDataAccess->getContentRepo()
                : $redirectsRepoOrDataAccess;
            /** @var ABJ404_Solution_Logging $contentRepoOrLogging */
            $this->logger = $contentRepoOrLogging;
        } else {
            /** @var ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepoOrDataAccess */
            $this->redirectsRepository = $redirectsRepoOrDataAccess;
            /** @var ABJ404_Solution_ContentRepositoryInterface $contentRepoOrLogging */
            $this->contentRepository = $contentRepoOrLogging;
            $this->logger = $logging;
        }

        $this->parser = new ABJ404_Solution_ImportCsvParser();
        $this->progressStore = new ABJ404_Solution_ImportProgressStore(self::IMPORT_PROGRESS_OPTION);
        $this->uploadValidator = new ABJ404_Solution_ImportUploadValidator();
        $this->rowProcessor = new ABJ404_Solution_ImportRedirectRowProcessor(
            $this->redirectsRepository,
            $this->contentRepository,
            $this->logger
        );
    }

    /**
     * Expected formats:
     * - from_url,status,type,to_url,wp_type
     * - from_url,to_url
     *
     * The caller is the nonce-verified import action, which reads the upload and the two checkboxes from the
     * request and passes them in; this service never reads request input itself.
     *
     * @param array<string, mixed>|null $uploadFile The uploaded file as RequestInput::file() reports it, null when none arrived.
     * @param array{dryRun?: bool, overwriteExisting?: bool}|null $options Only explicit dryRun=false saves rows,
     *     and only overwriteExisting=true allows replacing an existing redirect for the source URL. Null only from
     *     a 4.4.2 caller, still in memory during an update.
     * @return string
     */
    function doImportFile(?array $uploadFile = null, ?array $options = null): string {
        if ($options === null) {
            $released = ABJ404_Solution_ReleasedImportExportRequest::import();
            $uploadFile = $released['file'];
            $options = $released['options'];
        }
        if ($uploadFile === null ||
                ABJ404_Solution_ExactInteger::readOr(
                    $uploadFile['error'] ?? null,
                    0,
                    -1
                ) !== UPLOAD_ERR_OK) {
            return __('File upload error.', '404-solution');
        }

        $validationError = $this->uploadValidator->validate($uploadFile);
        if ($validationError !== '') {
            return $validationError;
        }

        $tmpName = $this->uploadValidator->tmpName($uploadFile);
        $opened = ABJ404_Solution_HostFilesystemCall::fopen($tmpName, 'r');
        $file_handle = $opened['result'];
        if ($file_handle === false) {
            return __('Error opening the file.', '404-solution') .
                ($opened['warning'] !== null ? ' ' . $opened['warning'] : '');
        }

        $dryRun = ($options['dryRun'] ?? true) !== false;
        try {
            $hashResult = hash_file('sha256', $tmpName);
            $contentHash = ($dryRun || !is_string($hashResult)) ? '' : $hashResult;
            $runState = $this->initialRunState($contentHash, $dryRun);

            $delimiter = $this->parser->detectCsvDelimiterFromFile($file_handle);
            rewind($file_handle);
            $this->processFileRows(
                $file_handle,
                $delimiter,
                $options,
                $contentHash,
                $runState
            );
        } finally {
            fclose($file_handle);
        }

        $abortMessage = $runState->abortMessage();
        if ($abortMessage !== null) {
            return $abortMessage;
        }

        if (!$dryRun) {
            $this->progressStore->clearImportProgress();
        }

        return $this->formatImportResult($runState, $options);
    }

    /**
     * A fresh run, or one resumed from the checkpoint of an interrupted upload
     * of the same file content. Dry runs never resume.
     *
     * @param string $contentHash
     * @param bool $dryRun
     * @return ABJ404_Solution_ImportRunState
     */
    private function initialRunState(string $contentHash, bool $dryRun): ABJ404_Solution_ImportRunState {
        if ($dryRun) {
            return ABJ404_Solution_ImportRunState::fresh();
        }

        $existingProgress = $this->progressStore->getResumeProgress($contentHash);
        return $existingProgress === null
            ? ABJ404_Solution_ImportRunState::fresh()
            : ABJ404_Solution_ImportRunState::fromProgress($existingProgress);
    }

    /**
     * @param resource $fileHandle
     * @param string $delimiter
     * @param array{dryRun?: bool, overwriteExisting?: bool} $options
     * @param string $contentHash
     * @param ABJ404_Solution_ImportRunState $state
     * @return void
     */
    private function processFileRows($fileHandle, string $delimiter, array $options, string $contentHash,
                                     ABJ404_Solution_ImportRunState $state): void {
        $rows = $this->parser->readRows($fileHandle, $delimiter, $state->resumeFrom());
        $dryRun = ($options['dryRun'] ?? true) !== false;
        $batchError = $this->runImportBatches($rows, function (array $batch) use ($options, $dryRun, $contentHash, $state): bool {
            foreach ($batch as $entry) {
                $dataArray = $entry['data'];
                $dataRowsSeen = $entry['index'];
                if (isset($dataArray['error'])) { $state->abort($dataArray['error']); return false; }
                if ($this->isRepeatedHeaderDataRow($dataArray)) { continue; }
                $this->processDataArray(
                    $dataArray, $dataRowsSeen, $options, $contentHash, $state
                );
                if ($state->abortMessage() !== null) { return false; }
                $dataRowsSeen++;
                if (!$dryRun && ($dataRowsSeen % self::IMPORT_PROGRESS_CHECKPOINT_INTERVAL) === 0) {
                    $this->persistCheckpoint($contentHash, $dataRowsSeen, $state);
                }
            }
            return true;
        }, $dryRun);
        if ($batchError !== '') { $state->abort($batchError); }
    }

    /**
     * Prefetch a bounded batch before ownership, then persist its rows individually.
     * File parsing, including long blank runs, never holds the graph mutex.
     * @param \Generator<int,array{index:int,data:array<string,string>}> $rows
     * @param callable(array<int,array{index:int,data:array<string,string>}>):bool $operation False stops the file.
     */
    public function runImportBatches(\Generator $rows, callable $operation, bool $dryRun = false): string {
        while ($rows->valid()) {
            $batch = array();
            for ($row = 0; $row < self::MUTATION_BATCH_ROWS && $rows->valid(); $row++, $rows->next()) {
                $batch[] = $rows->current();
            }
            $continue = false;
            $error = $this->runWithImportBatch(function () use ($operation, $batch, &$continue): void {
                $continue = $operation($batch);
            }, $dryRun);
            if ($error !== '') { return $error; }
            if (!$continue) { break; }
        }
        return '';
    }

    /**
     * Dry runs retain ordinary read semantics; real rows keep their own admission fences.
     * @param callable():void $operation Bounded file batch.
     */
    private function runWithImportBatch(callable $operation, bool $dryRun = false): string {
        if ($dryRun) { $operation(); return ''; }
        $repository = $this->redirectsRepository;
        if ($repository instanceof ABJ404_Solution_DataAccess) { $repository = $repository->getRedirectsRepo(); }
        return $repository->runWithImportBatch($operation);
    }

    /**
     * @param array<string, string> $dataArray
     * @return bool
     */
    private function isRepeatedHeaderDataRow(array $dataArray): bool {
        return isset($dataArray['from_url']) &&
            ($dataArray['from_url'] === 'from_url' || $dataArray['from_url'] === 'request');
    }

    /**
     * @param array<string, string> $dataArray
     * @param int $dataRowsSeen
     * @param array{dryRun?: bool, overwriteExisting?: bool} $options
     * @param string $contentHash
     * @param ABJ404_Solution_ImportRunState $state
     * @return void
     */
    private function processDataArray(array $dataArray, int $dataRowsSeen, array $options, string $contentHash,
                                      ABJ404_Solution_ImportRunState $state): void {
        try {
            $state->beginRow();
            $dataArray['__line_number'] = (string)($dataRowsSeen + 1);
            $outcome = $this->rowProcessor->importRowOutcome($dataArray, $options);
            $state->recordRowOutcome($outcome['issues'], $outcome['replacesExisting']);
        } catch (\Throwable $e) {
            $dryRun = ($options['dryRun'] ?? true) !== false;
            $this->recordPausedImport($contentHash, $dataRowsSeen, $state, $dryRun, $e);
            $state->abort(sprintf(
                /* translators: 1: row number the import stopped at, 2: number of redirects imported so far. */
                __('Import paused at row %1$d. %2$d redirect(s) imported so far. Re-upload the same file to resume from row %1$d.', '404-solution'),
                $dataRowsSeen + 1,
                $state->valid()
            ));
        }
    }

    /**
     * @param string $contentHash
     * @param int $dataRowsSeen
     * @param ABJ404_Solution_ImportRunState $state
     * @param bool $dryRun
     * @param Throwable $e
     * @return void
     */
    private function recordPausedImport(string $contentHash, int $dataRowsSeen, ABJ404_Solution_ImportRunState $state,
                                        bool $dryRun, \Throwable $e): void {
        if (!$dryRun) {
            $this->progressStore->persistImportProgress($contentHash, array_merge(
                $state->progressSnapshot($dataRowsSeen, max(0, $state->processed() - 1)),
                array(
                    'last_error' => $e->getMessage(),
                    'paused_at'  => ABJ404_Solution_ServiceLocator::clock()->now(),
                )
            ));
        }
        $this->logger->warn(sprintf(
            'Import paused at row %d of %d due to: %s',
            $dataRowsSeen + 1,
            $dataRowsSeen + 1,
            $e->getMessage()
        ));
    }

    /**
     * @param string $contentHash
     * @param int $dataRowsSeen
     * @param ABJ404_Solution_ImportRunState $state
     * @return void
     */
    private function persistCheckpoint(string $contentHash, int $dataRowsSeen, ABJ404_Solution_ImportRunState $state): void {
        $this->progressStore->persistImportProgress(
            $contentHash,
            $state->progressSnapshot($dataRowsSeen, $state->processed())
        );
    }

    /**
     * @param ABJ404_Solution_ImportRunState $state
     * @param array{dryRun?: bool, overwriteExisting?: bool} $options
     * @return string
     */
    private function formatImportResult(ABJ404_Solution_ImportRunState $state, array $options): string {
        $dryRun = ($options['dryRun'] ?? true) !== false;
        $issues = $state->issueSummary()->messages($dryRun ? 20 : 100);
        if ($dryRun) {
            $msg = sprintf(
                /* translators: 1: number of valid redirects, 2: number of invalid rows, 3: total rows processed. */
                __('Dry run complete. Valid redirects: %1$d. Invalid rows: %2$d. Total rows processed: %3$d.', '404-solution'),
                $state->valid(),
                $state->invalid(),
                $state->processed()
            );
            return count($issues) > 0
                ? $msg . ' ' . __('Preview issues:', '404-solution') . ' ' . implode(", <BR/>\n", $issues)
                : $msg;
        }
        if (count($issues) > 0) {
            return __('Error:', '404-solution') . ' ' . implode(", <BR/>\n", $issues);
        }
        if (($options['overwriteExisting'] ?? false) === true && $state->overwritten() > 0) {
            return sprintf(
                /* translators: %d: number of existing redirects that were overwritten. */
                __('The file seems to have loaded okay. %d existing redirect(s) were overwritten. Please check the redirects page.', '404-solution'),
                $state->overwritten()
            );
        }
        return __('The file seems to have loaded okay. Please check the redirects page.', '404-solution');
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param array{dryRun?: bool, overwriteExisting?: bool} $options
     * @return array<int, string>
     */
    function loadDataArrayFromFile($dataArray, array $options = array('dryRun' => false)): array {
        return $this->rowProcessor->importRow($dataArray, $options);
    }

    /**
     * @param mixed $line
     * @return array<string, string>
     */
    function splitCsvLine($line): array {
        return $this->parser->splitCsvLine($line);
    }

    /** @param array<int, string> $columns @return bool */
    function isCompatibleImportHeaderRow($columns): bool {
        return $this->parser->isCompatibleImportHeaderRow($columns);
    }

    /**
     * @param array<int, string> $columns
     * @return array<int, string|null>
     */
    function normalizeImportHeaders($columns): array {
        return $this->parser->normalizeImportHeaders($columns);
    }

    /** @param array<int, string> $columns @return string */
    function detectImportFormatFromHeaders($columns): string {
        return $this->parser->detectImportFormatFromHeaders($columns);
    }

    /**
     * @param array<int, string> $row
     * @param array<int, string|null> $normalizedHeaders
     * @return array<string, string>
     */
    function mapImportRowByHeaders($row, $normalizedHeaders): array {
        return $this->parser->mapImportRowByHeaders($row, $normalizedHeaders);
    }

    /**
     * @param array<int, string> $columns
     * @return array<string, string>
     */
    function mapImportRowWithoutHeaders($columns): array {
        return $this->parser->mapImportRowWithoutHeaders($columns);
    }

    /** @param resource $fileHandle @return string */
    function detectCsvDelimiterFromFile($fileHandle): string {
        return $this->parser->detectCsvDelimiterFromFile($fileHandle);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ImportService::class);
}
