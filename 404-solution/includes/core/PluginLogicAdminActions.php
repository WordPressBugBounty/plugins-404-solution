<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Admin action dispatcher + thin facade.
 *
 * Two roles:
 *
 *   1. Action-name -> handler-class registry. handlePluginAction() routes
 *      POST verbs (addRedirect, updateOptions, emptyRedirectTrash, bulk*, ...)
 *      to the matching class in includes/admin/actions/, centralizing the
 *      nonce + is_admin() guard so it cannot be forgotten when a new action
 *      is added.
 *
 *   2. Backward-compatible facade for non-dispatcher entry points
 *      (link-style $_GET actions called from View.php, plus methods kept for
 *      tests that already pin the existing API). Each facade method here is
 *      a one-line delegator to the real implementation in
 *      includes/admin/actions/*Handler.php; this class does not hold the
 *      action logic itself.
 *
 * Per-action implementations live in:
 *   - TrashLinkActionHandler   (link-style $_GET['trash'])
 *   - EditRedirectHandler      (POST editRedirect, plus updateRedirectData)
 *   - AddRedirectHandler       (POST addRedirect)
 *   - BulkActionHandler        (POST bulk*)
 *   - RedirectFormResolver     (shared form parsing + regex auto-promote)
 *   - UpdateOptionsHandler, EmptyRedirectTrashHandler, EmptyCapturedTrashHandler,
 *     PurgeRedirectsHandler, RunMaintenanceHandler, RebuildNgramCacheHandler,
 *     ClearSpellingCacheHandler, SaveGscSettingsHandler, ImportFromPluginHandler,
 *     UndoRegexAutoPromoteHandler
 *
 * Standalone class extracted from PluginLogicTrait_AdminActions.
 */
class ABJ404_Solution_PluginLogicAdminActions {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepo;

    /** @var ABJ404_Solution_ViewReadServiceInterface */
    private $viewRead;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepo;

    /** @var ABJ404_Solution_DatabaseCoreInterface */
    private $dbCore;

    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbQuery;

    /** @var ABJ404_Solution_DataAccess */
    private $dao;

    /** @var ABJ404_Solution_PluginLogicUrlNormalization */
    private $urlNormalization;

    /** @var ABJ404_Solution_PluginLogic */
    private $pluginLogic;

    /** @var ABJ404_Solution_AdminActionsDependencies */
    private $deps;

    /** @var ABJ404_Solution_RedirectFormResolver|null lazy. */
    private $formResolver;

    /** @var ABJ404_Solution_TrashLinkActionHandler|null lazy. */
    private $trashLinkHandler;

    /** @var ABJ404_Solution_EditRedirectHandler|null lazy. */
    private $editRedirectHandler;

    /** @var ABJ404_Solution_AddRedirectHandler|null lazy. */
    private $addRedirectHandler;

    /** @var ABJ404_Solution_BulkActionHandler|null lazy. */
    private $bulkActionHandler;

    /** @var ABJ404_Solution_DeleteRedirectActionHandler|null lazy. */
    private $deleteRedirectHandler;

    /** @var ABJ404_Solution_StatusLinkActionHandler|null lazy. */
    private $statusLinkHandler;

    /** @var ABJ404_Solution_TrashEmptier|null lazy. */
    private $trashEmptier;

    /** @var ABJ404_Solution_LegacyImportActionHandler|null lazy. */
    private $legacyImportActionHandler;

    /** @var ABJ404_Solution_PerPageOptionUpdater|null lazy. */
    private $perPageOptionUpdater;

    /** @var ABJ404_Solution_AdminActionRegistry|null lazy. */
    private $actionRegistry;

    /**
     * Construct with a single typed dependency bundle. Replaces a
     * 10-positional-parameter signature (audit source design-audit-2026-05-29.md,
     * criterion 220 Interface Size). Internal field layout is unchanged; only
     * the constructor interface narrows.
     *
     * @param ABJ404_Solution_AdminActionsDependencies $deps
     */
    function __construct(ABJ404_Solution_AdminActionsDependencies $deps) {
        $this->f = $deps->getFunctions();
        $this->logger = $deps->getLogger();
        $this->redirectsRepo = $deps->getRedirectsRepo();
        $this->viewRead = $deps->getViewRead();
        $this->contentRepo = $deps->getContentRepo();
        $this->dbCore = $deps->getDbCore();
        $this->dbQuery = $deps->getDbQuery();
        $this->dao = $deps->getDao();
        $this->urlNormalization = $deps->getUrlNormalization();
        $this->pluginLogic = $deps->getPluginLogic();
        $this->deps = $deps;
    }

    /**
     * Accessors used by ABJ404_Solution_AdminActionHandlerInterface implementations
     * under includes/admin/actions/. The dispatcher passes $this to each handler
     * (constructor injection) so handlers can reach shared collaborators without
     * each handler getting its own 10-argument constructor.
     *
     * @return ABJ404_Solution_Functions
     */
    public function getFunctions() {
        return $this->f;
    }

    /** @return ABJ404_Solution_Logging */
    public function getLogger() {
        return $this->logger;
    }

    /** @return ABJ404_Solution_RedirectsRepositoryInterface */
    public function getRedirectsRepo() {
        return $this->redirectsRepo;
    }

    /** @return ABJ404_Solution_ContentRepositoryInterface */
    public function getContentRepo() {
        return $this->contentRepo;
    }

    /** @return ABJ404_Solution_ViewReadServiceInterface */
    public function getViewRead() {
        return $this->viewRead;
    }

    /** @return ABJ404_Solution_DatabaseCoreInterface */
    public function getDbCore() {
        return $this->dbCore;
    }

    /** @return ABJ404_Solution_DatabaseQueryInterface */
    public function getDbQuery() {
        return $this->dbQuery;
    }

    /** @return ABJ404_Solution_DataAccess */
    public function getDao() {
        return $this->dao;
    }

    /** @return ABJ404_Solution_PluginLogicUrlNormalization */
    public function getUrlNormalization() {
        return $this->urlNormalization;
    }

    /** @return ABJ404_Solution_PluginLogic */
    public function getPluginLogic() {
        return $this->pluginLogic;
    }

    /** @return ABJ404_Solution_AdminActionsDependencies */
    public function getDependencies() {
        return $this->deps;
    }

    /**
     * Shared by Add and Edit redirect handlers. Lazy so construction stays
     * cheap when admin actions never fire on this request.
     *
     * @return ABJ404_Solution_RedirectFormResolver
     */
    public function redirectFormResolver(): ABJ404_Solution_RedirectFormResolver {
        if ($this->formResolver === null) {
            $this->formResolver = new ABJ404_Solution_RedirectFormResolver(
                $this->f, $this->logger, $this->urlNormalization
            );
        }
        return $this->formResolver;
    }

    /**
     * Verify a nonce for admin-link actions, without depending on the browser's Referer header.
     * Public so handlers under includes/admin/actions/ that respond to GET-link
     * actions (TrashLinkActionHandler, EditRedirectHandler) can reuse the
     * same nonce primitive used by the legacy methods on this class.
     *
     * @param string $action Nonce action string used in wp_nonce_url()
     * @param string $queryArg Nonce query arg name (default '_wpnonce')
     * @return bool
     */
    public function verifyLinkNonce($action, $queryArg = '_wpnonce') {
        return ABJ404_Solution_AdminActionNonce::verifiedLinkPost((string)$action, (string)$queryArg) !== null;
    }

    /** Do the passed in action and return the associated message.
     *
     * Dispatches to a handler in includes/admin/actions/ via the registry above.
     * Guard admin access and verify each handler's declared nonce. Add Redirect verifies
     * its own form so it can show a recovery notice on failure. Unknown actions return
     * the pre-populated display-this-message.
     *
     * @param string $action
     * @param string $sub
     * @return string
     */
    function handlePluginAction($action, &$sub) {
        $message = ABJ404_Solution_AdminActionNonce::postedMessage();

        $handler = $this->adminActionRegistry()->resolve((string)$action);
        if ($handler === null) {
            return $message;
        }

        if ($handler instanceof ABJ404_Solution_AddRedirectHandler) {
            return is_admin() ? $handler->handle((string)$action, $sub) : $message;
        }

        $post = ABJ404_Solution_AdminActionNonce::verifiedHandlerPost($handler);
        if ($post === null || !is_admin()) {
            $this->logger->debugMessage("Unexpected result. How did we get here? is_admin: " .
                    is_admin() . ", Action: " . $action . ", Sub: " . $sub);
            return $message;
        }

        return $handler->handle((string)$action, $sub, $post);
    }

    /**
     * The settings save's debug-file deletion, run directly: the AJAX gate already verified the nonce and the
     * capability of the request that asks for it. Only a 4.4.3 settings save calls it; delete with 4.4.3 update support.
     *
     * @return string Human-readable result message.
     */
    public function deleteDebugFile(): string {
        // abj404-update-window-unreachable: only a 4.4.3 settings save calls this method, and that request holds a 4.4.3 UpdateOptionsHandler, which has deleteDebugFile()
        return (new ABJ404_Solution_UpdateOptionsHandler($this))->deleteDebugFile();
    }

    /**
     * Backward-compatible facade for the trash link action. The real
     * implementation lives in ABJ404_Solution_TrashLinkActionHandler.
     *
     * The legacy misspelling (hanldeTrashAction) is preserved as an alias
     * so existing call sites (View.php) and test stubs do not break; new
     * code should call handleTrashAction().
     *
     * @return string
     */
    function handleTrashAction() {
        if ($this->trashLinkHandler === null) {
            $this->trashLinkHandler = new ABJ404_Solution_TrashLinkActionHandler($this);
        }
        return $this->trashLinkHandler->handle();
    }

    /** @return string Legacy misspelled alias. Use handleTrashAction(). */
    function hanldeTrashAction() {
        return $this->handleTrashAction();
    }

    /** @return void */
    function handleActionChangeItemsPerRow(): void {
        $this->legacyImportActionHandler()->handleActionChangeItemsPerRow();
    }

    /** @return void */
    function handleActionExport(): void {
        $this->legacyImportActionHandler()->handleActionExport();
    }

    /** @return string|null */
    function handleActionImportFile() {
        return $this->legacyImportActionHandler()->handleActionImportFile();
    }

    /** @return void */
    function updatePerPageOption(int $rows): void {
        if ($this->perPageOptionUpdater === null) {
            $this->perPageOptionUpdater = new ABJ404_Solution_PerPageOptionUpdater();
        }
        $this->perPageOptionUpdater->update($rows);
    }

    /**
     * @return string
     */
    function handleActionImportRedirects() {
        return $this->legacyImportActionHandler()->handleActionImportRedirects();
    }

    /** Delete redirects.
     * @return string
     */
    function handleDeleteAction() {
        if ($this->deleteRedirectHandler === null) {
            $this->deleteRedirectHandler = new ABJ404_Solution_DeleteRedirectActionHandler($this);
        }
        return $this->deleteRedirectHandler->handle();
    }

    /** @return string */
    function handleIgnoreAction() {
        return $this->statusLinkActionHandler()->handleIgnoreAction();
    }

    /** @return string */
    function handleLaterAction() {
        return $this->statusLinkActionHandler()->handleLaterAction();
    }

    /** Edit redirect data.
     * Facade: real implementation lives in ABJ404_Solution_EditRedirectHandler.
     *
     * @param string $sub
     * @param string $action
     * @return string
     */
    function handleActionEdit(&$sub, &$action) {
        if ($this->editRedirectHandler === null) {
            $this->editRedirectHandler = new ABJ404_Solution_EditRedirectHandler(
                $this, $this->redirectFormResolver()
            );
        }
        return $this->editRedirectHandler->handle($sub, $action);
    }

    /**
     * Facade: real implementation lives in ABJ404_Solution_BulkActionHandler.
     *
     * @param string $action
     * @param array<int, int> $ids
     * @return string
     */
    function doBulkAction(string $action, array $ids): string {
        if ($this->bulkActionHandler === null) {
            $this->bulkActionHandler = new ABJ404_Solution_BulkActionHandler($this);
        }
        return $this->bulkActionHandler->doBulkAction($action, $ids);
    }

    /**
     * @param string $sub
     * @return array{deleted: int, complete: bool, error: string} See ABJ404_Solution_TrashEmptier::emptyTrash().
     */
    function doEmptyTrash(string $sub): array {
        if ($this->trashEmptier === null) {
            $this->trashEmptier = new ABJ404_Solution_TrashEmptier($this->dbQuery, $this->viewRead, $this->logger, $this->redirectsRepo);
        }
        return $this->trashEmptier->emptyTrash($sub);
    }

    /**
     * Facade: real implementation lives in ABJ404_Solution_EditRedirectHandler.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return string
     */
    function updateRedirectData(RequestSource $post) {
        if ($this->editRedirectHandler === null) {
            $this->editRedirectHandler = new ABJ404_Solution_EditRedirectHandler(
                $this, $this->redirectFormResolver()
            );
        }
        return $this->editRedirectHandler->updateRedirectData($post);
    }

    /**
     * Facade: real implementation lives in ABJ404_Solution_RedirectFormResolver.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return array<string, mixed>
     */
    function getRedirectTypeAndDest(RequestSource $post): array {
        return $this->redirectFormResolver()->getRedirectTypeAndDest($post);
    }

    /**
     * Facade: real implementation lives in ABJ404_Solution_AddRedirectHandler.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return string
     */
    function addAdminRedirect(RequestSource $post) {
        if ($this->addRedirectHandler === null) {
            $this->addRedirectHandler = new ABJ404_Solution_AddRedirectHandler(
                $this, $this->redirectFormResolver()
            );
        }
        return $this->addRedirectHandler->addAdminRedirect($post);
    }

    /**
     * @return string Human-readable result message.
     */
    function handleActionUndoRegexAutoPromote() {
        return $this->legacyImportActionHandler()->handleActionUndoRegexAutoPromote();
    }

    /**
     * Optional because 4.4.2's import handler passes nothing; the legacy handler then verifies the request itself.
     *
     * @return string Human-readable result message.
     */
    public function handleActionImportFromPlugin(?RequestSource $post = null): string {
        return $this->legacyImportActionHandler()->handleActionImportFromPlugin($post);
    }

    /** @return ABJ404_Solution_StatusLinkActionHandler */
    private function statusLinkActionHandler(): ABJ404_Solution_StatusLinkActionHandler {
        if ($this->statusLinkHandler === null) {
            $this->statusLinkHandler = new ABJ404_Solution_StatusLinkActionHandler($this);
        }
        return $this->statusLinkHandler;
    }

    /** @return ABJ404_Solution_LegacyImportActionHandler */
    private function legacyImportActionHandler(): ABJ404_Solution_LegacyImportActionHandler {
        if ($this->legacyImportActionHandler === null) {
            $this->legacyImportActionHandler = new ABJ404_Solution_LegacyImportActionHandler($this);
        }
        return $this->legacyImportActionHandler;
    }

    /** @return ABJ404_Solution_AdminActionRegistry */
    private function adminActionRegistry(): ABJ404_Solution_AdminActionRegistry {
        if ($this->actionRegistry === null) {
            $this->actionRegistry = new ABJ404_Solution_AdminActionRegistry($this);
        }
        return $this->actionRegistry;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginLogicAdminActions::class);
}
