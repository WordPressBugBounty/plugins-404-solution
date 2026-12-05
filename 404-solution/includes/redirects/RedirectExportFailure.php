<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The WP_Error code of a redirect export whose database read failed; the message is the database's own.
 *
 * The reader that runs the query and the CSV writer that streams the pages both report the failure under this code, so
 * a caller tells it from every other export error by one name. It is a class of its own, not a constant on
 * {@see ABJ_404_Solution_RedirectsBulkReader}, because a request that is running while the plugin updates may already
 * hold the previous release's reader, which has no such constant (PluginUpdateReleasedClassConstantsTest).
 */
final class ABJ_404_Solution_RedirectExportFailure {

    public const CODE = 'abj404_export_query_failed';
}
