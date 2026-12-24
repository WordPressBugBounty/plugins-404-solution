<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reads and shapes REST API list/stat/test data without owning route wiring.
 */
final class ABJ404_Solution_RestApiReadService {

    /** @var ABJ404_Solution_ViewReadServiceInterface */
    private $viewRead;
    /** @var ABJ404_Solution_LogsRepositoryInterface */
    private $logsRepo;
    private ABJ404_Solution_StatsRepositoryInterface $statsRepo;
    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;
    private ABJ404_Solution_RestApiResponsePresenter $presenter;

    /**
     * Built with these five arguments, or with the seven the previous release's RestApiController passes (view reads,
     * redirects repository, logs repository, stats repository, database core, plugin logic, presenter): a REST
     * request that runs while the plugin updates can still hold that controller. The service no longer needs the
     * redirects repository or the plugin logic (KD-498). The presenter in the fifth place is what tells the shapes
     * apart: here it is a presenter, in the released shape it is the database core. A released call is checked one
     * collaborator at a time and refused by name when one is not what its place needs.
     *
     * @param ABJ404_Solution_ViewReadServiceInterface $viewRead
     * @param ABJ404_Solution_LogsRepositoryInterface $logsRepo The released shape's redirects repository, which is not read.
     * @param ABJ404_Solution_StatsRepositoryInterface $statsRepo The released shape's logs repository.
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore The released shape's stats repository.
     * @param ABJ404_Solution_RestApiResponsePresenter|ABJ404_Solution_DatabaseQueryInterface $presenter The released shape's database core.
     * @param mixed ...$releasedTail The released shape's plugin logic (not read) and presenter; empty from the current shape.
     * @throws InvalidArgumentException When a released-shape collaborator is not what its place needs.
     */
    public function __construct($viewRead, $logsRepo, $statsRepo, $dbCore, $presenter, ...$releasedTail) {
        $this->viewRead = $viewRead;
        if ($presenter instanceof ABJ404_Solution_RestApiResponsePresenter) {
            $this->logsRepo = $logsRepo;
            $this->statsRepo = $statsRepo;
            $this->dbCore = $dbCore;
            $this->presenter = $presenter;
            return;
        }

        $releasedPresenter = $releasedTail[1] ?? null;
        if (!$statsRepo instanceof ABJ404_Solution_LogsRepositoryInterface
                || !$dbCore instanceof ABJ404_Solution_StatsRepositoryInterface
                || !$presenter instanceof ABJ404_Solution_DatabaseQueryInterface
                || !$releasedPresenter instanceof ABJ404_Solution_RestApiResponsePresenter) {
            throw new InvalidArgumentException(
                'RestApiReadService needs a RestApiResponsePresenter as its fifth argument, or the previous release\'s '
                . 'seven arguments (view reads, redirects repository, logs repository, stats repository, database core, '
                . 'plugin logic, presenter).'
            );
        }
        $this->logsRepo = $statsRepo;
        $this->statsRepo = $dbCore;
        $this->dbCore = $presenter;
        $this->presenter = $releasedPresenter;
    }

    /**
     * @param array{page: int, per_page: int, status_filter: string, filter_text: string} $input
     * @return \WP_REST_Response
     */
    public function redirects(array $input): \WP_REST_Response {
        $tableOptions = array(
            'orderby' => 'url',
            'order'   => 'ASC',
            'paged'   => $input['page'],
            'perpage' => $input['per_page'],
            'filter'  => $input['status_filter'],
            'logsid'  => 0,
            'sub'     => 'abj404_redirects',
        );

        $rows = $this->viewRead->getRedirectsForView('abj404_redirects', $tableOptions);
        $total = $this->viewRead->getRedirectsForViewCount('abj404_redirects', $tableOptions);

        return $this->presenter->paginated(is_array($rows) ? $rows : array(), intval($total), $input['page'], $input['per_page']);
    }

    /**
     * @param array{page: int, per_page: int} $input
     * @return \WP_REST_Response
     */
    public function captured(array $input): \WP_REST_Response {
        $types = array(ABJ404_STATUS_CAPTURED, ABJ404_STATUS_IGNORED, ABJ404_STATUS_LATER);
        $total = $this->viewRead->getRecordCount($types, 0);

        $redirectsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $statusIn = implode(', ', array_map('absint', $types));
        $limitStart = ($input['page'] - 1) * $input['per_page'];

        $queryResult = $this->dbCore->queryAndGetResults(
            "SELECT id, url, status, type, final_dest, code, timestamp, disabled
             FROM `{$redirectsTable}`
             WHERE status IN ({$statusIn}) AND disabled = 0
             ORDER BY url ASC, id ASC
             LIMIT %d, %d",
            ['query_params' => [$limitStart, $input['per_page']]]
        );
        $rows = is_array($queryResult['rows'] ?? null) ? $queryResult['rows'] : array();

        return $this->presenter->paginated($rows, intval($total), $input['page'], $input['per_page']);
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public function stats() {
        try {
            $snapshot = $this->statsRepo->getStatsDashboardSnapshot(true);
            $data = is_array($snapshot['data']) ? $snapshot['data'] : array();
            if ($data === array()) { return $this->presenter->statsPending($snapshot); }
            return $this->presenter->stats($data);
        } catch (\Throwable $e) {
            return $this->presenter->statsError($e);
        }
    }

    /**
     * @param array{page: int, per_page: int} $input
     * @return \WP_REST_Response|\WP_Error
     */
    public function logs(array $input) {
        $tableOptions = array(
            'orderby' => 'timestamp',
            'order'   => 'DESC',
            'paged'   => $input['page'],
            'perpage' => $input['per_page'],
            'logsid'  => 0,
            'filter'  => '',
            '_abj404_throw_on_view_query_error' => 1,
        );

        try {
            $rows = $this->logsRepo->getLogRecords($tableOptions);
            $total = $this->viewRead->getLogsCount(0, $tableOptions);
        } catch (ABJ404_Solution_ViewQueryFailureException $failure) {
            return new \WP_Error('logs_read_failed', $failure->getMessage(), array(
                'status' => 500,
                'diagnostics' => $failure->getDiagnostics(),
            ));
        }

        return $this->presenter->paginated(is_array($rows) ? $rows : array(), intval($total), $input['page'], $input['per_page']);
    }

    /**
     * What a visit to the address would get, as the front end would answer it ({@see ABJ404_Solution_RedirectForecast}).
     *
     * @param array{url: string} $input
     * @return \WP_REST_Response
     */
    public function testRedirect(array $input): \WP_REST_Response {
        // Asked before the forecast is built: nothing of it may load in a request that holds the released presenter.
        if ($this->holdsTheReleasedPresenter()) {
            return $this->pluginUpdatedRefusal();
        }
        $forecast = ABJ404_Solution_ServiceLocator::get('redirect_forecast');
        if (!$forecast->canAnswerInThisRequest()) {
            return $this->pluginUpdatedRefusal();
        }

        // abj404-update-window-unreachable: holdsTheReleasedPresenter() above returned before this line for a presenter without it
        return $this->presenter->testForecast($input['url'], $forecast->forUrl($input['url']));
    }

    /**
     * Whether this request's REST controller built its response presenter before the update swapped the files: the released
     * presenter has no testForecast(), and the current read service is built around it in the released controller's seven
     * argument shape. Delete with 4.4.2 update support.
     *
     * @return bool
     */
    private function holdsTheReleasedPresenter(): bool {
        return !(new ReflectionClass($this->presenter))->hasMethod('testForecast');
    }

    /**
     * The answer to a tester request that cannot be served until the next one: the plugin was updated while this
     * request was running. Machine-readable and untranslated on purpose, like the stats snapshot that is unavailable.
     * Delete with 4.4.2 update support.
     *
     * @return \WP_REST_Response
     */
    private function pluginUpdatedRefusal(): \WP_REST_Response {
        return new \WP_REST_Response(array('state' => 'unavailable', 'reason' => 'plugin_updated'), 503);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RestApiReadService::class);
}
