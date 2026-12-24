<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * What the Edit Redirect screen shows when there is nothing to edit.
 *
 * Four ways the screen can arrive with no form to render -- no usable id at
 * all, ids whose rows no longer exist, a selection larger than the plugin
 * will carry, and a POST whose nonce expired -- and one contract shared by all of them:
 *
 *   1. a stock WordPress notice, never a bare echoed string;
 *   2. a link back to the list the admin came from, so the dead end is
 *      recoverable in one click;
 *   3. a log line BELOW error level.
 *
 * Point 3 is the one with history. DebugLogReader::getLatestErrorLine() keys on
 * the (ERROR) token to decide whether to mail the maintainer an error report,
 * and none of these four is a plugin failure: a well-formed id that no longer
 * resolves is a normal request condition (another admin deletes the row, this
 * admin trashes it in a second tab, deleteOldRedirectsCron removes it on its
 * own schedule) while an already-rendered list page still carries the Edit
 * link. The plugin keeps working, which by defensive-coding rule #8 makes it a
 * non-error. Logging it at error level mailed a bug report for a stale link
 * (production report 349, plugin 4.3.4).
 *
 * A genuine database failure behind the same empty result is not hidden by
 * this: DatabaseQueryExecutor::queryAndGetResults() is the centralized error
 * handler and has already logged it via sqlErrorReporter.
 *
 * Split out of ABJ404_Solution_View_Redirects, which owns the screen's happy
 * path (request -> context -> record content -> form). These live together
 * instead because the contract above is what must not drift between them, and
 * it had no single home: each dead end carried its own copy of the reasoning
 * and a third was about to carry a third copy.
 */
class ABJ404_Solution_RedirectEditDeadEndRenderer {

    /** @var ABJ404_Solution_RedirectEditFormPresenter */
    private $presenter;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_RedirectEditFormPresenter $presenter Builds the notice markup.
     * @param ABJ404_Solution_Logging $logger Receives the below-error-level line.
     */
    public function __construct($presenter, $logger) {
        $this->presenter = $presenter;
        $this->logger = $logger;
    }

    /**
     * The requested ids no longer have a row -- or the request named no usable
     * id at all, which is a different message: naming an empty id list would
     * print "Redirects  were not found."
     *
     * Takes the page context rather than resolving the destination again, so
     * the notice's way back can never disagree with the way back the edit form
     * itself would have offered.
     *
     * @param array{backUrl: string, backLabel: string} $context From editRedirectPageContext().
     * @param array<int, int> $ids The redirect ids the request asked for. Empty
     *     when the request carried no usable id at all.
     * @return null Always null, so a caller can `return $renderer->missingRedirects(...)`.
     */
    public function missingRedirects(array $context, array $ids) {
        $backUrl = $context['backUrl'];
        $backLabel = $context['backLabel'];

        if (empty($ids)) {
            ABJ404_Solution_AdminOutput::emit($this->presenter->buildNoRedirectIdsNoticeHtml($backUrl, $backLabel));
            $this->logger->debugMessage('Edit redirect page: request carried no usable redirect id.');
            return null;
        }

        ABJ404_Solution_AdminOutput::emit($this->presenter->buildMissingRedirectsNoticeHtml($ids, $backUrl, $backLabel));
        $this->logger->debugMessage('Edit redirect page: no redirect row exists for requested id(s): ' .
                esc_html(implode(', ', array_map('strval', $ids))));

        return null;
    }

    /**
     * The request was a POST that named redirects, but its nonce did not verify.
     *
     * The usual cause is a list page left open past the nonce lifetime. The POST was not read (no request
     * value is read before its nonce verifies), so there is nothing to name back to the admin: the notice
     * says the link expired and offers the way to the list, where a fresh page carries fresh nonces.
     *
     * @param array{backUrl: string, backLabel: string} $context From editRedirectPageContext().
     * @return null Always null, so a caller can `return $renderer->expiredLink(...)`.
     */
    public function expiredLink(array $context) {
        $this->logger->debugMessage('Edit redirect page: a POST named redirects but its nonce did not verify, so it was not read.');
        // The presenter a request that began on 4.4.2 holds cannot build this notice: WordPress's own expired-link
        // page says the same. Delete with 4.4.2 update support.
        if (!method_exists($this->presenter, 'buildExpiredLinkNoticeHtml')) {
            wp_nonce_ays('');
        }
        ABJ404_Solution_AdminOutput::emit($this->presenter->buildExpiredLinkNoticeHtml(
                $context['backUrl'], $context['backLabel']));

        return null;
    }

    /**
     * The selection is larger than one edit screen may carry, so it is refused.
     *
     * RedirectEditRequest's cap bounds the work one request can cause, but a
     * bound the admin cannot see is a silent partial edit: they selected N, the
     * screen would render MAX_SELECTED_IDS of them with nothing marking the
     * boundary, and the save that follows applies to exactly that subset.
     *
     * @param array{backUrl: string, backLabel: string} $context From editRedirectPageContext().
     * @param int $requestedCount How many redirects the request actually named.
     * @return null Always null, so a caller can `return $renderer->tooManySelected(...)`.
     */
    public function tooManySelected(array $context, int $requestedCount) {
        $maximum = ABJ404_Solution_RedirectEditRequest::MAX_SELECTED_IDS;
        ABJ404_Solution_AdminOutput::emit($this->presenter->buildTooManySelectedNoticeHtml(
                $requestedCount, $maximum, $context['backUrl'], $context['backLabel']));
        $this->logger->debugMessage('Edit redirect page: refused a selection of ' . $requestedCount
                . ' redirects; the maximum is ' . $maximum . '.');

        return null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectEditDeadEndRenderer::class);
}
