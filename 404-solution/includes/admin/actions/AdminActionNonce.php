<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The nonce checks an admin action request passes before any of its fields are read.
 *
 * Every check answers with the POST source of the request whose nonce verified, or null: a handler takes its
 * fields from that value and never calls RequestInput::post() itself, so a form field is only readable once a
 * nonce has proven the request.
 */
final class ABJ_404_Solution_AdminActionNonce {

    /** Nonce action that proves the status message a page posts back to itself after a settings save. */
    const MESSAGE_ACTION = 'abj404DisplayMessage';

    /**
     * Verify a nonce carried by an admin link or form, without depending on the browser's Referer header.
     *
     * @param string $action Nonce action string used in wp_nonce_url()
     * @param string $queryArg Nonce request parameter name (default '_wpnonce')
     * @return RequestSource|null The POST source of the verified request, null when the nonce did not verify.
     */
    public static function verifiedLinkPost(string $action, string $queryArg = '_wpnonce'): ?RequestSource {
        return self::verifiedPost($action, $queryArg, null);
    }

    /**
     * Verify the nonce of one named form, and only for a request that submits that form.
     *
     * A form names itself in its own POST field `action`. The page's routed action is not that name: it is also
     * what a list table's bulk button posts as `abj404action`, so two different forms (the bulk "Edit Redirects"
     * request, nonce abj404_bulkProcess, and the Edit Redirect form's submit, nonce abj404editRedirect) route to
     * the same action. A handler that took the routed action as its form made the bulk request demand the other
     * form's nonce, and WordPress died on it (KD-619). A request that does not submit `$formAction` is not this
     * handler's: null, without a nonce check, so the form it does submit is checked by its own handler. A request
     * that does submit it is checked strictly, exactly as verifiedLinkPost() does.
     *
     * @param string $formAction The value of the POST field `action` that names the form.
     * @param string $nonceAction Nonce action string the form's nonce was made for.
     * @param string $queryArg Nonce request parameter name (default '_wpnonce')
     * @return RequestSource|null The POST source of the verified request, null when the request submits another
     *         form or its nonce did not verify.
     */
    public static function verifiedFormPost(string $formAction, string $nonceAction, string $queryArg = '_wpnonce'): ?RequestSource {
        return self::verifiedPost($nonceAction, $queryArg, $formAction);
    }

    /**
     * The one nonce check behind verifiedLinkPost() and verifiedFormPost().
     *
     * @param string $action Nonce action string.
     * @param string $queryArg Nonce request parameter name.
     * @param string|null $formAction The form the request must submit, or null for a link that names no form.
     * @return RequestSource|null The POST source of the verified request, null otherwise.
     */
    private static function verifiedPost(string $action, string $queryArg, ?string $formAction): ?RequestSource {
        $post = RequestInput::post();
        if ($formAction !== null && $post->line('action') !== $formAction) {
            return null;
        }
        if (function_exists('check_admin_referer') && check_admin_referer($action, $queryArg)) {
            return $post;
        }

        if (!function_exists('wp_verify_nonce')) {
            return null;
        }

        $nonce = RequestInput::request()->line($queryArg) ?? '';
        if ($nonce === '') {
            return null;
        }

        return wp_verify_nonce($nonce, $action) !== false ? $post : null;
    }

    /**
     * Run the handler's declared nonce check. Most handlers use check_admin_referer($action, $arg); the legacy
     * 'updateOptions' branch uses wp_verify_nonce() on the POST field directly. Behavior is preserved
     * per-handler so nonce semantics do not change.
     *
     * @param ABJ_404_Solution_AdminActionHandlerInterface $handler
     * @return RequestSource|null The POST source of the request whose nonce verified, null when it did not.
     */
    public static function verifiedHandlerPost(ABJ_404_Solution_AdminActionHandlerInterface $handler): ?RequestSource {
        $action = $handler->nonceAction();
        $arg = $handler->nonceArg();
        $post = RequestInput::post();
        if ($handler->useCheckAdminReferer()) {
            return check_admin_referer($action, $arg) ? $post : null;
        }
        $nonce = $post->line($arg);
        if ($nonce === null) {
            return null;
        }
        return wp_verify_nonce($nonce, $action) ? $post : null;
    }

    /**
     * The status message a page posts back to itself after a settings save (general.js), or '' when the request
     * does not carry the nonce the save issued for it. It is a plugin-authored string round-tripped through a
     * hidden field, and several translations contain an apostrophe: the reader unslashes it, so the admin sees
     * "Couldn't" and not "Couldn\'t".
     */
    public static function postedMessage(): string {
        $post = RequestInput::post();
        $nonce = $post->line('display-this-message-nonce') ?? '';
        if ($nonce === '' || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, self::MESSAGE_ACTION)) {
            return '';
        }
        return $post->line('display-this-message') ?? '';
    }
}
