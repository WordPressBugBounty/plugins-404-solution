<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../admin/RedirectsTableColumns.php';
require_once __DIR__ . '/../admin/RedirectDestinationWarningPolicy.php';
require_once __DIR__ . '/../admin/RedirectDestinationLinkResolver.php';
require_once __DIR__ . '/../admin/RedirectRowActionsPresenter.php';
require_once __DIR__ . '/../admin/RedirectRowPresenter.php';
require_once __DIR__ . '/../admin/RedirectAddModalPresenter.php';
require_once __DIR__ . '/../admin/RedirectsTablePagePresenter.php';

/**
 * Page Redirects admin page renderer. Owns the page wrapper, the table shell,
 * and the modern Add Redirect modal. Row presentation, columns, destination
 * warnings, and destination link resolution live in admin presenter/policy
 * classes.
 *
 * Outside callers (via the View facade __call dispatch):
 *   - includes/ajax/ViewUpdater.php (pagination AJAX -> getAdminRedirectsPageTable)
 *   - PluginLogic admin page entry points (echoAdminRedirectsPage)
 *   - tests/BugProof_ReleaseReadinessTest greps buildRedirectsColumnDefs source
 */
class ABJ404_Solution_View_RedirectsTable extends ABJ404_Solution_ViewComponent {

    /** @var ABJ404_Solution_RedirectsTableColumns|null */
    private $redirectsTableColumns = null;

    /** @var ABJ404_Solution_RedirectDestinationWarningPolicy|null */
    private $destinationWarningPolicy = null;

    /** @var ABJ404_Solution_RedirectDestinationLinkResolver|null */
    private $destinationLinkResolver = null;

    /** @var ABJ404_Solution_RedirectRowPresenter|null */
    private $redirectRowPresenter = null;

    /** @var ABJ404_Solution_RedirectAddModalPresenter|null */
    private $redirectAddModalPresenter = null;

    /** @var ABJ404_Solution_RedirectsTablePagePresenter|null */
    private $redirectsTablePagePresenter = null;

    /** Load a template file from includes/html/ and trim its trailing newline. */
    private function tpl(string $name): string {
        $raw = ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/' . $name, false);
        return rtrim((string)$raw, "\n");
    }

    /**
     * @return void
     */
    public function echoAdminRedirectsPage() {
        ABJ404_Solution_AdminOutput::emit($this->pagePresenter()->render());
    }

    /**
     * Echo the modern Add Redirect modal.
     *
     * @param array<string, mixed> $tableOptions
     * @return void
     */
    public function echoAddRedirectModal($tableOptions) {
        ABJ404_Solution_AdminOutput::emit($this->addModalPresenter()->render($tableOptions));
    }

    /**
     * Compute (and remember) the table-data signature for the redirects or
     * captured tab WITHOUT rendering the table HTML, status counts, or
     * pagination.
     *
     * This is the renderless, READ-ONLY path the background detect-only refresh
     * uses (report.md Finding 3, report3.md Finding 2). It is not metadata-only:
     * it runs the SAME one-page read the full render runs -- getTableOptions ->
     * getRedirectsForView -> rememberTableDataSignature -- so the signature it
     * returns is byte-identical to the one a full render would stamp (same rows,
     * same live resolution). What it skips is all the foreground work an idle
     * poll has no use for: the HTML build, the status-count aggregates, the two
     * pagination-link builds, AND the live denorm write-back (suppressed via the
     * _abj404_suppress_denorm_writeback flag below) -- a change-detection probe
     * must observe, never mutate. The full render still persists, so the stored
     * denorm values stay fresh. Both tabs read through getRedirectsForView, so
     * this one method serves both subpages.
     *
     * @param string $sub 'abj404_redirects' or 'abj404_captured'.
     * @param array<string, mixed> $tableOptionOverrides Internal per-request read options.
     * @return string The remembered signature for $sub.
     */
    public function computeTableDataSignature($sub, array $tableOptionOverrides = array()) {
        $tableOptions = $this->logic->settingsUpdate()->getTableOptions($sub);
        $tableOptions = array_replace($tableOptions, $tableOptionOverrides);
        $tableOptions['_abj404_suppress_denorm_writeback'] = true;
        $rows = $this->viewReadService->getRedirectsForView($sub, $tableOptions);
        /** @var array<int, array<string, mixed>> $typedRows */
        $typedRows = array_values(array_filter($rows, 'is_array'));
        $this->shared->rememberTableDataSignature($sub, $typedRows);
        return $this->shared->getCurrentTableDataSignature($sub);
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptionOverrides Internal per-request read options.
     * @return string
     */
    public function getAdminRedirectsPageTable($sub, array $tableOptionOverrides = array()) {
        $tableOptions = $this->logic->settingsUpdate()->getTableOptions($sub);
        $tableOptions = array_replace($tableOptions, $tableOptionOverrides);
        $columns = $this->buildRedirectsColumnDefs($tableOptions);

        $rows = $this->viewReadService->getRedirectsForView($sub, $tableOptions);
        $headerColumns = ABJ404_Solution_TableRenderTranslationTracer::traceScope(
            'redirect_column_headers',
            'select all|sort URL|tooltip|header templates',
            fn(): string => $this->logs->getTableColumns($sub, $columns)
        );

        /** @var array<int, array<string, mixed>> $typedRedirectRows */
        $typedRedirectRows = array_values(array_filter($rows, 'is_array'));
        $this->shared->rememberTableDataSignature($sub, $typedRedirectRows);

        // Bounded dead-destination check: pass only the ids on this page so the
        // rollup read scales with the page size (~25), never the whole table.
        $displayedRedirectIds = array();
        foreach ($typedRedirectRows as $row) {
            if (isset($row['id']) && is_scalar($row['id'])) {
                $displayedRedirectIds[] = (int) $row['id'];
            }
        }
        $deadDestIds = ABJ404_Solution_ServiceLocator::get('redirect_dead_destination_checker')->findDeadDestinationIds($displayedRedirectIds);

        $displayed = 0;
        $y = 1;
        $bodyRows = '';
        $progress = ABJ404_Solution_AjaxRowLoopProgress::begin('redirects_rows', count($typedRedirectRows));
        foreach ($typedRedirectRows as $row) {
            $progress->tick($row);
            $bodyRows .= $this->buildRedirectRowHTML($row, $sub, $tableOptions, $deadDestIds, $y);
            $y = ($y === 0) ? 1 : 0;
            $displayed++;
        }
        $progress->finish();
        if ($displayed == 0) {
            // No matches in a bounded candidate window cannot prove that the
            // full source is empty. Keep the existing quiet pending affordance.
            $incomplete = !empty($tableOptions['_abj404_allow_degraded_read'])
                && ABJ404_Solution_ServiceLocator::get('admin_table_reader')->isDegraded();
            $bodyRows .= ABJ404_Solution_TableRenderTranslationTracer::traceScope(
                'redirect_empty_state',
                'No Redirect Records To Display|Redirects will appear here once created',
                fn(): string => $this->f->str_replace(
                    array('{title}', '{help}'),
                    array(
                        $incomplete ? __('Preparing the redirects table.', '404-solution') : __('No Redirect Records To Display', '404-solution'),
                        $incomplete ? $this->shared->pendingSortTooltipText('url', $this->viewReadService)
                            : __('Redirects will appear here once created.', '404-solution'),
                    ),
                    $this->tpl('viewRedirectsTableRedirectsEmptyState.html')
                )
            );
        }

        return $this->f->str_replace(
            array('{header_columns}', '{body_rows}'),
            array($headerColumns, $bodyRows),
            $this->tpl('viewRedirectsTableRedirectsTableShell.html')
        );
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return array<string, array<string, string>>
     */
    public function buildRedirectsColumnDefs(array $tableOptions): array {
        return $this->columns()->build($tableOptions);
    }

    /**
     * @param array<string, mixed> $row
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param array<mixed> $deadDestIds
     * @param int $y
     * @return string
     */
    public function buildRedirectRowHTML(array $row, string $sub, array $tableOptions, array $deadDestIds, int $y): string {
        return $this->rowPresenter()->render($row, $sub, $tableOptions, $deadDestIds, $y);
    }

    /**
     * @param ABJ404_Solution_RedirectDestinationWarningContext $ctx
     * @return array{exists: string, notExists: string, text: string, destForView: string}
     */
    public function resolveDestinationWarnings(ABJ404_Solution_RedirectDestinationWarningContext $ctx): array {
        return $this->warningPolicy()->resolve($ctx->row, $ctx->rowType, $ctx->rowFinalDest,
                $ctx->destForView, $ctx->destinationIsMissing, $ctx->deadDestIds);
    }

    /**
     * @param array<string, string> $replacements
     * @return string
     */
    public function fillRedirectRowTemplate(array $replacements): string {
        return $this->rowPresenter()->fillRedirectRowTemplate($replacements);
    }

    /**
     * @param mixed $rawScore
     * @param string $rowEngine
     * @param int $rowStatus
     * @return string
     */
    public function buildScoreCell($rawScore, string $rowEngine, int $rowStatus): string {
        return $this->rowPresenter()->buildScoreCell($rawScore, $rowEngine, $rowStatus);
    }

    /**
     * @param mixed $rowType
     * @param string $rowFinalDest
     * @return array{link: string, title: string}
     */
    public function resolveRedirectDestLink($rowType, string $rowFinalDest): array {
        return $this->linkResolver()->resolve($rowType, $rowFinalDest);
    }

    private function columns(): ABJ404_Solution_RedirectsTableColumns {
        if (!($this->redirectsTableColumns instanceof ABJ404_Solution_RedirectsTableColumns)) {
            $this->redirectsTableColumns = new ABJ404_Solution_RedirectsTableColumns();
        }
        return $this->redirectsTableColumns;
    }

    private function warningPolicy(): ABJ404_Solution_RedirectDestinationWarningPolicy {
        if (!($this->destinationWarningPolicy instanceof ABJ404_Solution_RedirectDestinationWarningPolicy)) {
            $this->destinationWarningPolicy = new ABJ404_Solution_RedirectDestinationWarningPolicy();
        }
        return $this->destinationWarningPolicy;
    }

    private function linkResolver(): ABJ404_Solution_RedirectDestinationLinkResolver {
        if (!($this->destinationLinkResolver instanceof ABJ404_Solution_RedirectDestinationLinkResolver)) {
            $this->destinationLinkResolver = new ABJ404_Solution_RedirectDestinationLinkResolver($this->logger);
        }
        return $this->destinationLinkResolver;
    }

    private function rowPresenter(): ABJ404_Solution_RedirectRowPresenter {
        if (!($this->redirectRowPresenter instanceof ABJ404_Solution_RedirectRowPresenter)) {
            $this->redirectRowPresenter = new ABJ404_Solution_RedirectRowPresenter(
                $this->f,
                $this->warningPolicy(),
                $this->linkResolver(),
                new ABJ404_Solution_RedirectRowActionsPresenter($this->f, $this->shared)
            );
        }
        return $this->redirectRowPresenter;
    }

    private function addModalPresenter(): ABJ404_Solution_RedirectAddModalPresenter {
        if (!($this->redirectAddModalPresenter instanceof ABJ404_Solution_RedirectAddModalPresenter)) {
            $this->redirectAddModalPresenter = new ABJ404_Solution_RedirectAddModalPresenter(
                $this->f,
                $this->optionsPresenter,
                $this->redirectTypeUI,
                $this->redirectConditions
            );
        }
        return $this->redirectAddModalPresenter;
    }

    private function pagePresenter(): ABJ404_Solution_RedirectsTablePagePresenter {
        if (!($this->redirectsTablePagePresenter instanceof ABJ404_Solution_RedirectsTablePagePresenter)) {
            $this->redirectsTablePagePresenter = new ABJ404_Solution_RedirectsTablePagePresenter(
                $this->f,
                $this->logic,
                $this->listTableChrome,
                $this->addModalPresenter()
            );
        }
        return $this->redirectsTablePagePresenter;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_View_RedirectsTable::class);
}
