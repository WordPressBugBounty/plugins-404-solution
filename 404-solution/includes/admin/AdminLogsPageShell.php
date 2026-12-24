<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Renders the static Redirect Logs admin page shell.
 */
class ABJ404_Solution_AdminLogsPageShell {

    /** @var ABJ404_Solution_Functions */
    private $f;
    /** @var ABJ404_Solution_PluginLogic */
    private $logic;
    /** @var ABJ404_Solution_View_Shared */
    private $shared;
    /** @var ABJ404_Solution_View_ListTableChrome */
    private $listTableChrome;

    public function __construct(ABJ404_Solution_Functions $functions,
            ABJ404_Solution_PluginLogic $pluginLogic, ABJ404_Solution_View_Shared $shared,
            ABJ404_Solution_View_ListTableChrome $listTableChrome) {
        $this->f = $functions;
        $this->logic = $pluginLogic;
        $this->shared = $shared;
        $this->listTableChrome = $listTableChrome;
    }

    /** @return string */
    public function render(): string {
        $sub = 'abj404_logs';
        $tableOptions = $this->logic->settingsUpdate()->getTableOptions($sub);
        $tableOptions = $this->logic->settingsUpdate()->sanitizePostData($tableOptions);

        $rawPerpage = $tableOptions['perpage'] ?? 25;
        $perpage = is_int($rawPerpage) || is_string($rawPerpage) ? $rawPerpage : 25;
        $orderby = array_key_exists('orderby', $tableOptions) && is_string($tableOptions['orderby']) ? $tableOptions['orderby'] : 'timestamp';
        $order = array_key_exists('order', $tableOptions) && is_string($tableOptions['order']) ? $tableOptions['order'] : 'DESC';
        $paginationNonce = wp_create_nonce('abj404_updatePaginationLink');

        $perpageOptionsHtml = $this->listTableChrome->buildPerpageOptions($perpage);
        $searchForm = $this->renderSearchForm();
        $warmup = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../html/tableWarmupPlaceholder.html');

        return $this->f->str_replace(
            $this->wrapperTokens(),
            $this->wrapperValues($sub, $paginationNonce, $orderby, $order,
                $searchForm, $perpageOptionsHtml, $warmup),
            $this->tpl('viewLogsPageWrapper.html')
        );
    }

    /** @return array<int, string> */
    private function wrapperTokens(): array {
        return array(
            '{logs_title}',
            '{data-pagination-ajax-url}',
            '{data-pagination-ajax-subpage}',
            '{data-pagination-ajax-nonce}',
            '{data-pagination-current-orderby}',
            '{data-pagination-current-order}',
            '{data-pagination-current-logsid}',
            '{refresh_available_text}',
            '{search_form}',
            '{rows_per_page_label}',
            '{perpage_options}',
            '{warmup_placeholder}',
            '{loading_badge_text}',
        );
    }

    /** @return array<int, mixed> */
    private function wrapperValues(string $sub, string $paginationNonce, string $orderby,
            string $order, string $searchForm, string $perpageOptionsHtml, string $warmup): array {
        $currentLogsId = $this->shared->viewGetPostOrGetSanitize('redirect_to_data_field_id');
        return array(
            __('Redirect Logs', '404-solution'),
            esc_attr(admin_url('admin-ajax.php')),
            esc_attr($sub),
            esc_attr($paginationNonce),
            esc_attr($orderby),
            esc_attr($order),
            esc_attr(is_scalar($currentLogsId) ? (string)$currentLogsId : ''),
            esc_attr(__('Refresh available', '404-solution')),
            $searchForm,
            __('Rows per page:', '404-solution'),
            $perpageOptionsHtml,
            $warmup,
            esc_html__('Loading...', '404-solution'),
        );
    }

    private function renderSearchForm(): string {
        $searchBox = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../html/viewLogsForSearchBox.html');
        $redirectPageTitle = $this->shared->viewGetPostOrGetSanitize('redirect_to_data_field_title');
        $pageIDAndType = $this->shared->viewGetPostOrGetSanitize('redirect_to_data_field_id');
        $searchBox = $this->f->renderTemplate($searchBox, array(
            '{redirect_to_label}' => __('View logs for', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_EMPTY}' => __('(Begin typing a URL)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_PAGE}' => __('(A page has been selected.)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_CUSTOM_STRING}' => __('(A custom string has been entered.)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_URL}' => __('(Please choose from the dropdown list instead of typing your own URL.)', '404-solution'),
            '{pageIDAndType}' => esc_attr($pageIDAndType),
            '{redirectPageTitle}' => esc_attr($redirectPageTitle),
            '{data-url}' => 'admin-ajax.php?action=abj404_view_logs_for&nonce=' . wp_create_nonce('abj404_ajax'),
        ));

        return $this->f->str_replace(
            array('{page_constant}', '{search_dropdown}'),
            array(ABJ404_PP, $searchBox),
            $this->tpl('viewLogsSearchFormShell.html')
        );
    }

    private function tpl(string $name): string {
        $raw = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../html/' . $name, false);
        return rtrim((string)$raw, "\n");
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminLogsPageShell::class);
}
