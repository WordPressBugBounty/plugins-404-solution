<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The previous-request tracker for a forecast of a visit (the REST test route and `wp abj404 test`): it reads
 * no cookie and writes none.
 *
 * A forecast is made by the admin's own request or by the command line, not by the visitor whose cookies the
 * real tracker reads and whose browser it sets them in. Reading the admin's cookies would let their last visit
 * decide what a stranger's visit gets, and writing them would put loop-history cookies in the admin's browser
 * (or warn about headers already sent, on the command line) for a request that redirected nobody.
 */
class ABJ404_Solution_InertPreviousRequestCookieTracker extends ABJ404_Solution_PreviousRequestCookieTracker {

    /** @return string There is no previous request to compare with. */
    function readCookieWithPreviousRqeuestShort(): string {
        return '';
    }

    /** @return bool A forecast never counts as one more bounce of the source it asks about. */
    public function repeatedRedirectSource(string $sourceKey): bool {
        return false;
    }

    /** @return void */
    function markSentToCustom404Page(): void {
    }

    /** @return void */
    function setCookieWithPreviousRequest(): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_InertPreviousRequestCookieTracker::class);
}
