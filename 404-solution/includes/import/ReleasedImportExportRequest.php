<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Upgrade-only: the request fields 4.4.2's import and export services read for themselves.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while the files become this release's, and its import and
 * export actions call the services with no arguments. Both actions verify their nonce before that call; it is checked
 * again here, so nothing is read without it. Delete with 4.4.2 update support.
 */
final class ABJ404_Solution_ReleasedImportExportRequest {

    /** @return string The export format the released download link asked for. */
    public static function exportFormat(): string {
        check_admin_referer('abj404_exportRedirects');
        $format = RequestInput::request()->line('export_format') ?? '';
        return $format === '' ? 'native' : $format;
    }

    /** @return array{file: array<string, mixed>|null, options: array{dryRun: bool, overwriteExisting: bool}} */
    public static function import(): array {
        check_admin_referer('abj404_importRedirectsFile');
        $post = RequestInput::post();
        return array(
            'file' => RequestInput::file('import_file'),
            'options' => array(
                'dryRun' => $post->line('dry_run') === '1',
                'overwriteExisting' => $post->line('overwrite_existing') === '1',
            ),
        );
    }
}
