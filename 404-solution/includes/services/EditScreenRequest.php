<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which redirect an edit screen's request names, for the screens that only need to know whose settings to show.
 *
 * It is a class of its own, not a pair of methods on View_Shared, because that class shipped before these questions
 * did: a request that began on 4.4.2 keeps that release's View_Shared in memory after an update and would be asked
 * for methods it does not declare. This class is always the new one. Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_EditScreenRequest {

    /**
     * The id of the redirect an edit screen shows, from the query string or else the form post; 0 when there is none.
     * It only decides whose conditions the screen pre-populates.
     */
    public static function redirectId(): int {
        $id = RequestInput::query()->int('id');
        if ($id === null) {
            $posted = RequestInput::observe('id');
            $id = ($posted !== null && ctype_digit($posted)) ? (int)$posted : 0;
        }
        return max(0, $id);
    }

    /** Whether the request names a redirect to edit by `id` or `idnum`, in the query string or a form post. */
    public static function namesRedirect(): bool {
        foreach (array('id', 'idnum') as $name) {
            if (RequestInput::query()->has($name) || RequestInput::observe($name) !== null) {
                return true;
            }
        }
        return false;
    }
}
