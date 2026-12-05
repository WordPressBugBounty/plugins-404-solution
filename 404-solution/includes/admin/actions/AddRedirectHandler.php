<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles action 'addRedirect': processes the Add Redirect form POST.
 *
 * Validates the manually entered URL, normalizes it, resolves the destination
 * via the shared RedirectFormResolver, applies regex auto-promotion, then
 * writes through to redirectsRepo->setupRedirect(). Returns the framed
 * success/error message to the dispatcher.
 *
 * The form-validation logic previously lived on
 * PluginLogicAdminActions::addAdminRedirect() (M201, design-audit-2026-06-02).
 * That parent method is now a thin shim that calls addAdminRedirect() here
 * so existing tests/callers do not break.
 */
class ABJ_404_Solution_AddRedirectHandler implements ABJ_404_Solution_AdminActionHandlerInterface {

    /** @var ABJ_404_Solution_PluginLogicAdminActions */
    private $parent;

    /** @var ABJ_404_Solution_RedirectFormResolver */
    private $resolver;

    public function __construct(
        ABJ_404_Solution_PluginLogicAdminActions $parent,
        ?ABJ_404_Solution_RedirectFormResolver $resolver = null
    ) {
        $this->parent = $parent;
        $this->resolver = $resolver !== null ? $resolver : $parent->redirectFormResolver();
    }

    public function nonceAction(): string {
        return 'abj404addRedirect';
    }

    public function nonceArg(): string {
        return '_wpnonce';
    }

    public function useCheckAdminReferer(): bool {
        return true;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. That call carries no verified request, so the handler takes the
    // POST source from its own nonce check and reads nothing before it passes. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $post = $post ?? ABJ_404_Solution_AdminActionNonce::verifiedHandlerPost($this);
        if ($post === null) {
            return '';
        }
        $message = $this->addAdminRedirect($post);
        if ($message == '') {
            return __('New Redirect Added Successfully!', '404-solution');
        }
        return $message . __('Error: unable to add new redirect.', '404-solution');
    }

    /**
     * Run the add-redirect work. Public so the legacy
     * PluginLogicAdminActions::addAdminRedirect() shim and existing tests can
     * call it directly.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return string error message, '' on success
     */
    public function addAdminRedirect(RequestSource $post): string {
        $message = "";
        $urlNormalization = $this->parent->getUrlNormalization();
        $redirectsRepo = $this->parent->getRedirectsRepo();
        $logger = $this->parent->getLogger();

        // The entered URL or pattern is compared and stored as typed: the reader unslashes it and strips control
        // characters only, so a regular expression keeps its markup-like syntax such as (?<name>...).
        $postedManualURL = $post->literal('manual_redirect_url') ?? '';
        if ($postedManualURL === '') {
            $message .= __('Error: URL is a required field.', '404-solution') . "<BR/>";
            return $message;
        }

        $statusType = ABJ404_STATUS_MANUAL;
        $regexFlag = $post->line('is_regex_url');
        if ($regexFlag !== null && $regexFlag !== '0') {
            $statusType = ABJ404_STATUS_REGEX;
        }

        $originalManualURL = $urlNormalization->sanitizeRedirectSource($postedManualURL);
        $autoPromoteAdd = $this->resolver->resolveSource($statusType, $originalManualURL);
        $statusType = $autoPromoteAdd['statusType'];
        $manualURL = $autoPromoteAdd['url'];

        $typeAndDest = $this->resolver->getRedirectTypeAndDest($post, array(
            'isRegex' => $statusType === ABJ404_STATUS_REGEX,
            'sourcePattern' => $manualURL,
        ));

        $tdMsg = is_string($typeAndDest['message']) ? $typeAndDest['message'] : '';
        if ($tdMsg != "") {
            return $tdMsg;
        }

        $tdType2 = is_scalar($typeAndDest['type']) ? (string)$typeAndDest['type'] : '';
        $tdDest2 = is_scalar($typeAndDest['dest']) ? (string)$typeAndDest['dest'] : '';
        $postedCodeForCheck2 = $post->line('code') ?? '';
        $codeNeedsNoDestination = ABJ_404_Solution_RedirectCodePolicy::isTerminal($postedCodeForCheck2);
        if ($tdType2 != "" && ($tdDest2 !== "" || $codeNeedsNoDestination)) {
            $code = $postedCodeForCheck2 !== '' ? $postedCodeForCheck2 : '301';

            try {
                $newRedirectId = $redirectsRepo->setupRedirect(ABJ_404_Solution_RedirectSpec::fromArray(array(
                    'fromURL' => $manualURL,
                    'status' => (string)$statusType,
                    'type' => $tdType2,
                    'finalDest' => $tdDest2,
                    'code' => $code,
                    'disabled' => 0,
                )));
            } catch (ABJ_404_Solution_RedirectCycleException $e) {
                $logger->warn($e->getMessage());
                return __('Error:', '404-solution') . ' ' . esc_html($e->getMessage()) . '<BR/>';
            }
            if ((int)$newRedirectId <= 0) {
                $cycleError = method_exists($redirectsRepo, 'getLastWriteError')
                    ? (string)$redirectsRepo->getLastWriteError() : '';
                if ($cycleError !== '') {
                    return __('Error:', '404-solution') . ' ' . esc_html($cycleError) . '<BR/>';
                }
                $logger->errorMessage("Add redirect: the insert returned no row id. From: " . esc_html($manualURL) . ", type: " . esc_html($tdType2));
                return __('Error: The database did not save the new redirect. The debug log has the underlying database error.', '404-solution') . "<BR/>";
            }
            if ($autoPromoteAdd['autoPromoted']) {
                $this->resolver->saveRegexAutoPromoteNotice((int)$newRedirectId, $originalManualURL, $manualURL, $autoPromoteAdd['urlRewritten']);
            }

        } else {
            $message .= __('Error: Data not formatted properly.', '404-solution') . "<BR/>";
            $logger->errorMessage("Add redirect data issue. Type: " . esc_html($tdType2) . ", dest: " .
                    esc_html($tdDest2));
        }

        return $message;
    }
}
