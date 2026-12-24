<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The redirects repository for a caller that asks what a visit would get without being one: every read
 * is the real repository's read, every write does nothing and reports what a write that stored nothing reports.
 *
 * The visit's walk writes through its repository (it files an automatic redirect, captures the missing
 * address, deletes a rule whose destination is gone). The forecast ({@see ABJ404_Solution_RedirectForecast})
 * walks the same steps over this class, so a step that would write cannot, whatever it is added to later.
 *
 * It wraps a real repository instead of extending one: a subclass inherits the real repository's own
 * collaborators (it builds the lookup service of the Core layer), and the layer rules count every inherited
 * dependency as the subclass's own. {@see ReadOnlyRedirectsRepositoryTest} lists every public method of the real
 * class as a read, a write or the process-local regex cache, fails when one is added without being classified,
 * and shows each write leaving the stored rows as they were and each read answering what the real one answers.
 *
 * The regex cache's static accessors are not stored data (the cache lives in this process for the length of the
 * request) and are not part of this class: they stay on the real repository's class.
 */
class ABJ404_Solution_ReadOnlyRedirectsRepository implements ABJ404_Solution_RedirectsRepositoryInterface {

    /** @var ABJ404_Solution_RedirectsRepository The repository every read is answered by. */
    private $reads;

    /**
     * @param ABJ404_Solution_RedirectsRepository $reads The real repository this one reads through.
     */
    function __construct(ABJ404_Solution_RedirectsRepository $reads) {
        $this->reads = $reads;
    }

    // =========================================================================
    // Reads: the real repository's answer
    // =========================================================================

    /** @return ABJ404_Solution_DatabaseCore */
    public function getDbCore(): ABJ404_Solution_DatabaseCore {
        return $this->reads->getDbCore();
    }

    /** @inheritDoc */
    public function getExportableRedirectRows() {
        return $this->reads->getExportableRedirectRows();
    }

    /** @return string */
    public function getLastWriteError(): string {
        return $this->reads->getLastWriteError();
    }

    /** @return ''|'source-owned' */
    public function getLastWriteRefusalReason(): string {
        return $this->reads->getLastWriteRefusalReason();
    }

    /** @inheritDoc */
    function getActiveRedirectForURL($url, $degradedMode = false) {
        return $this->reads->getActiveRedirectForURL($url, $degradedMode);
    }

    /** @inheritDoc */
    function getExistingRedirectForURL($url) {
        return $this->reads->getExistingRedirectForURL($url);
    }

    /** @inheritDoc */
    public function getRedirectConditions(int $redirectId): array {
        return $this->reads->getRedirectConditions($redirectId);
    }

    /** @inheritDoc */
    public function readRedirectConditions(int $redirectId): array {
        return $this->reads->readRedirectConditions($redirectId);
    }

    /** @inheritDoc */
    function getRedirectsByIDs($ids) {
        return $this->reads->getRedirectsByIDs($ids);
    }

    /** @inheritDoc */
    public function readRedirectsByIDs($ids) {
        return $this->reads->readRedirectsByIDs($ids);
    }

    /** @inheritDoc */
    public static function computeRedirectsCanonicalUrl($url): string {
        return ABJ404_Solution_RedirectsRepository::computeRedirectsCanonicalUrl($url);
    }

    /** @inheritDoc */
    public static function hitsCanonicalUrlSqlExpression(string $columnExpr): string {
        return ABJ404_Solution_RedirectsRepository::hitsCanonicalUrlSqlExpression($columnExpr);
    }

    /** @inheritDoc */
    public function clearRegexRedirectsCache(): void {
        $this->reads->clearRegexRedirectsCache();
    }

    // =========================================================================
    // Writes: nothing is stored, and the answer is what a write that stored nothing gives
    // =========================================================================

    /** @inheritDoc */
    function deleteRedirect($id) {
        return '';
    }

    /** @inheritDoc */
    function setupRedirect(ABJ404_Solution_RedirectSpec $spec) {
        return 0;
    }

    /** @inheritDoc */
    function setupRedirectIfSourceAbsent(ABJ404_Solution_RedirectSpec $spec): int {
        return 0;
    }

    /** @inheritDoc */
    function moveSourceRedirectsToTrash(int $id): string {
        return '';
    }

    /** @inheritDoc */
    function runWithImportBatch(callable $operation): string {
        return '';
    }

    /** @inheritDoc */
    function requireTransactionalStorage(ABJ404_Solution_DatabaseTransactionConnection $connection): void {
    }

    /** @inheritDoc */
    function runWithGraphOwnership(callable $operation): string {
        return '';
    }

    /** @inheritDoc */
    function deleteSpecifiedRedirects(array $types, string $purgeType): array {
        return array('status' => '', 'rows_affected' => 0, 'redirect_types' => array(), 'error' => '');
    }

    /** @inheritDoc */
    function saveRedirectConditions(int $redirectId, array $conditions): string {
        return '';
    }

    /** @inheritDoc */
    function deleteOrphanedConditions(): string {
        return '';
    }

    /** @inheritDoc */
    function updateRedirect(ABJ404_Solution_RedirectUpdate $update): string {
        return '';
    }

    /** @inheritDoc */
    function updateRedirectFromStoredRow(int $id, callable $buildUpdate): string {
        return '';
    }

    /** @inheritDoc */
    function updateRedirectTypeStatus($id, $newstatus) {
        return '';
    }

    /** @inheritDoc */
    function moveRedirectsToTrash($id, $trash) {
        return '';
    }

    /**
     * @param array{id: mixed, status?: int|null} $request
     * @return string
     */
    function restoreRedirect(array $request): string {
        return '';
    }

    /**
     * @param mixed $passId
     * @return string
     */
    function deleteOldRedirectsCron($passId = null): string {
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ReadOnlyRedirectsRepository::class);
}
