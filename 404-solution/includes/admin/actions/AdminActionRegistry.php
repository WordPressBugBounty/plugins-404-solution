<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves admin action names to handler instances.
 *
 * Exact action names are checked before prefix handlers so broad operations
 * like "bulk*" cannot shadow a specific registered action.
 */
class ABJ404_Solution_AdminActionRegistry {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    /**
     * @param string $action
     * @return ABJ404_Solution_AdminActionHandlerInterface|null
     */
    public function resolve(string $action) {
        $exact = $this->actionHandlerMap();
        if (isset($exact[$action])) {
            return $this->instantiateHandler($exact[$action]);
        }
        foreach ($this->actionHandlerPrefixMap() as $prefix => $cls) {
            if ($action !== '' && strpos($action, $prefix) === 0) {
                return $this->instantiateHandler($cls);
            }
        }
        return null;
    }

    /**
     * @return array<string, class-string<ABJ404_Solution_AdminActionHandlerInterface>>
     */
    private function actionHandlerMap(): array {
        return array(
            'updateOptions'        => 'ABJ404_Solution_UpdateOptionsHandler',
            'addRedirect'          => 'ABJ404_Solution_AddRedirectHandler',
            'emptyRedirectTrash'   => 'ABJ404_Solution_EmptyRedirectTrashHandler',
            'emptyCapturedTrash'   => 'ABJ404_Solution_EmptyCapturedTrashHandler',
            'purgeRedirects'       => 'ABJ404_Solution_PurgeRedirectsHandler',
            'runMaintenance'       => 'ABJ404_Solution_RunMaintenanceHandler',
            'rebuildNgramCache'    => 'ABJ404_Solution_RebuildNgramCacheHandler',
            'clearSpellingCache'   => 'ABJ404_Solution_ClearSpellingCacheHandler',
            'saveGscSettings'      => 'ABJ404_Solution_SaveGscSettingsHandler',
            'importFromPlugin'     => 'ABJ404_Solution_ImportFromPluginHandler',
            'undoRegexAutoPromote' => 'ABJ404_Solution_UndoRegexAutoPromoteHandler',
        );
    }

    /**
     * @return array<string, class-string<ABJ404_Solution_AdminActionHandlerInterface>>
     */
    private function actionHandlerPrefixMap(): array {
        return array(
            'bulk' => 'ABJ404_Solution_BulkActionHandler',
        );
    }

    /**
     * @param class-string<ABJ404_Solution_AdminActionHandlerInterface> $cls
     * @return ABJ404_Solution_AdminActionHandlerInterface
     */
    private function instantiateHandler(string $cls): ABJ404_Solution_AdminActionHandlerInterface {
        $reflect = new ReflectionClass($cls);
        $ctor = $reflect->getConstructor();
        if ($ctor === null || $ctor->getNumberOfParameters() === 0) {
            $instance = $reflect->newInstance();
        } else {
            $instance = $reflect->newInstance($this->parent);
        }
        if (!$instance instanceof ABJ404_Solution_AdminActionHandlerInterface) {
            throw new RuntimeException('Handler class ' . esc_html($cls) . ' does not implement AdminActionHandlerInterface.');
        }
        return $instance;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminActionRegistry::class);
}
