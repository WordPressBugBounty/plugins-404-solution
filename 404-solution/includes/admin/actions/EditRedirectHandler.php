<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles the Edit Redirect form: a POST whose own field `action` is 'editRedirect'.
 *
 * The form is identified by that field alone. The page's routed action also reads 'editRedirect' for the list
 * tables' bulk "Edit Redirects" and "Create Redirect" buttons (field `abj404action`, nonce abj404_bulkProcess),
 * which ask to SHOW this form and are not submits of it.
 *
 * Triggered by the admin's edit form on the Redirects and Captured-404 tabs.
 * Verifies the abj404editRedirect link nonce, then writes through to
 * redirectsRepo->updateRedirect()/saveRedirectConditions() via the
 * shared RedirectFormResolver. On success attempts a PRG redirect to the
 * caller's source page (so the post-update view does not re-render the edit
 * form), and rewrites $sub/$action by reference as a defense-in-depth
 * in-request route when headers are already sent.
 *
 * Extracted from PluginLogicAdminActions::handleActionEdit() +
 * updateRedirectData() (148 lines) (M201, design-audit-2026-06-02). Called
 * from View.php's admin-page render and from PluginLogicAdminActions's
 * thin compat shims (used by tests).
 */
class ABJ404_Solution_EditRedirectHandler {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    /** @var ABJ404_Solution_RedirectFormResolver */
    private $resolver;

    /**
     * The cardinality cap on the conditions[] payload is enforced by
     * SubmittedRedirectConditions; this is the handler's public name for the
     * same value (EditRedirectConditionsCapTest reads it here) so the two can
     * never disagree.
     */
    const MAX_REDIRECT_CONDITIONS = ABJ404_Solution_SubmittedRedirectConditions::MAX_CONDITIONS;

    public function __construct(
        ABJ404_Solution_PluginLogicAdminActions $parent,
        ABJ404_Solution_RedirectFormResolver $resolver
    ) {
        $this->parent = $parent;
        $this->resolver = $resolver;
    }

    /**
     * Process the editRedirect POST. Returns a human-readable message and
     * rewrites $sub/$action by reference to show a list after success or a
     * refused form submission.
     *
     * @param string $sub admin subpage tab key (by ref)
     * @param string $action admin action verb (by ref), as the admin page routed it
     * @return string
     */
    public function handle(&$sub, &$action): string {
        if (RequestInput::method() !== 'POST') {
            return '';
        }
        if (!is_admin()) {
            return '';
        }
        // The form's fields are read only through the source of the request whose nonce verified, and only a
        // request that submits this form is checked against its nonce.
        $submitted = false;
        $post = ABJ404_Solution_AdminActionNonce::verifiedFormPost('editRedirect', 'abj404editRedirect', '_wpnonce', $submitted);
        if ($post === null) {
            if ($submitted) {
                ABJ404_Solution_AdminFormVerificationNotice::queue();
                $sub = ABJ404_Solution_RedirectEditRequest::DEFAULT_SUBPAGE;
                $action = '';
            }
            return '';
        }

        $message = $this->updateRedirectData($post);
        if ($message != "") {
            return $message . __('Error: Unable to update redirect data.', '404-solution');
        }

        $redirect = $this->buildPostEditRedirect($post);

        if (!headers_sent()) {
            $destination = admin_url($this->getMenuParentScript() . $redirect['redirect_url']);
            if (!is_callable(array('ABJ404_Solution_RedirectLoopGuard', 'permitsDestination'))
                || ABJ404_Solution_RedirectLoopGuard::permitsDestination($destination)) {
                wp_safe_redirect($destination);
            }
        }

        $sub = $redirect['source_page'];
        $action = '';
        return __('Redirect Information Updated Successfully!', '404-solution');
    }

    /**
     * Parse the Edit Redirect POST form, validate, and write through to
     * redirectsRepo. Returns the error message (or '' on success).
     *
     * Public so the legacy PluginLogicAdminActions::updateRedirectData()
     * shim and existing tests can call it directly.
     *
     * @param RequestSource|null $post The POST source of the request whose nonce verified. Null only from 4.4.2's
     *     facade, still in memory during an update; the form's own nonce is then checked here.
     * @return string
     */
    public function updateRedirectData(?RequestSource $post = null): string {
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedFormPost('editRedirect', 'abj404editRedirect');
        if ($post === null) {
            return ABJ404_Solution_AdminFormVerificationNotice::message();
        }
        try {
            $queryModeFields = $this->queryModeFields($post);
        } catch (InvalidArgumentException $e) {
            return esc_html($e->getMessage());
        }
        $target = $this->resolveUpdateTarget($post);
        $message = $target['message'];
        $logger = $this->parent->getLogger();
        if ($message !== '') {
            return $message;
        }

        $statusTypeForValidation = ABJ404_STATUS_MANUAL;
        if (($post->line('is_regex_url') ?? '0') !== '0') {
            $statusTypeForValidation = ABJ404_STATUS_REGEX;
        }
        $sourceResolution = array(
            'statusType' => $statusTypeForValidation,
            'url' => $target['fromURL'],
            'autoPromoted' => false,
            'urlRewritten' => false,
        );
        $originalFromURL = $target['fromURL'];
        if ($target['fromURL'] !== '') {
            $sourceResolution = $this->resolver->resolveSource(
                $statusTypeForValidation,
                $target['fromURL']
            );
            $statusTypeForValidation = $sourceResolution['statusType'];
            $target['fromURL'] = $sourceResolution['url'];
        }

        $typeAndDest = $this->resolver->getRedirectTypeAndDest($post, array(
            'isRegex' => $statusTypeForValidation === ABJ404_STATUS_REGEX,
            'sourcePattern' => $target['fromURL'],
        ));
        $typeAndDestMessage = is_string($typeAndDest['message']) ? $typeAndDest['message'] : '';
        if ($typeAndDestMessage != "") {
            return $typeAndDestMessage;
        }

        $context = $this->buildUpdateContext($post, $typeAndDest, $statusTypeForValidation);
        if (!$this->contextHasDestination($context)) {
            $message .= __('Error: Data not formatted properly.', '404-solution') . "<BR/>";
            $logger->errorMessage("Update redirect data issue. Type: " . esc_html((string)$context['tdType']) .
                    ", dest: " . esc_html($context['tdDest']));
            return $message;
        }

        if ($target['fromURL'] != "") {
            return $message . $this->updateSingleRedirect(
                $post,
                $target['fromURL'],
                $context + array('queryModeFields' => $queryModeFields),
                $sourceResolution,
                $originalFromURL
            );
        }

        if (!empty($target['ids_multiple'])) {
            return $message . $this->updateMultipleRedirects($target['ids_multiple'], $context);
        }

        $logger->errorMessage("Issue determining which redirect(s) to update. " .
            "fromURL: " . $target['fromURL'] . ", ids_multiple: " . implode(',', $target['ids_multiple']));
        return $message;
    }

    /**
     * The query_mode the form submitted, as the repository update's field, or no field when the form sent none.
     * A query_mode that is present but not a plain string is refused like any other unknown value.
     *
     * @return array{query_mode?: string|null}
     * @throws InvalidArgumentException When the submitted value is not a known query mode.
     */
    private function queryModeFields(RequestSource $post): array {
        if (!$post->has('query_mode')) {
            return array();
        }
        return array('query_mode' => ABJ404_Solution_QueryStringHelper::queryMode($post->line('query_mode') ?? array()));
    }

    /**
     * @return array{fromURL: string, ids_multiple: array<int, int>, message: string}
     */
    private function resolveUpdateTarget(RequestSource $post): array {
        $message = "";
        $fromURL = "";
        $idsMultiple = array();
        // The source URL is compared and stored as typed: the reader unslashes it and strips control characters only.
        $url = $post->literal('url') ?? '';
        $rawIds = $post->line('ids_multiple') ?? '';
        // A submitted field that is not a plain string (an array) is malformed, not absent.
        $idsMalformed = $rawIds === '' && $post->has('ids_multiple') && $post->line('ids_multiple') === null;

        if ($url === '' && ($rawIds !== '' || $idsMalformed)) {
            $requestedCount = substr_count($rawIds, ',') + 1;
            if ($requestedCount > ABJ404_Solution_RedirectEditRequest::MAX_SELECTED_IDS) {
                $message .= sprintf(
                    /* translators: 1: number of redirects selected. 2: maximum allowed. */
                    __('You selected %1$s redirects. At most %2$s can be edited at once, so nothing was changed. Please select fewer and try again.', '404-solution'),
                    number_format_i18n($requestedCount),
                    number_format_i18n(ABJ404_Solution_RedirectEditRequest::MAX_SELECTED_IDS)
                ) . "<BR/>";
            } else {
                $idsMultiple = array_values(array_filter(array_map(
                    static fn(string $value): int => ABJ404_Solution_ExactInteger::readOr($value, 1, 0),
                    explode(',', $rawIds)
                ), static fn(int $value): bool => $value > 0));
            }
            if (empty($idsMultiple) && $message === '') {
                $message .= __('Error: Data not formatted properly.', '404-solution') . "<BR/>";
            }

        } else if ($url !== '' && $rawIds === '') {
            $fromURL = $url;
        } else {
            $message .= __('Error: URL is a required field.', '404-solution') . "<BR/>";
        }

        return array('fromURL' => $fromURL, 'ids_multiple' => $idsMultiple, 'message' => $message);
    }

    /**
     * @param array<string, mixed> $typeAndDest
     * @return array{tdTypeRaw: string, tdType: int, tdDest: string, code: string, statusType: int, startTs: int|null, endTs: int|null}
     */
    private function buildUpdateContext(RequestSource $post, array $typeAndDest, int $statusType): array {
        $tdTypeRaw = is_scalar($typeAndDest['type']) ? (string)$typeAndDest['type'] : '';
        $tdType = ($tdTypeRaw !== '') ? (int)$tdTypeRaw : -1;
        $tdDest = is_scalar($typeAndDest['dest']) ? (string)$typeAndDest['dest'] : '';
        $code = $post->line('code') ?? '';

        $startDateRaw = trim($post->line('redirect_start_date') ?? '');
        $endDateRaw = trim($post->line('redirect_end_date') ?? '');
        $startTs = ABJ404_Solution_RedirectScheduleTimezone::toEpoch($startDateRaw, '00:00:00');
        $endTs = ABJ404_Solution_RedirectScheduleTimezone::toEpoch($endDateRaw, '23:59:59');

        return array(
            'tdTypeRaw' => $tdTypeRaw,
            'tdType' => $tdType,
            'tdDest' => $tdDest,
            'code' => $code,
            'statusType' => $statusType,
            'startTs' => $startTs,
            'endTs' => $endTs,
        );
    }

    /**
     * @param array{tdTypeRaw: string, tdType: int, tdDest: string, code: string, statusType: int, startTs: int|null, endTs: int|null} $context
     */
    private function contextHasDestination(array $context): bool {
        $isGoneCode = ABJ404_Solution_RedirectCodePolicy::isTerminal($context['code']);
        return $context['tdTypeRaw'] !== '' && ($context['tdDest'] !== "" || $isGoneCode);
    }

    /**
     * @param array{tdTypeRaw: string, tdType: int, tdDest: string, code: string, statusType: int, startTs: int|null, endTs: int|null, queryModeFields: array{query_mode?: string|null}} $context
     * @param array{statusType: int, url: string, autoPromoted: bool, urlRewritten: bool} $sourceResolution
     */
    private function updateSingleRedirect(
        RequestSource $post,
        string $fromURL,
        array $context,
        array $sourceResolution,
        string $originalFromURL
    ): string {
        $redirectsRepo = $this->parent->getRedirectsRepo();
        $id = ABJ404_Solution_ExactInteger::readOr($post->line('id'), 1, 0);
        if ($id === 0) {
            return __('Error: Data not formatted properly.', '404-solution') . "<BR/>";
        }
        $updateError = $redirectsRepo->updateRedirect(ABJ404_Solution_RedirectUpdate::fromArray($context['queryModeFields'] + array(
            'id' => $id,
            'type' => $context['tdType'],
            'fromUrl' => (string)$fromURL,
            'destination' => $context['tdDest'],
            'code' => $context['code'],
            'statusType' => (string)$context['statusType'],
            'startTs' => $context['startTs'],
            'endTs' => $context['endTs'],
        )));
        $errorCode = is_scalar($updateError) ? (string)$updateError : '';
        if ($errorCode !== '') {
            return $this->formatUpdateRedirectError($errorCode) . "<BR/>";
        }
        if ($sourceResolution['autoPromoted']) {
            $this->resolver->saveRegexAutoPromoteNotice(
                $id,
                $originalFromURL,
                $fromURL,
                $sourceResolution['urlRewritten']
            );
        }

        if ($id > 0) {
            $submitted = ABJ404_Solution_SubmittedRedirectConditions::fromRequest($post);
            $conditionsError = $redirectsRepo->saveRedirectConditions($id, $submitted->conditions());
            if ($conditionsError !== '') {
                return $this->formatSaveConditionsError($conditionsError) . "<BR/>";
            }
            // After the save, not instead of it: the conditions that fit were
            // stored and the rest of the edit stands. This reports what did
            // not fit so the admin is not left believing all of it was kept.
            if ($submitted->droppedOverMaximum() > 0) {
                return $this->formatConditionsCappedNotice($submitted->droppedOverMaximum()) . "<BR/>";
            }
        }
        return '';
    }

    /**
     * @param array<int, int> $idsMultiple
     * @param array{tdTypeRaw: string, tdType: int, tdDest: string, code: string, statusType: int, startTs: int|null, endTs: int|null} $context
     */
    private function updateMultipleRedirects(array $idsMultiple, array $context): string {
        $message = "";
        $redirectsRepo = $this->parent->getRedirectsRepo();
        $redirectsRead = $redirectsRepo->readRedirectsByIDs($idsMultiple);
        // A refused read does not mean the rows are gone: report it, write nothing.
        if ($redirectsRead['last_error'] !== '') { return $this->formatUpdateRedirectError($redirectsRead['last_error']) . "<BR/>"; }
        $redirectsMultiple = $redirectsRead['rows'];
        if (empty($redirectsMultiple)) {
            // Every selected row is gone: another admin deleted them, or
            // deleteOldRedirectsCron did, while the list page holding the
            // checkboxes was still open. Without this branch the loop below
            // runs zero times and returns "", which handleActionEdit() reads
            // as success and answers "Redirect Information Updated
            // Successfully!" after writing nothing. Same "the id no longer has
            // a row" condition the edit screen reports (production report 349),
            // on the write side. Below error level for the same reason: the
            // plugin worked correctly, the selection did not survive.
            $this->parent->getLogger()->debugMessage("Bulk redirect update: no redirect rows exist " .
                    "for requested id(s): " . esc_html(implode(', ', array_map('strval', $idsMultiple))));
            return sprintf(
                /* translators: %s is a comma-separated list of redirect id numbers. */
                _n(
                    'Redirect %s was not found. It may have been deleted since this page was opened.',
                    'Redirects %s were not found. They may have been deleted since this page was opened.',
                    count($idsMultiple),
                    '404-solution'
                ),
                implode(', ', array_map('strval', $idsMultiple))
            ) . "<BR/>";
        }
        foreach ($redirectsMultiple as $redirect) {
            $redirectId = is_scalar($redirect['id']) ? (int)$redirect['id'] : 0;
            $updateError = $redirectsRepo->updateRedirectFromStoredRow($redirectId, function (array $row) use ($context, $redirectId) {
                return ABJ404_Solution_RedirectUpdate::fromArray(array(
                    'id' => $redirectId,
                    'type' => $context['tdType'],
                    'fromUrl' => isset($row['url']) && is_string($row['url']) ? $row['url'] : '',
                    'destination' => $context['tdDest'],
                    'code' => $context['code'],
                    'statusType' => (string)$context['statusType'],
                ));
            });
            $errorCode = is_scalar($updateError) ? (string)$updateError : '';
            if ($errorCode !== '') {
                $message .= $this->formatUpdateRedirectError($errorCode) . "<BR/>";
                continue;
            }
        }
        return $message;
    }

    private function formatUpdateRedirectError(string $errorCode): string {
        if (strpos($errorCode, 'Redirect loop:') === 0) {
            return __('Error:', '404-solution') . ' ' . esc_html($errorCode);
        }
        if ($errorCode === 'bad_update_request') {
            return __('Error: Bad data passed for update redirect request.', '404-solution');
        }

        return sprintf(
            /* translators: %s: the error code the redirects repository returned. */
            __('Error: Unable to update redirect data. Repository result: %s', '404-solution'),
            esc_html($errorCode)
        );
    }

    /**
     * @param string $errorMessage Underlying DB/transaction error text (per
     *     the Error visibility philosophy, surfaced rather than genericized).
     */
    private function formatSaveConditionsError(string $errorMessage): string {
        return sprintf(
            /* translators: %s: the error message the redirects repository returned. */
            __('Error: Unable to save redirect conditions. Repository result: %s', '404-solution'),
            esc_html($errorMessage)
        );
    }

    /**
     * Build the post-edit PRG redirect querystring + the source page that
     * the in-request render should target.
     *
     * @return array{source_page: string, redirect_url: string}
     */
    private function buildPostEditRedirect(RequestSource $post): array {
        // Through RedirectEditRequest's list, not a second copy of it: the read
        // side answers the same question for the back link and the hidden
        // inputs, and two lists of "which subpage is valid" drift apart.
        $source_page = $this->postedOrQueried($post, 'source_page');
        if (!ABJ404_Solution_RedirectEditRequest::isListSubpage($source_page)) {
            $source_page = ABJ404_Solution_RedirectEditRequest::DEFAULT_SUBPAGE;
        }

        $redirect_url = "?page=" . ABJ404_PP . "&subpage=" . $source_page . "&updated=1";

        $source_filter = $this->postedOrQueried($post, 'source_filter');
        if ($source_filter !== '' && $source_filter !== '0') {
            $redirect_url .= "&filter=" . urlencode($source_filter);
        }

        $source_orderby = $this->postedOrQueried($post, 'source_orderby');
        $source_order = $this->postedOrQueried($post, 'source_order');
        if ($source_orderby !== '' && $source_order !== ''
                && !($source_orderby === "url" && $source_order === "ASC")) {
            $redirect_url .= "&orderby=" . urlencode($source_orderby);
            $redirect_url .= "&order=" . urlencode($source_order);
        }

        $source_paged = $this->postedOrQueried($post, 'source_paged');
        if ($source_paged !== '' && (int)$source_paged > 1) {
            $redirect_url .= "&paged=" . urlencode($source_paged);
        }

        return array('source_page' => $source_page, 'redirect_url' => $redirect_url);
    }

    /**
     * A field the edit form carries over from the list page it was opened from: the posted value, else the one
     * on the query string, else ''.
     */
    private function postedOrQueried(RequestSource $post, string $name): string {
        return $post->line($name) ?? RequestInput::query()->line($name) ?? '';
    }

    /**
     * Resolve the admin parent script the plugin's menu page is registered
     * under. Used to build correct admin_url() after a successful edit.
     *
     * @return string
     */
    private function getMenuParentScript(): string {
        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
        return ABJ404_Solution_AdminPageUrlBuilder::pageFile(is_array($options) ? $options : array());
    }

    /**
     * @param int $droppedCount How many valid conditions were dropped for
     *     arriving past MAX_REDIRECT_CONDITIONS.
     */
    private function formatConditionsCappedNotice(int $droppedCount): string {
        return sprintf(
            /* translators: 1: number of conditions that were not saved. 2: the maximum allowed. */
            _n(
                'Note: %1$s condition was not saved. A redirect may have at most %2$s conditions.',
                'Note: %1$s conditions were not saved. A redirect may have at most %2$s conditions.',
                $droppedCount,
                '404-solution'
            ),
            number_format_i18n($droppedCount),
            number_format_i18n(self::MAX_REDIRECT_CONDITIONS)
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_EditRedirectHandler::class);
}
