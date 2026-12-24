<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns the redirect-export pipeline.
 *
 * Reads exportable (manual + regex, non-trashed) redirects, resolves their
 * destinations, and delivers them in one of seven output formats:
 *   - native CSV (the round-trip-able shape this plugin's own importer reads)
 *   - Redirection-plugin CSV (delegated through a native-to-Redirection conversion)
 *   - Apache .htaccess, Nginx, Cloudflare Workers, Netlify _redirects and Vercel JSON rule files
 *     (their text is rendered by ABJ404_Solution_ServerRedirectRuleFormats)
 *
 * Does NOT own the import pipeline. See ABJ404_Solution_ImportService.
 */
class ABJ404_Solution_ExportService {

    /** @var ABJ404_Solution_ViewReadServiceInterface */
    private $viewReadService;

    /** @var mixed Logger-like object supplied by production or legacy tests. */
    private $logger;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface|null */
    private $redirectsRepository;

    /**
     * Constructor supports three signatures for backward compatibility:
     *   (1) New: (ViewReadService, Logging, RedirectsRepository)
     *   (2) Alternate injected order: (ViewReadService, RedirectsRepository, Logging)
     *   (3) Legacy: (DataAccess, Logging) -- DataAccess implements ViewReadService methods
     *
     * @param mixed $viewReadServiceOrDataAccess
     * @param mixed $loggingOrRedirectsRepository
     * @param mixed $redirectsRepositoryOrLogging
     */
    function __construct($viewReadServiceOrDataAccess, $loggingOrRedirectsRepository, $redirectsRepositoryOrLogging = null) {
        /** @var ABJ404_Solution_ViewReadServiceInterface $viewReadServiceOrDataAccess */
        $this->viewReadService = $viewReadServiceOrDataAccess;
        $this->logger = $loggingOrRedirectsRepository;
        $this->redirectsRepository = null;

        if ($loggingOrRedirectsRepository instanceof ABJ404_Solution_RedirectsRepositoryInterface) {
            $this->redirectsRepository = $loggingOrRedirectsRepository;
            /** @var ABJ404_Solution_Logging $redirectsRepositoryOrLogging */
            $this->logger = $redirectsRepositoryOrLogging;
        } elseif ($redirectsRepositoryOrLogging instanceof ABJ404_Solution_RedirectsRepositoryInterface) {
            $this->redirectsRepository = $redirectsRepositoryOrLogging;
        } elseif ($viewReadServiceOrDataAccess instanceof ABJ404_Solution_RedirectsRepositoryInterface) {
            $this->redirectsRepository = $viewReadServiceOrDataAccess;
        } elseif (is_object($viewReadServiceOrDataAccess) && method_exists($viewReadServiceOrDataAccess, 'getRedirectsRepo')) {
            $candidate = $viewReadServiceOrDataAccess->getRedirectsRepo();
            if ($candidate instanceof ABJ404_Solution_RedirectsRepositoryInterface) {
                $this->redirectsRepository = $candidate;
            }
        }
    }

    /**
     * Legacy browser-export path for retention cleanup. Active exports use RedirectExportWorkspace.
     * @param string $format
     * @return string
     */
    function getExportFilename($format = 'native') {
        if ($format === 'redirection') {
            return abj404_getUploadsDir() . 'export-redirection.csv';
        }
        return abj404_getUploadsDir() . 'export.csv';
    }

    /**
     * The generated rules for a server-level or edge format, rendered from the current exportable redirects.
     * The WP-CLI export and the browser download both read their rule file through here, and both report
     * `left_out` to the person who asked, because a redirect the format cannot write is not in the file.
     *
     * @param string $format The requested export format key.
     * @return array{body: string, left_out: int}|WP_Error|null The rule file body and how many redirects were left
     *     out of it; WP_Error when the redirects could not be read (no rule file exists then, because a file
     *     rendered from "no redirects" would remove every redirect from the server's config); or null when $format
     *     is not a server-level format (a CSV format). The return has no native type: PHP 7.4 has no union types.
     */
    public function serverFormatContent(string $format) {
        if (!ABJ404_Solution_ServerRedirectRuleFormats::isServerFormat($format)) {
            return null;
        }
        $redirects = $this->getExportableRedirects();
        if ($redirects instanceof WP_Error) {
            return $redirects;
        }
        return ABJ404_Solution_ServerRedirectRuleFormats::render($format, $redirects);
    }

    /**
     * The caller is the nonce-verified export action, which reads the format from the request and passes it in.
     *
     * @param string|null $format The requested export format key, 'native' for the plugin's own CSV. Null only
     *     from a 4.4.2 caller, still in memory during an update.
     * @return void
     */
    function doExport(?string $format = null) {
        $format = $format ?? ABJ404_Solution_ReleasedImportExportRequest::exportFormat();
        if (ABJ404_Solution_ServerRedirectRuleFormats::isServerFormat($format)) {
            $this->doServerFormatExport($format);
            return;
        }

        $workspace = ABJ404_Solution_RedirectExportWorkspace::create();
        if ($workspace instanceof WP_Error) {
            $this->exportFailure($workspace);
            return;
        }
        try {
            $tempFile = $workspace->csvPath($format);
            $nativeExportFile = $workspace->csvPath();
            $failure = $this->writeNativeCsv($nativeExportFile);
            if ($failure instanceof WP_Error) {
                $this->exportFailure($failure);
                return;
            }
            if ($format === 'redirection') {
                $converted = $this->convertExportCsvToRedirectionFormat($nativeExportFile, $tempFile);
                if ($converted['error'] !== '') {
                    $this->exportFailure(new WP_Error('export_conversion_failed', $converted['error']));
                    return;
                }
                $this->reportLeftOutRedirects($format, $converted['left_out']);
            }
            if (!file_exists($tempFile)) {
                $this->log('infoMessage', "I don't see any data to export.");
                return;
            }
            if (!$this->sendDownload($tempFile, basename($tempFile), 'text/csv; charset=utf-8')) {
                return;
            }
        } finally {
            $workspace->close();
        }
        exit();
    }

    /**
     * Send a generated export file to the browser as a download. Once the page has begun printing, the
     * download headers are refused and the file would print into the page, so that is reported instead.
     *
     * @param string $path The generated file.
     * @param string $filename The name the browser saves it under.
     * @param string $mime The Content-Type of the file.
     * @return bool False when nothing was sent.
     */
    private function sendDownload(string $path, string $filename, string $mime): bool {
        if (headers_sent()) {
            // Only the failure report needs to know where output started. The test
            // suite's function rewriter cannot fill these two by-reference
            // arguments, so a download that can proceed does not pass them.
            $outputFile = '';
            $outputLine = 0;
            headers_sent($outputFile, $outputLine);
            $origin = $outputFile ? ' by ' . $outputFile . ' on line ' . $outputLine : '';
            $this->exportFailure(new WP_Error('export_headers_already_sent',
                'The download could not start because output had already been sent' . $origin . '.'));
            return false;
        }
        header('Content-Description: File Transfer');
        header('Content-Disposition: attachment; filename=' . $filename);
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($path));
        header('Content-Type: ' . $mime);
        readfile($path);
        return true;
    }

    /**
     * Tell the person who downloaded an export that it is shorter than their list, on the plugin screen they
     * download it from (the notice shows when that screen next loads, because the download ends the request).
     * The file is still delivered. The message holds a count and no redirect data.
     *
     * @param string $format The export format key: a server format or 'redirection'.
     * @param int $leftOut How many redirects the file left out; nothing is recorded when it is 0.
     * @return void
     */
    private function reportLeftOutRedirects(string $format, int $leftOut): void {
        if ($leftOut <= 0) {
            return;
        }
        $this->recordNotice(ABJ404_Solution_ServerRedirectRuleFormats::leftOutMessage($format, $leftOut),
            ABJ404_Solution_RedirectExportNotice::SEVERITY_WARNING);
    }

    /**
     * Log an export that did not happen and tell the person who asked for it, as an error notice on the plugin
     * screen they load next.
     *
     * @param WP_Error $failure Why no file was produced.
     * @return void
     */
    private function exportFailure(WP_Error $failure): void {
        $detail = 'Export failed (' . $failure->get_error_code() . '): ' . $failure->get_error_message();
        $this->log('warn', $detail);
        $this->recordNotice($detail, ABJ404_Solution_RedirectExportNotice::SEVERITY_ERROR);
    }

    /**
     * Keep a one-shot notice for the person exporting; a store the host refuses is logged, never silent.
     *
     * @param string $message What happened, with no redirect data.
     * @param string $severity One of ABJ404_Solution_RedirectExportNotice::SEVERITY_*.
     * @return void
     */
    private function recordNotice(string $message, string $severity): void {
        if (!ABJ404_Solution_RedirectExportNotice::record($message, $severity)) {
            $this->log('warn', 'The export notice could not be stored for the exporting user: ' . $message);
        }
    }

    /**
     * Serve a server-level or edge/CDN format export from the private export workspace.
     *
     * @param string $format One of: htaccess, nginx, cloudflare, netlify, vercel.
     * @return void
     */
    private function doServerFormatExport($format) {
        $delivery = ABJ404_Solution_ServerRedirectRuleFormats::delivery($format);
        $content = $this->serverFormatContent($format);
        if ($delivery === null || $content === null) {
            $this->log('warn', 'Unknown server export format: ' . $format);
            return;
        }
        if ($content instanceof WP_Error) {
            $this->exportFailure($content);
            return;
        }

        // Served from the guarded export workspace through readfile(), like the CSV formats: the body is a
        // generated rule file, not markup, so there is nothing to HTML-escape and it never passes through an echo.
        $body = $content['body'];
        $workspace = ABJ404_Solution_RedirectExportWorkspace::create();
        if ($workspace instanceof WP_Error) {
            $this->exportFailure($workspace);
            return;
        }
        try {
            // The workspace a request that began on 4.4.2 holds names only CSV files; any workspace path serves a download.
            $path = method_exists($workspace, 'downloadPath')
                ? $workspace->downloadPath() : $workspace->csvPath();
            $written = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => file_put_contents($path, $body, LOCK_EX)
            );
            if (!is_int($written['result'])) {
                $this->exportFailure(new WP_Error('export_write_failed',
                    'Could not write the ' . $format . ' export (' . ($written['warning'] ?? 'write failed') . ').'));
                return;
            }
            $this->reportLeftOutRedirects($format, $content['left_out']);
            if (!$this->sendDownload($path, $delivery['filename'], $delivery['mime'])) {
                return;
            }
        } finally {
            $workspace->close();
        }
        exit();
    }

    /**
     * Write the native CSV (the shape this plugin's own importer reads) to
     * $tempFile. The file is not created when the export query cannot run.
     *
     * @param string $tempFile
     * @return WP_Error|null Database/write failure, or null on success.
     */
    public function writeNativeCsv(string $tempFile): ?WP_Error {
        return ABJ404_Solution_NativeRedirectCsvWriter::write($tempFile, $this->viewReadService->redirectsExportRows());
    }

    /**
     * Fetch all exportable (manual + regex, non-trashed) redirects and resolve
     * destination URLs. A redirect with no destination to export (see
     * ABJ404_Solution_RedirectExportDestination::forServerRule()) is passed on with an empty `dest`, and
     * ABJ404_Solution_ServerRedirectRuleFormats::render() leaves it out and counts it with the other redirects
     * the format cannot write, so no redirect disappears here without being counted.
     *
     * Each returned element has:
     *   source   string  The from-URL stored in the DB (relative path or full URL).
     *   dest     string  Resolved destination URL or path; '' when the redirect has no destination to export.
     *   code     int     HTTP status code (301, 302, 410, ...).
     *   is_regex bool    Whether this is a regex redirect.
     *
     * @return array<int, array{source: string, dest: string, code: int, is_regex: bool}>|WP_Error The redirects (an
     *     empty array when the site has none), or WP_Error when they could not be read: an empty list and a failed
     *     read are different answers, and only the first may produce an empty rule file.
     */
    function getExportableRedirects() {
        if (!$this->redirectsRepository instanceof ABJ404_Solution_RedirectsRepositoryInterface) {
            return new WP_Error('export_repository_unavailable',
                'The redirects repository is not available for server-format export.');
        }

        $rows = $this->redirectsRepository->getExportableRedirectRows();
        if ($rows instanceof WP_Error) {
            return $rows;
        }

        $redirects = array();
        foreach ($rows as $row) {
            $dest = ABJ404_Solution_RedirectExportDestination::forServerRule($row);
            $redirects[] = array(
                'source'   => $row['source'],
                'dest'     => $dest ?? '',
                'code'     => $row['code'],
                'is_regex' => $row['is_regex'],
            );
        }

        return $redirects;
    }

    /** @param 'warn'|'infoMessage' $method */
    private function log(string $method, string $message): void {
        if (is_object($this->logger) && method_exists($this->logger, $method)) {
            $this->logger->$method($message);
            return;
        }

        $logger = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('logging') : null;
        if (is_object($logger) && method_exists($logger, $method)) {
            $logger->$method($message);
            return;
        }

        abj404_logPhpFallback('service-resolution-fallback', $message);
    }

    /**
     * Convert native export format to a Redirection-compatible CSV shape. The Redirection format needs a source and
     * a target on every row, so a row without either is left out of the file and counted in `left_out`, the same
     * count a server format reports (see ABJ404_Solution_ServerRedirectRuleFormats::leftOutMessage()).
     *
     * @param string $sourceFile Native export file path.
     * @param string $destinationFile Output file path.
     * @return array{error: string, left_out: int} `error` is '' on success and the message otherwise (then nothing
     *     was counted); `left_out` is how many native rows the Redirection file does not hold.
     */
    function convertExportCsvToRedirectionFormat($sourceFile, $destinationFile) {
        if (!file_exists($sourceFile)) {
            return array('error' => __('Error: Native export file does not exist.', '404-solution'), 'left_out' => 0);
        }

        $opened = ABJ404_Solution_HostFilesystemCall::fopen($sourceFile, 'r');
        $in = $opened['result'];
        if ($in === false || $opened['warning'] !== null) {
            if (is_resource($in)) {
                ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($in));
            }
            return array('error' => 'Could not read native export file: ' . ($opened['warning'] ?? 'open failed'), 'left_out' => 0);
        }

        $opened = ABJ404_Solution_HostFilesystemCall::fopen($destinationFile, 'w');
        $out = $opened['result'];
        if ($out === false || $opened['warning'] !== null) {
            ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($in));
            if (is_resource($out)) {
                ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($out));
                ABJ404_Solution_FileSystemService::safeUnlink($destinationFile);
            }
            return array('error' => 'Could not create Redirection export file: ' . ($opened['warning'] ?? 'open failed'), 'left_out' => 0);
        }

        try {
            $conversion = $this->convertCsvRows($in, $out);
        } finally {
            $inClosed = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($in));
            $outClosed = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static fn() => fclose($out));
        }
        $error = $conversion['error'];
        $leftOut = $conversion['left_out'];
        if ($error === null && ($inClosed['result'] === false || $inClosed['warning'] !== null)) {
            $error = 'Could not close native export file: ' . ($inClosed['warning'] ?? 'close failed');
        }
        if ($error === null && ($outClosed['result'] === false || $outClosed['warning'] !== null)) {
            $error = $outClosed['warning'] ?? 'close failed';
        }
        if ($error !== null) {
            ABJ404_Solution_FileSystemService::safeUnlink($destinationFile);
            return array('error' => 'Could not complete Redirection export: ' . $error, 'left_out' => 0);
        }
        return array('error' => '', 'left_out' => $leftOut);
    }

    /**
     * @param resource $in
     * @param resource $out
     * @return array{error: ?string, left_out: int}
     */
    private function convertCsvRows($in, $out): array {
        $leftOut = 0;
        $error = ABJ404_Solution_NativeRedirectCsvWriter::writeCsvRow($out, array('source', 'target', 'regex', 'code'));
        $header = true;
        while ($error === null) {
            $read = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => fgetcsv($in, 0, ',', '"', '\\')
            );
            $row = $read['result'];
            if ($read['warning'] !== null || ($row === false && !feof($in))) {
                $error = 'Could not read native export file: ' . ($read['warning'] ?? 'read failed');
                break;
            }
            if ($row === false) {
                break;
            }
            if ($header) {
                $header = false;
                continue;
            }
            if (!is_array($row) || count($row) < 4) {
                $leftOut++;
                continue;
            }
            $from = trim((string)$row[0]);
            $status = trim((string)$row[1]);
            $to = trim((string)$row[3]);
            if ($from === '' || $to === '') {
                $leftOut++;
                continue;
            }

            $regexFlag = (strtolower($status) === 'regex') ? '1' : '0';
            $code = isset($row[6]) ? trim((string)$row[6]) : '301';
            if ($code === '' || !is_numeric($code)) {
                $code = '301';
            }
            $error = ABJ404_Solution_NativeRedirectCsvWriter::writeCsvRow($out, array($from, $to, $regexFlag, $code));
        }
        return array('error' => $error, 'left_out' => $leftOut);
    }

    /*
     * Upgrade-only: the rule generators 4.4.2's WP-CLI export names, still in memory during an update.
     * Delete with 4.4.2 update support.
     */

    public function generateHtaccessRules(): string {
        return $this->releasedRuleFile('htaccess');
    }

    public function generateNginxRules(): string {
        return $this->releasedRuleFile('nginx');
    }

    public function generateCloudflareWorkerScript(): string {
        return $this->releasedRuleFile('cloudflare');
    }

    public function generateNetlifyRedirects(): string {
        return $this->releasedRuleFile('netlify');
    }

    public function generateVercelRedirects(): string {
        return $this->releasedRuleFile('vercel');
    }

    /** The released caller writes whatever it gets to the server's rule file, so a failed read stops the command. */
    private function releasedRuleFile(string $format): string {
        $content = $this->serverFormatContent($format);
        if (!is_array($content)) {
            wp_die(esc_html($content instanceof WP_Error ? $content->get_error_message() : $format));
        }
        return $content['body'];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ExportService::class);
}
