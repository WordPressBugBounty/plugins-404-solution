<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * REST API route adapter for the abj404/v1 namespace.
 *
 * Registers routes and delegates request parsing, mutations, reads, and
 * response shaping to focused collaborators.
 */
class ABJ404_Solution_RestApiController {

    const ROUTE_NAMESPACE = ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE;

    /** @var ABJ404_Solution_RestApiRequestParser */
    private $requestParser;

    /** @var ABJ404_Solution_RestApiReadService */
    private $readService;

    /** @var ABJ404_Solution_RestApiRedirectMutationService */
    private $mutationService;

    /**
     * @param ABJ404_Solution_DataAccess|ABJ404_Solution_PluginLogic $daoOrLogic Legacy: DataAccess + PluginLogic. New: just PluginLogic.
     * @param ABJ404_Solution_PluginLogic|null $logic
     * @param ABJ404_Solution_StatsRepositoryInterface|null $statsRepository
     */
    public function __construct($daoOrLogic, $logic = null, $statsRepository = null) {
        $presenter = new ABJ404_Solution_RestApiResponsePresenter();
        $this->requestParser = new ABJ404_Solution_RestApiRequestParser();

        if ($logic !== null && $daoOrLogic instanceof ABJ404_Solution_DataAccess) {
            $dao = $daoOrLogic;
            $viewRead = $dao->getViewReadService();
            $redirectsRepo = $dao->getRedirectsRepo();
            $logsRepo = $dao->getLogsRepo();
            $statsRepo = $this->resolveStatsRepository($statsRepository, $dao);
            $dbCore = $dao->getDbCore();
        } else {
            $fallbackDao = ABJ404_Solution_ServiceLocator::get('data_access');
            $viewReadService = ABJ404_Solution_ServiceLocator::get('view_read_service');
            $viewRead = $viewReadService instanceof ABJ404_Solution_ViewReadServiceInterface ? $viewReadService : $fallbackDao->getViewReadService();
            $redirectsService = ABJ404_Solution_ServiceLocator::get('redirects_repository');
            $redirectsRepo = $redirectsService instanceof ABJ404_Solution_RedirectsRepositoryInterface ? $redirectsService : $fallbackDao->getRedirectsRepo();
            $logsService = ABJ404_Solution_ServiceLocator::get('logs_repository');
            $logsRepo = $logsService instanceof ABJ404_Solution_LogsRepositoryInterface ? $logsService : $fallbackDao->getLogsRepo();
            $statsRepo = $this->resolveStatsRepository($statsRepository, null);
            $dbCoreService = ABJ404_Solution_ServiceLocator::get('db_core');
            $dbCore = $dbCoreService instanceof ABJ404_Solution_DatabaseQueryInterface ? $dbCoreService : $fallbackDao->getDbCore();
        }

        $this->readService = new ABJ404_Solution_RestApiReadService(
            $viewRead,
            $logsRepo,
            $statsRepo,
            $dbCore,
            $presenter
        );
        $this->mutationService = new ABJ404_Solution_RestApiRedirectMutationService(
            $redirectsRepo,
            $presenter
        );
    }

    /**
     * @param ABJ404_Solution_StatsRepositoryInterface|null $provided
     * @param mixed $legacyDao
     * @return ABJ404_Solution_StatsRepositoryInterface
     */
    private function resolveStatsRepository($provided, $legacyDao): ABJ404_Solution_StatsRepositoryInterface {
        if ($provided instanceof ABJ404_Solution_StatsRepositoryInterface) {
            return $provided;
        }

        $service = class_exists('ABJ404_Solution_ServiceContainer')
            ? ABJ404_Solution_ServiceContainer::safeGet('stats_repository')
            : null;
        if ($service instanceof ABJ404_Solution_StatsRepositoryInterface) {
            return $service;
        }

        return ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__);
    }

    /** @return void */
    public function register() {
        ABJ404_Solution_GuardedHooks::addAction('rest_api_init', array($this, 'registerRoutes'));
        ABJ404_Solution_GuardedHooks::addFilter('rest_index_data', array($this, 'hideNamespaceFromIndex'));
    }

    /**
     * Remove this plugin's namespace from the publicly-enumerable namespace list.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function hideNamespaceFromIndex($data) {
        if (is_array($data) && isset($data['namespaces']) && is_array($data['namespaces'])) {
            $data['namespaces'] = array_values(
                array_filter($data['namespaces'], function ($ns) {
                    return $ns !== self::ROUTE_NAMESPACE;
                })
            );
        }
        return $data;
    }

    /**
     * A route callback as WordPress is given it (ABJ404_Solution_GuardedHooks): a [this controller, method name] pair.
     *
     * @return array{ABJ404_Solution_GuardedCallback, 'run'}
     */
    private static function guarded(callable $callback, string $route): array {
        return ABJ404_Solution_GuardedHooks::errorReturning($callback, 'REST ' . $route);
    }

    /** @return void */
    public function registerRoutes() {
        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/redirects', array(
            array(
                'methods'             => 'GET',
                'callback'            => self::guarded(array($this, 'getRedirects'), '/redirects'),
                'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/redirects'),
                'args'                => array(
                    'page'     => array('type' => 'integer', 'default' => 1, 'minimum' => 1),
                    'per_page' => array('type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100),
                    'status'   => array('type' => 'string', 'default' => ''),
                    'filter'   => array('type' => 'string', 'default' => ''),
                ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => self::guarded(array($this, 'createRedirect'), '/redirects'),
                'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/redirects'),
                'args'                => array(
                    'from'  => array('type' => 'string', 'required' => true),
                    'to'    => array('type' => 'string', 'required' => true),
                    'code'  => array('type' => 'integer', 'default' => 301),
                    'regex' => array('type' => 'boolean', 'default' => false),
                ),
            ),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/redirects/(?P<id>\d+)', array(
            array(
                'methods'             => 'PUT',
                'callback'            => self::guarded(array($this, 'updateRedirect'), '/redirects/{id}'),
                'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/redirects/{id}'),
                'args'                => array(
                    'id'    => array('type' => 'integer', 'required' => true),
                    'from'  => array('type' => 'string'),
                    'to'    => array('type' => 'string'),
                    'code'  => array('type' => 'integer'),
                    'regex' => array('type' => 'boolean'),
                ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => self::guarded(array($this, 'deleteRedirect'), '/redirects/{id}'),
                'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/redirects/{id}'),
                'args'                => array(
                    'id' => array('type' => 'integer', 'required' => true),
                ),
            ),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/captured', array(
            'methods'             => 'GET',
            'callback'            => self::guarded(array($this, 'getCaptured'), '/captured'),
            'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/captured'),
            'args'                => array(
                'page'     => array('type' => 'integer', 'default' => 1, 'minimum' => 1),
                'per_page' => array('type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100),
            ),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/captured/(?P<id>\d+)/redirect', array(
            'methods'             => 'POST',
            'callback'            => self::guarded(array($this, 'createRedirectFromCaptured'), '/captured/{id}/redirect'),
            'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/captured/{id}/redirect'),
            'args'                => array(
                'id'   => array('type' => 'integer', 'required' => true),
                'to'   => array('type' => 'string', 'required' => true),
                'code' => array('type' => 'integer', 'default' => 301),
            ),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/stats', array(
            'methods'             => 'GET',
            'callback'            => self::guarded(array($this, 'getStats'), '/stats'),
            'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/stats'),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/logs', array(
            'methods'             => 'GET',
            'callback'            => self::guarded(array($this, 'getLogs'), '/logs'),
            'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/logs'),
            'args'                => array(
                'page'     => array('type' => 'integer', 'default' => 1, 'minimum' => 1),
                'per_page' => array('type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100),
            ),
        ));

        register_rest_route(ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE, '/test', array(
            'methods'             => 'POST',
            'callback'            => self::guarded(array($this, 'testRedirect'), '/test'),
            'permission_callback' => self::guarded(array($this, 'permissionCheck'), '/test'),
            'args'                => array(
                'url' => array('type' => 'string', 'required' => true),
            ),
        ));
    }

    /**
     * @param \WP_REST_Request $request
     * @return bool
     */
    public function permissionCheck($request) {
        return ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin();
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function getRedirects($request) {
        $input = $this->requestParser->redirectsList($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->readService->redirects($input);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function createRedirect($request) {
        $input = $this->requestParser->createRedirect($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->mutationService->create($input);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function updateRedirect($request) {
        $input = $this->requestParser->updateRedirect($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->mutationService->update($input);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function deleteRedirect($request) {
        $input = $this->requestParser->redirectId($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->mutationService->trash($input);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function getCaptured($request) {
        return $this->readService->captured($this->requestParser->pagination($request));
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function createRedirectFromCaptured($request) {
        $input = $this->requestParser->capturedRedirect($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->mutationService->promoteCaptured($input);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function getStats($request) {
        return $this->readService->stats();
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function getLogs($request) {
        return $this->readService->logs($this->requestParser->pagination($request));
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function testRedirect($request) {
        $input = $this->requestParser->testRedirect($request);
        if ($input instanceof \WP_Error) {
            return $input;
        }

        return $this->readService->testRedirect($input);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RestApiController::class);
}
