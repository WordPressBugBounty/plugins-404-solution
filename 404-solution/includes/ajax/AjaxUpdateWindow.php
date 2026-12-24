<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What an AJAX request needs while WordPress is replacing the plugin files under it: part of the request then runs
 * on the released classes already in memory and part on the new files. Delete with 4.4.2 update support.
 */
class ABJ404_Solution_AjaxUpdateWindow {

    /** The violation a refused released caller is told about. Diagnostic text, never a field name. */
    const VIOLATION = 'Request refused: the caller was built before a plugin update and sent no verified request.';

    /**
     * Refuse a request whose parts come from two builds: send the 400 error JSON the released handlers already
     * understand, then stop. The released handlers ask for the request's contents (the retired request reader) or
     * validate it before their nonce check, and the current build reads a request only through a POST source its
     * nonce has verified, so there is nothing to hand them: the request is turned away, the visitor's next request
     * runs entirely on the new code, and no write has started.
     *
     * @return never
     * @throws ABJ404_Solution_AjaxContractViolationException After the error is sent (wp_send_json_error ends the
     *                                                         request first in production).
     */
    public static function refuse(string $contractId) {
        self::sendRefusal($contractId);
        throw new ABJ404_Solution_AjaxContractViolationException(esc_html__('Invalid AJAX request.', '404-solution'));
    }

    private static function sendRefusal(string $contractId): void {
        wp_send_json_error(array(
            'message' => __('Invalid AJAX request.', '404-solution'),
            'contract' => $contractId,
            'violations' => array(self::VIOLATION),
        ), 400);
    }

    /**
     * Print an encoded response body. The 4.4.2 value object in memory has no emit() of its own.
     */
    public static function printBody(ABJ404_Solution_EncodedJsonResponse $encoded): void {
        if (method_exists($encoded, 'emit')) { // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            $encoded->emit();
            return;
        }
        echo wp_json_encode(json_decode($encoded->json()));
    }
}
