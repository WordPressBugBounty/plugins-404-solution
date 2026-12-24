<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Import/export functionality delegated to focused services:
 *   - ABJ404_Solution_ExportService for export-side calls
 *   - ABJ404_Solution_ImportService for import-side calls
 *
 * Standalone class composed from PluginLogic. Holds factories so the
 * underlying services are constructed lazily on first use.
 */
class ABJ404_Solution_PluginLogicImportExport {

    /** @var callable */
    private $exportServiceFactory;

    /** @var callable */
    private $importServiceFactory;

    /** @var ABJ404_Solution_ExportService|null */
    private $exportService = null;

    /** @var ABJ404_Solution_ImportService|null */
    private $importService = null;

    /**
     * @param callable $exportServiceFactory Returns an ABJ404_Solution_ExportService instance.
     * @param callable $importServiceFactory Returns an ABJ404_Solution_ImportService instance.
     */
    function __construct(callable $exportServiceFactory, callable $importServiceFactory) {
        $this->exportServiceFactory = $exportServiceFactory;
        $this->importServiceFactory = $importServiceFactory;
    }

    /** @return ABJ404_Solution_ExportService */
    private function getExportService() {
        if ($this->exportService === null) {
            $this->exportService = ($this->exportServiceFactory)();
        }
        return $this->exportService;
    }

    /** @return ABJ404_Solution_ImportService */
    private function getImportService() {
        if ($this->importService === null) {
            $this->importService = ($this->importServiceFactory)();
        }
        return $this->importService;
    }

    /** @return string */
    function getExportFilename(string $format = 'native'): string {
        return $this->getExportService()->getExportFilename($format);
    }

    /**
     * @param string|null $format The requested export format key, 'native' for the plugin's own CSV. Null only
     *     from 4.4.2's import/export action, still in memory during an update.
     * @return void
     */
    function doExport(?string $format = null): void {
        $this->getExportService()->doExport($format);
    }

    /**
     * @param string $sourceFile Native export file path.
     * @param string $destinationFile Output file path.
     * @return array{error: string, left_out: int} `error` is empty on success; `left_out` counts the rows left out.
     */
    function convertExportCsvToRedirectionFormat($sourceFile, $destinationFile) {
        return $this->getExportService()->convertExportCsvToRedirectionFormat($sourceFile, $destinationFile);
    }

    /**
     * @param array<string, mixed>|null $uploadFile The uploaded file as RequestInput::file() reports it.
     * @param array{dryRun?: bool, overwriteExisting?: bool}|null $options Null only from 4.4.2's import action,
     *     still in memory during an update.
     * @return string
     */
    function doImportFile(?array $uploadFile = null, ?array $options = null): string {
        return $this->getImportService()->doImportFile($uploadFile, $options);
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param bool $dryRun
     * @return array<int, string>
     */
    function loadDataArrayFromFile(array $dataArray, bool $dryRun = false): array {
        return $this->getImportService()->loadDataArrayFromFile($dataArray, array('dryRun' => $dryRun));
    }

    /** @return array<string, string> */
    function splitCsvLine(string $line): array {
        return $this->getImportService()->splitCsvLine($line);
    }

    /**
     * @param array<int, string> $columns
     * @return bool
     */
    function isCompatibleImportHeaderRow(array $columns): bool {
        return $this->getImportService()->isCompatibleImportHeaderRow($columns);
    }

    /**
     * @param array<int, string> $columns
     * @return array<int, string>
     */
    function normalizeImportHeaders(array $columns): array {
        $result = $this->getImportService()->normalizeImportHeaders($columns);
        return array_map(function ($v) {
            return is_string($v) ? $v : '';
        }, $result);
    }

    /**
     * @param array<int, string> $row
     * @param array<int, string> $normalizedHeaders
     * @return array<string, string>
     */
    function mapImportRowByHeaders(array $row, array $normalizedHeaders): array {
        return $this->getImportService()->mapImportRowByHeaders($row, $normalizedHeaders);
    }

    /**
     * @param array<int, string> $columns
     * @return string
     */
    function detectImportFormatFromHeaders(array $columns): string {
        return $this->getImportService()->detectImportFormatFromHeaders($columns);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginLogicImportExport::class);
}
