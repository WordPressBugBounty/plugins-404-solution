<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The notice the two Empty Trash handlers show once ABJ404_Solution_TrashEmptier has run.
 *
 * Both handlers (captured URLs and redirects) report the same three outcomes, so the wording lives here once: the whole
 * trash is gone; the trash was too large for one request's time budget and the rest is still in the Trash (a repeat
 * click continues); a statement failed. The partial and failed notices say how many rows went, and the partial notice
 * says that rows remain and why, so no outcome claims more than happened. The failed notice already carries the
 * database's own reason.
 */
final class ABJ404_Solution_EmptyTrashMessage {

    /**
     * KD-549: a null outcome reads as "nothing to report". The 4.4.2 parent resolver doEmptyTrash() returned nothing, so a
     * current handler that asks a released parent for the outcome during an update receives null and shows no notice
     * rather than ending the request. Delete the null case with 4.4.2 update support.
     *
     * @param array{deleted: int, complete: bool, error: string}|null $outcome From ABJ404_Solution_TrashEmptier::emptyTrash().
     * @return string The notice text, already escaped for display.
     */
    public static function describe(?array $outcome): string {
        if ($outcome === null) {
            return '';
        }
        if ($outcome['error'] !== '') {
            return $outcome['deleted'] . ' ' . __('URL(s) deleted', '404-solution') . ' (' . esc_html($outcome['error']) . ')';
        }
        if (!$outcome['complete']) {
            /* translators: %s: the number of URLs deleted by this click. */
            return sprintf(__('%s URL(s) deleted. The rest are still in the Trash because there were too many to delete in one request. Click Empty Trash again to continue.', '404-solution'), $outcome['deleted']);
        }
        return __('All trashed URLs have been deleted!', '404-solution');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_EmptyTrashMessage::class);
}
