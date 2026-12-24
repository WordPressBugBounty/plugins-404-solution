<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Immutable dependency bundle passed to
 * {@see ABJ404_Solution_PluginLogicAdminActions::__construct()}.
 *
 * Replaces a 10-positional-parameter constructor (audit source
 * design-audit-2026-05-29.md, criterion 220 Interface Size), matching the
 * RedirectSpec precedent from the same audit (queue task c738).
 *
 * Parameters are deliberately untyped: PluginLogic's constructor resolves
 * the collaborators by two different paths depending on whether $dao is the
 * production ABJ404_Solution_DataAccess or a subclass test double (see
 * PluginLogic::__construct() if/else around the dao type check). Adding
 * interface type hints here would break the subclass-double path because
 * ABJ404_Solution_DataAccess does not implement the repository interfaces
 * (post-i266/i775/i758: typed surfaces are obtained via $dao->getLogsRepo(),
 * $dao->getContentRepo(), etc.; the DataAccess facade itself no longer
 * carries those pass-throughs). Its subclass doubles wear $dao as each
 * repo without implementing those interfaces. The @var docblocks document
 * the resolved-type intent for static analysis.
 */
final class ABJ404_Solution_AdminActionsDependencies {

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
    /** @var ABJ404_Solution_DatabaseCoreInterface&ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;
    /** @var ABJ404_Solution_DataAccess */
    private $dao;
    /** @var ABJ404_Solution_PluginLogicUrlNormalization */
    private $urlNormalization;
    /** @var ABJ404_Solution_PluginLogic */
    private $pluginLogic;
    /** @var ABJ404_Solution_PluginUpdateMetadataRepository|null */
    private $pluginUpdateRepo;

    /**
     * @param ABJ404_Solution_Functions $f
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepo
     * @param ABJ404_Solution_ViewReadServiceInterface $viewRead
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepo
     * @param ABJ404_Solution_DatabaseCoreInterface&ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param ABJ404_Solution_DataAccess $dao
     * @param ABJ404_Solution_PluginLogicUrlNormalization $urlNormalization
     * @param ABJ404_Solution_PluginLogic $pluginLogic
     * @param ABJ404_Solution_PluginUpdateMetadataRepository|null $pluginUpdateRepo
     */
    public function __construct(
        $f,
        $logger,
        $redirectsRepo,
        $viewRead,
        $contentRepo,
        $dbCore,
        $dao,
        $urlNormalization,
        $pluginLogic,
        $pluginUpdateRepo = null
    ) {
        $this->f = $f;
        $this->logger = $logger;
        $this->redirectsRepo = $redirectsRepo;
        $this->viewRead = $viewRead;
        $this->contentRepo = $contentRepo;
        $this->dbCore = $dbCore;
        $this->dao = $dao;
        $this->urlNormalization = $urlNormalization;
        $this->pluginLogic = $pluginLogic;
        $this->pluginUpdateRepo = $pluginUpdateRepo;
    }

    /** @return ABJ404_Solution_Functions */
    public function getFunctions() { return $this->f; }

    /** @return ABJ404_Solution_Logging */
    public function getLogger() { return $this->logger; }

    /** @return ABJ404_Solution_RedirectsRepositoryInterface */
    public function getRedirectsRepo() { return $this->redirectsRepo; }

    /** @return ABJ404_Solution_ViewReadServiceInterface */
    public function getViewRead() { return $this->viewRead; }

    /** @return ABJ404_Solution_ContentRepositoryInterface */
    public function getContentRepo() { return $this->contentRepo; }

    /** @return ABJ404_Solution_DatabaseCoreInterface */
    public function getDbCore() { return $this->dbCore; }

    /** @return ABJ404_Solution_DatabaseQueryInterface */
    public function getDbQuery() { return $this->dbCore; }

    /** @return ABJ404_Solution_DataAccess */
    public function getDao() { return $this->dao; }

    /** @return ABJ404_Solution_PluginLogicUrlNormalization */
    public function getUrlNormalization() { return $this->urlNormalization; }

    /** @return ABJ404_Solution_PluginLogic */
    public function getPluginLogic() { return $this->pluginLogic; }

    /**
     * Lazily resolves the repository when the bundle was constructed without
     * one (legacy DI sites that don't yet pass it). Production paths register
     * the service in bootstrap.php so the lookup hits the container.
     *
     * @return ABJ404_Solution_PluginUpdateMetadataRepository
     */
    public function getPluginUpdateRepo() {
        if ($this->pluginUpdateRepo === null) {
            $resolved = ABJ404_Solution_ServiceLocator::get('plugin_update_metadata_repository');
            /** @var ABJ404_Solution_PluginUpdateMetadataRepository $resolved */
            $this->pluginUpdateRepo = $resolved;
        }
        return $this->pluginUpdateRepo;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminActionsDependencies::class);
}
