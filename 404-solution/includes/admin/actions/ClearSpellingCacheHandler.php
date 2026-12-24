<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles action 'clearSpellingCache': truncates the spelling cache table via
 * the content repository so the next suggestion request rebuilds it from
 * scratch (used after large content changes or troubleshooting bad matches).
 * Reports success only when the table was emptied; otherwise it reports the
 * database's own reason, because the administrator presses this button to
 * get rid of bad matches and "cleared" over a cache that still holds them
 * sends the search for the cause in the wrong place.
 */
class ABJ404_Solution_ClearSpellingCacheHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    public function nonceAction(): string {
        return 'abj404_clearSpellingCache';
    }

    public function nonceArg(): string {
        return '_wpnonce';
    }

    public function useCheckAdminReferer(): bool {
        return true;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. This handler does not read it. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $error = $this->parent->getContentRepo()->deleteSpellingCache();
        if ($error !== '') {
            return sprintf(
                /* translators: %s: the database's own error text. */
                __('Error: The spelling cache could not be cleared (%s).', '404-solution'),
                esc_html($error)
            );
        }
        return __('Spelling cache cleared successfully.', '404-solution');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ClearSpellingCacheHandler::class);
}
