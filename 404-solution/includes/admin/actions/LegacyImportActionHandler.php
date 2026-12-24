<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles legacy import/export admin actions that are still invoked from
 * View.php outside the POST action-handler registry.
 */
class ABJ404_Solution_LegacyImportActionHandler {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    /** @return void */
    public function handleActionChangeItemsPerRow(): void {
        $userIsPluginAdmin = ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin();
        if ((RequestInput::request()->line('action') ?? '') === 'changeItemsPerRow' && $userIsPluginAdmin) {
            check_admin_referer('abj404_changeItemsPerRow');
            $this->parent->updatePerPageOption(absint(RequestInput::request()->line('perpage') ?? ''));
        }
    }

    /** @return void */
    public function handleActionExport(): void {
        if (((RequestInput::request()->line('action') ?? '') === 'exportRedirects') && ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin()) {
            check_admin_referer('abj404_exportRedirects');
            $format = RequestInput::request()->line('export_format') ?? '';
            $this->parent->getPluginLogic()->importExport()->doExport($format === '' ? 'native' : $format);
        }
    }

    /** @return string|null */
    public function handleActionImportFile() {
        if (((RequestInput::request()->line('action') ?? '') === 'importRedirectsFile') && ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin()) {
            check_admin_referer('abj404_importRedirectsFile');
            $post = RequestInput::post();
            $result = $this->parent->getPluginLogic()->importExport()->doImportFile(
                RequestInput::file('import_file'),
                array(
                    'dryRun' => $post->line('dry_run') === '1',
                    'overwriteExisting' => $post->line('overwrite_existing') === '1',
                )
            );
            return $result;
        }

        return null;
    }

    /**
     * @return string
     */
    public function handleActionImportRedirects(): string {
        $message = "";

        if ((RequestInput::request()->line('action') ?? '') === 'importRedirects') {
            if (RequestInput::request()->line('sanity_404redirected') !== '1') {
                return __("Error: You didn't check the I understand checkbox. No importing for you!", '404-solution');
            }

            check_admin_referer('abj404_importRedirects');

            try {
                $result = $this->parent->getDependencies()->getPluginUpdateRepo()->importDataFromPluginRedirectioner();
                if ($result['last_error'] != '') {
                    $rowsAffected = is_scalar($result['rows_affected']) ? (string)$result['rows_affected'] : '0';
                    $lastErrorJson = json_encode($result['last_error']);
                    /* translators: %s: the number of records imported. */
                    $message = sprintf(__("Records imported: %s", '404-solution'), esc_html($rowsAffected));
                    $message .= ' ' . __('Error:', '404-solution') . ' ' .
                            wp_kses_post(is_string($lastErrorJson) ? $lastErrorJson : '');
                } else {
                    $rowsAffected = is_scalar($result['rows_affected']) ? (string)$result['rows_affected'] : '0';
                    /* translators: %s: the number of records imported. */
                    $message = sprintf(__("Records imported: %s", '404-solution'), esc_html($rowsAffected));
                    if (isset($result['errors']) && is_array($result['errors']) && !empty($result['errors'])) {
                        $issues = array();
                        foreach ($result['errors'] as $issue) {
                            if (is_scalar($issue)) {
                                $issues[] = (string)$issue;
                            }
                        }
                        $message .= ' ' . esc_html(implode(' | ', $issues));
                    }
                }

            } catch (Exception $e) {
                $message = "Error: Importing failed. Message: " . $e->getMessage();
                $this->parent->getLogger()->errorMessage('Error importing redirects.', $e);
            }
        }

        return $message;
    }

    /**
     * @return string Human-readable result message.
     */
    public function handleActionUndoRegexAutoPromote(): string {
        $notice = ABJ404_Solution_RegexAutoPromote::readNotice();
        if ($notice === null || $notice['redirect_id'] <= 0) {
            return __('Error: No regex auto-promotion to undo.', '404-solution');
        }
        $repository = $this->parent->getRedirectsRepo();
        $error = $repository->updateRedirectFromStoredRow($notice['redirect_id'], function (array $row) use ($notice) {
            return ABJ404_Solution_RedirectUpdate::fromArray(array(
                'id' => $notice['redirect_id'],
                'type' => ABJ404_Solution_ExactInteger::readOr($row['type'] ?? null, 0, -1),
                'fromUrl' => $notice['original_url'],
                'destination' => isset($row['final_dest']) && is_string($row['final_dest']) ? $row['final_dest'] : '',
                'code' => is_scalar($row['code'] ?? null) ? (string)$row['code'] : '301',
                'statusType' => (string)ABJ404_STATUS_MANUAL,
                'startTs' => $row['start_ts'] ?? null,
                'endTs' => $row['end_ts'] ?? null,
            ));
        });
        if ($error !== '') { return 'Error: ' . esc_html($error); }
        // The row was a regex until now; the URLs it matched are unknowable.
        ABJ404_Solution_RedirectPageCachePurge::queueSiteWide();
        ABJ404_Solution_RegexAutoPromote::clearNotice();
        return sprintf(
            /* translators: %s = the original from_url string that was restored */
            __('Regex auto-promotion undone. Restored "%s" with status Manual.', '404-solution'),
            $notice['original_url']
        );
    }

    /**
     * KD-549: $post is optional because the 4.4.2 admin dispatcher, still in memory while an update replaces the files,
     * reaches this method through its own handleActionImportFromPlugin() with no argument. That call carries no verified
     * request, so the import takes the POST source from the same nonce check the dispatcher already ran and reads
     * nothing before it passes. Delete the fallback with 4.4.2 update support.
     *
     * @return string Human-readable result message.
     */
    public function handleActionImportFromPlugin(?RequestSource $post = null): string {
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedHandlerPost(new ABJ404_Solution_ImportFromPluginHandler($this->parent));
        if ($post === null) {
            return '';
        }
        $source = $post->line('import_source') ?? '';

        if ($source === '') {
            return __('Error: No source plugin specified.', '404-solution');
        }

        $allowedSources = array('rankmath', 'yoast', 'aioseo', 'safe-redirect-manager', 'redirection');
        if (!in_array($source, $allowedSources, true)) {
            return sprintf(
                /* translators: %s = unknown source identifier */
                __('Error: Unknown source plugin "%s".', '404-solution'),
                esc_html($source)
            );
        }

        $importer = new ABJ404_Solution_CrossPluginImporter($this->parent->getRedirectsRepo(), $this->parent->getLogger());
        $count = $importer->importFrom($source);
        $issues = $importer->getLastIssues();
        if (!empty($issues)) {
            return sprintf(
                /* translators: 1: number of imported redirects. 2: skipped row details. Plural form follows skipped rows. */
                _n(
                    'Imported redirects: %1$d; skipped row: %2$s',
                    'Imported redirects: %1$d; skipped rows: %2$s',
                    count($issues),
                    '404-solution'
                ),
                $count,
                esc_html(implode(' | ', $issues))
            );
        }

        return sprintf(
            /* translators: %d = number of redirects imported */
            _n(
                '%d redirect imported successfully.',
                '%d redirects imported successfully.',
                $count,
                '404-solution'
            ),
            $count
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LegacyImportActionHandler::class);
}
