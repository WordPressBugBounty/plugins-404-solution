<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * WP-CLI command group for 404 Solution.
 *
 * Registered as: wp abj404 <subcommand>
 */
class ABJ404_Solution_WPCLICommands extends \WP_CLI_Command {

    /** @var ABJ404_Solution_WPCLIImportExportCommandService|null Injected service; null => container/new fallback. */
    private $injectedImportExportService;

    /**
     * @param ABJ404_Solution_WPCLIImportExportCommandService|null $importExportService Optional injected
     *     import/export application service. WP-CLI instantiates this command class with no constructor
     *     arguments, so the parameter is optional and production wiring is unchanged. The seam exists so
     *     tests (and any embedder) can drive the import/export workflow against an explicit DataAccess
     *     without mutating global container state.
     */
    public function __construct($importExportService = null) {
        $this->injectedImportExportService =
            $importExportService instanceof ABJ404_Solution_WPCLIImportExportCommandService
                ? $importExportService
                : null;
    }

    /**
     * List redirects.
     *
     * @subcommand list
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function list_redirects($args, $assocArgs) {
        $this->presenter()->present($this->redirectService()->listRedirects(
            $this->assocString($assocArgs, 'status', ''),
            $this->assocString($assocArgs, 'format', 'table')
        ));
    }

    /**
     * Create a manual redirect.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function create($args, $assocArgs) {
        $this->presenter()->present($this->redirectService()->createRedirect(
            isset($assocArgs['from']) ? trim((string)$assocArgs['from']) : '',
            isset($assocArgs['to']) ? trim((string)$assocArgs['to']) : '',
            $this->assocString($assocArgs, 'code', '301'),
            isset($assocArgs['regex']),
            array('query_mode' => $assocArgs['query-mode'] ?? null)
        ));
    }

    /**
     * Move a redirect to the trash.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function delete($args, $assocArgs) {
        $this->presenter()->present($this->redirectService()->deleteRedirect(
            isset($args[0]) ? trim((string)$args[0]) : ''
        ));
    }

    /**
     * Show summary statistics.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function stats($args, $assocArgs) {
        $container = ABJ404_Solution_ServiceContainer::getInstance();
        $statsRepository = null;
        if (!$container->has('stats_repository') && $container->has('data_access')) {
            $candidate = $container->get('data_access');
            if (is_object($candidate) && method_exists($candidate, 'getStatsDashboardSnapshot')) {
                $statsRepository = $candidate;
            }
        }
        if ($statsRepository === null) {
            $statsRepository = ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__);
        }
        $snapshot = $statsRepository->getStatsDashboardSnapshot(false);
        if ($this->presentStatsSnapshotStatus($snapshot)) { return; }
        $data = $snapshot['data'];

        /** @var array<string, mixed> $dataAsStrMap */
        $dataAsStrMap = $data;
        $redirects = isset($dataAsStrMap['redirects']) && is_array($dataAsStrMap['redirects']) ? $dataAsStrMap['redirects'] : array();
        $captured = isset($dataAsStrMap['captured']) && is_array($dataAsStrMap['captured']) ? $dataAsStrMap['captured'] : array();

        $this->presenter()->present(array(
            'type' => 'format',
            'format' => 'table',
            'rows' => array(
                array('metric' => 'Auto (301)', 'count' => intval($redirects['auto301'] ?? 0)),
                array('metric' => 'Auto (302)', 'count' => intval($redirects['auto302'] ?? 0)),
                array('metric' => 'Manual (301)', 'count' => intval($redirects['manual301'] ?? 0)),
                array('metric' => 'Manual (302)', 'count' => intval($redirects['manual302'] ?? 0)),
                array('metric' => 'Trashed', 'count' => intval($redirects['trashed'] ?? 0)),
                array('metric' => 'Captured 404s', 'count' => intval($captured['captured'] ?? 0)),
                array('metric' => 'Ignored', 'count' => intval($captured['ignored'] ?? 0)),
                array('metric' => 'Captured trash', 'count' => intval($captured['trashed'] ?? 0)),
            ),
            'fields' => array('metric', 'count'),
        ));
    }

    /**
     * Surface availability and error identity before rendering any metric rows.
     * @param array{data:array<string,mixed>,generation?:string,error?:array{code:int|string,message:string}} $snapshot
     * @return bool True when no publication exists to render.
     */
    private function presentStatsSnapshotStatus(array $snapshot): bool {
        if (isset($snapshot['error'])) {
            $error = $snapshot['error'];
            $message = 'Statistics unavailable: ' . $error['message'] . ' (' . $error['code'] . ')';
            if ($snapshot['data'] === array()) {
                $this->presenter()->present(array('type' => 'error', 'message' => $message));
                return true;
            }
            $this->presenter()->present(array('type' => 'content', 'content' => '',
                'warnings' => array($message)));
        }
        if ($snapshot['data'] !== array()) { return false; }
        $generation = $snapshot['generation'] ?? '';
        $this->presenter()->present(array('type' => 'line', 'message' => 'Statistics pending: '
            . ($generation !== '' ? $generation : 'awaiting first publication')));
        return true;
    }

    /**
     * Purge captured 404s.
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function purge($args, $assocArgs) {
        $prepared = $this->redirectService()->preparePurge(
            isset($args[0]) ? strtolower(trim((string)$args[0])) : ''
        );
        if (($prepared['type'] ?? '') !== 'confirm') {
            $this->presenter()->present($prepared);
            return;
        }

        $count = ABJ404_Solution_ExactInteger::readOr($prepared['count'] ?? null, 0, 0);
        $this->presenter()->confirm(
            "This will permanently delete {$count} captured 404 entr" . ($count === 1 ? 'y' : 'ies') . '. Continue?',
            $assocArgs
        );
        $this->presenter()->present($this->redirectService()->purgeCaptured());
    }

    /**
     * Import redirects from a CSV file.
     *
     * @subcommand import
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function import_redirects($args, $assocArgs) {
        $this->presenter()->present($this->importExportService()->importRedirects(
            isset($args[0]) ? (string)$args[0] : '',
            isset($assocArgs['dry-run'])
        ));
    }

    /**
     * Export redirects to stdout or a file.
     *
     * @subcommand export
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function export_redirects($args, $assocArgs) {
        $this->presenter()->present($this->importExportService()->exportRedirects(
            $this->assocString($assocArgs, 'format', 'native'),
            isset($assocArgs['output']) ? trim((string)$assocArgs['output']) : ''
        ));
    }

    /**
     * Flush one or more internal caches.
     *
     * @subcommand flush-cache
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function flush_cache($args, $assocArgs) {
        $type = $this->assocString($assocArgs, 'type', 'all');
        $validTypes = array('spelling', 'ngram', 'permalink', 'all');
        if (!in_array($type, $validTypes, true)) {
            $this->presenter()->present(array('type' => 'error', 'message' => 'Invalid type. Choose one of: ' . implode(', ', $validTypes)));
            return;
        }

        $contentRepository = ABJ404_Solution_ServiceLocator::get('content_repository');
        $flushed = array();
        $failed = array();

        if ($type === 'spelling' || $type === 'all') {
            $error = $contentRepository->deleteSpellingCache();
            if ($error === '') {
                $flushed[] = 'spelling';
            } else {
                $failed[] = 'spelling (' . $error . ')';
            }
        }

        if ($type === 'permalink' || $type === 'all') {
            $error = $contentRepository->truncatePermalinkCacheTable();
            if ($error === '') {
                $flushed[] = 'permalink';
            } else {
                $failed[] = 'permalink (' . $error . ')';
            }
        }

        if ($type === 'ngram' || $type === 'all') {
            $error = ABJ404_Solution_ServiceLocator::get('ngram_cache_emptier')->emptyCache();
            if ($error === '') {
                // The table is empty, so nothing is built and no walk is part way through. A refusal leaves the
                // rows, and the records that describe them stay as they are.
                // abj404-update-window-unreachable: a WP-CLI process runs one command on the files present at its boot and never swaps the plugin directory under it
                (new ABJ404_Solution_NGramRebuildProgressState(new ABJ404_Solution_NGramNetworkOptionStore()))->markEmpty();
                $flushed[] = 'ngram';
            } else {
                $failed[] = 'ngram (' . $error . ')';
            }
        }

        if ($failed !== array()) {
            $this->presenter()->present(array('type' => 'error', 'message' => 'Could not flush caches: '
                . implode(', ', $failed) . ($flushed === array() ? '' : '. Flushed: ' . implode(', ', $flushed))));
            return;
        }
        $this->presenter()->present(array('type' => 'success', 'message' => 'Flushed caches: ' . implode(', ', $flushed)));
    }

    /**
     * Test which stored redirect would fire for a given URL.
     *
     * @subcommand test
     *
     * @param array<int, string> $args
     * @param array<string, string> $assocArgs
     * @return void
     */
    public function test_redirect($args, $assocArgs) {
        $this->presenter()->present($this->redirectService()->testRedirect(
            isset($args[0]) ? trim((string)$args[0]) : ''
        ));
    }

    private function presenter(): ABJ404_Solution_WPCLICommandPresenter {
        $presenter = ABJ404_Solution_ServiceContainer::safeGet('wpcli_command_presenter');
        if ($presenter instanceof ABJ404_Solution_WPCLICommandPresenter) {
            return $presenter;
        }
        return new ABJ404_Solution_WPCLICommandPresenter();
    }

    private function redirectService(): ABJ404_Solution_WPCLIRedirectCommandService {
        $service = ABJ404_Solution_ServiceContainer::safeGet('wpcli_redirect_command_service');
        if ($service instanceof ABJ404_Solution_WPCLIRedirectCommandService) {
            return $service;
        }
        return new ABJ404_Solution_WPCLIRedirectCommandService();
    }

    private function importExportService(): ABJ404_Solution_WPCLIImportExportCommandService {
        if ($this->injectedImportExportService instanceof ABJ404_Solution_WPCLIImportExportCommandService) {
            return $this->injectedImportExportService;
        }
        $service = ABJ404_Solution_ServiceContainer::safeGet('wpcli_import_export_command_service');
        if ($service instanceof ABJ404_Solution_WPCLIImportExportCommandService) {
            return $service;
        }
        return new ABJ404_Solution_WPCLIImportExportCommandService();
    }

    /**
     * @param array<string, string> $assocArgs
     * @param string $key
     * @param string $default
     * @return string
     */
    private function assocString(array $assocArgs, string $key, string $default): string {
        return isset($assocArgs[$key]) ? strtolower(trim((string)$assocArgs[$key])) : $default;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WPCLICommands::class);
}
