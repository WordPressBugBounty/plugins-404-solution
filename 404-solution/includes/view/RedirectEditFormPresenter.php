<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Renders edit-redirect form templates and form-table rows.
 */
class ABJ404_Solution_RedirectEditFormPresenter {

    /** @var ABJ404_Solution_Functions */
    private $functions;

    /** @var ABJ404_Solution_RedirectEngineLabeler */
    private $engineLabeler;

    /**
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_RedirectEngineLabeler $engineLabeler
     */
    public function __construct($functions, ABJ404_Solution_RedirectEngineLabeler $engineLabeler) {
        $this->functions = $functions;
        $this->engineLabeler = $engineLabeler;
    }

    /**
     * Build the redirect-to autocomplete dropdown HTML from the template.
     *
     * @param string $pageTitle
     * @param string $pageIDAndType
     * @return string
     */
    public function buildRedirectToDropdownHtml(string $pageTitle, string $pageIDAndType): string {
        return $this->functions->renderTemplate($this->readTemplate('addManualRedirectPageSearchDropdown.html'), array(
            '{redirect_to_label}' => __('Redirect to', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_EMPTY}' => __('(Type a page name or an external URL)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_PAGE}' => __('(A page has been selected.)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_CUSTOM_STRING}' => __('(A custom string has been entered.)', '404-solution'),
            '{TOOLTIP_POPUP_EXPLANATION_URL}' => __('(An external URL will be used.)', '404-solution'),
            '{REDIRECT_TO_USER_FIELD_WARNING}' => '',
            '{redirectPageTitle}' => esc_attr($pageTitle),
            '{pageIDAndType}' => esc_attr($pageIDAndType),
            '{data-url}' => "admin-ajax.php?action=abj404_redirect_to_pages&includeDefault404Page=true&includeSpecial=true&nonce=" . wp_create_nonce('abj404_ajax'),
            '{required_attribute}' => 'required',
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $redirects
     * @return string
     */
    public function buildBulkUrlsRowHtml(array $redirects): string {
        $items = '';
        $itemTemplate = $this->readTemplate('redirectEditBulkUrlItem.html');
        foreach ($redirects as $bulkRedirect) {
            $bulkUrl = is_string($bulkRedirect['url'] ?? '') ? (string)($bulkRedirect['url'] ?? '') : '';
            $items .= $this->functions->str_replace('{url}', esc_html($bulkUrl), $itemTemplate);
        }

        $rowHtml = $this->readTemplate('editRedirectBulkUrls.html');
        $rowHtml = $this->functions->str_replace('{bulk_urls_label}', esc_html__('URLs to redirect', '404-solution'), $rowHtml);
        $rowHtml = $this->functions->str_replace('{bulk_count}', (string)count($redirects), $rowHtml);
        return $this->functions->str_replace('{bulk_url_items}', $items, $rowHtml);
    }

    /**
     * @param array<int, int> $ids
     * @return string
     */
    public function buildIdsMultipleHiddenInput(array $ids): string {
        $hiddenInput = $this->readTemplate('editRedirectIdsMultipleHiddenInput.html');
        return $this->functions->str_replace('{ids_multiple}', esc_attr(implode(',', $ids)), $hiddenInput);
    }

    /**
     * Build the suggestion block HTML for a captured URL's best match.
     *
     * @param array{title: string, score: int, id_and_type: string, type_label: string} $suggestion
     * @return string
     */
    public function buildSuggestionBlockHtml(array $suggestion): string {
        $bucket = $suggestion['score'] >= 75 ? 'high' : ($suggestion['score'] >= 50 ? 'medium' : 'low');
        $typeLabel = '';
        if (!empty($suggestion['type_label'])) {
            $typeLabel = $this->readTemplate('editRedirectSuggestionTypeLabel.html');
            $typeLabel = $this->functions->str_replace('{type_label}', esc_html($suggestion['type_label']), $typeLabel);
        }

        // One pass (KD-596): the post title is author-supplied data and is not re-scanned for the later tokens.
        return strtr($this->readTemplate('editRedirectSuggestionBlock.html'), array(
            '{suggestion_label}' => esc_html__('Suggested destination', '404-solution'),
            '{suggestion_title}' => esc_html($suggestion['title']),
            '{suggestion_title_attr}' => esc_attr($suggestion['title']),
            '{suggestion_type_label}' => $typeLabel,
            '{suggestion_score_bucket}' => $bucket,
            '{suggestion_score}' => esc_html((string)$suggestion['score']),
            '{suggestion_id_and_type}' => esc_attr($suggestion['id_and_type']),
            '{match_text}' => esc_html__('match', '404-solution'),
            '{accept_label}' => esc_html__('Accept Suggestion', '404-solution'),
            '{pick_different_label}' => esc_html__('Pick a Different Page', '404-solution'),
        ));
    }

    /**
     * @param string $redirectId
     * @return string
     */
    public function buildRedirectIdHiddenInput(string $redirectId): string {
        $hiddenInputs = $this->readTemplate('editRedirectIdHiddenInput.html');
        return $this->functions->str_replace('{redirect_id}', esc_attr($redirectId), $hiddenInputs);
    }

    /**
     * Build the notice shown when the edit screen was asked for redirect ids
     * that no longer have a row.
     *
     * Rendered as the stock WordPress warning notice (docs/ui-aesthetic:
     * "All four notice states share the same structural shape") because the
     * admin has done nothing wrong: the link they clicked was rendered before
     * the row was removed. The link back is what makes the dead end
     * recoverable.
     *
     * @param array<int, int> $missingIds Ids the request asked for.
     * @param string $backUrl Where the "back to the list" link points.
     * @param string $backLabel Visible text of that link.
     * @return string
     */
    public function buildMissingRedirectsNoticeHtml(array $missingIds, string $backUrl, string $backLabel): string {
        $idList = implode(', ', array_map('strval', $missingIds));
        $message = sprintf(
            /* translators: %s is a comma-separated list of redirect id numbers. */
            _n(
                'Redirect %s was not found. It may have been deleted since this page was opened.',
                'Redirects %s were not found. They may have been deleted since this page was opened.',
                count($missingIds),
                '404-solution'
            ),
            $idList
        );

        return $this->buildEditScreenNoticeHtml($message, $backUrl, $backLabel);
    }

    /**
     * Build the notice shown when the request named more redirects than one
     * edit screen may carry.
     *
     * A dead end on purpose, sharing the shape of the other two. The
     * alternative -- render the first MAX_SELECTED_IDS and say so -- leaves the
     * admin holding a partial selection whose edge they cannot see: nothing on
     * the screen tells them WHICH of their choices was dropped, and the save
     * that follows applies to the survivors. Refusing is recoverable in one
     * step (select fewer), and names both numbers so the step is obvious.
     *
     * @param int $requestedCount How many the request actually named.
     * @param int $maximum The plugin's ceiling.
     * @param string $backUrl Where the "back to the list" link points.
     * @param string $backLabel Visible text of that link.
     * @return string
     */
    public function buildTooManySelectedNoticeHtml(int $requestedCount, int $maximum,
            string $backUrl, string $backLabel): string {
        $message = sprintf(
            /* translators: 1: number of redirects the admin selected. 2: the maximum allowed. */
            __('You selected %1$s redirects. At most %2$s can be edited at once, so nothing was changed. Please select fewer and try again.', '404-solution'),
            number_format_i18n($requestedCount),
            number_format_i18n($maximum)
        );

        return $this->buildEditScreenNoticeHtml($message, $backUrl, $backLabel);
    }

    /**
     * Build the notice shown when the edit screen was reached with no usable
     * redirect id at all (no id parameter, or only zero / non-numeric ones).
     *
     * @param string $backUrl Where the "back to the list" link points.
     * @param string $backLabel Visible text of that link.
     * @return string
     */
    public function buildNoRedirectIdsNoticeHtml(string $backUrl, string $backLabel): string {
        return $this->buildEditScreenNoticeHtml(
            __('No redirect was selected to edit.', '404-solution'),
            $backUrl,
            $backLabel
        );
    }

    /**
     * Build the notice shown when a POST named redirects but its nonce no longer verifies.
     *
     * An admin who left the list open past the nonce lifetime (WordPress keeps a nonce for 24 hours) and
     * then used Edit or the bulk Edit Redirects action did nothing wrong, so the notice says what
     * WordPress's own expired-link page says (core's "The link you followed has expired." and
     * "Please try again.", kept as one sentence pair so a translation reads as one message) and offers the
     * way back, in the stock warning notice the other dead ends use. WordPress's page itself
     * (wp_nonce_ays) ends the request with a full-page wp_die(), which cannot be called from the middle
     * of an admin screen that has already printed its header.
     *
     * @param string $backUrl Where the "back to the list" link points.
     * @param string $backLabel Visible text of that link.
     * @return string
     */
    public function buildExpiredLinkNoticeHtml(string $backUrl, string $backLabel): string {
        return $this->buildEditScreenNoticeHtml(
            __('The link you followed has expired. Please try again.', '404-solution'),
            $backUrl,
            $backLabel
        );
    }

    /**
     * Shared renderer for every edit-screen dead end, so a second one cannot
     * drift into a different shape or a different severity than the first.
     *
     * @param string $message Already-translated sentence, not yet escaped.
     * @param string $backUrl Where the "back to the list" link points.
     * @param string $backLabel Visible text of that link.
     * @return string
     */
    private function buildEditScreenNoticeHtml(string $message, string $backUrl, string $backLabel): string {
        return strtr($this->readTemplate('editRedirectMissingNotice.html'), array(
            '{message}' => esc_html($message),
            '{back_url}' => esc_url($backUrl),
            '{back_label}' => esc_html($backLabel),
        ));
    }

    /**
     * Build the URL form-table row with an optional "Auto-matched by" note.
     *
     * @return string
     */
    public function buildUrlRowHtml(string $redirectUrl, string $redirectEngine): string {
        $matchedByNote = '';
        if ($redirectEngine !== '') {
            $matchedByNote = strtr($this->readTemplate('editRedirectMatchedByNote.html'), array(
                '{matched_by_label}' => esc_html__('Auto-matched by:', '404-solution'),
                '{engine_name}' => esc_html($this->engineLabeler->humanize($redirectEngine)),
            ));
        }
        // One pass (KD-596): the redirect URL is the visitor's request and must not pull the note's markup
        // into the value="..." attribute by spelling {matched_by_note}.
        $urlBody = strtr($this->readTemplate('editRedirectUrlRowBody.html'), array(
            '{url_value}' => esc_attr($redirectUrl),
            '{matched_by_note}' => $matchedByNote,
        ));
        return $this->buildFieldRowHtml('url', $this->buildRequiredLabel(__('URL', '404-solution')), $urlBody);
    }

    /**
     * Build the "regular expression" form-table row.
     *
     * @param string $isRegexChecked ' checked' or ''
     * @return string
     */
    public function buildRegexRowHtml(string $isRegexChecked): string {
        $regexLabel = __('Treat this URL as a regular expression', '404-solution');
        $body = $this->readTemplate('editRedirectRegexBody.html');
        $body = $this->functions->str_replace('{regex_label}', esc_html($regexLabel), $body);
        $body = $this->functions->str_replace('{is_regex_checked}', $isRegexChecked, $body);
        $body = $this->functions->str_replace('{regex_explain_link}', esc_html__('(Explain)', '404-solution'), $body);
        $body = $this->functions->str_replace('{regex_explain_text}', esc_html__('When checked, the text is treated as a regular expression. Note that including a bad regular expression or one that takes too long will break your website. So please use caution and test them elsewhere before trying them here. If you don\'t know what you\'re doing please don\'t use this option (as it\'s not necessary for the functioning of the plugin).', '404-solution'), $body);
        $body = $this->functions->str_replace('{regex_example_label}', esc_html__('Example:', '404-solution'), $body);
        $body = $this->functions->str_replace('{regex_example_text}', esc_html__('/events/(.+) will match any URL that begins with /events/. Use $1 in the destination to insert the captured text. Site-relative paths such as /archive/$1 and full HTTP(S) URLs are supported.', '404-solution'), $body);
        return $this->buildFieldRowHtml('is_regex_url', '&nbsp;', $body);
    }

    /**
     * Build hidden `source_*` inputs that preserve the originating list-table view.
     *
     * @return string
     */
    public function buildSourceHiddenInputs(string $sourcePage, string $filter, string $orderby, string $order, string $paged): string {
        $pairs = array(
            'source_page' => $sourcePage,
            'source_filter' => $filter,
            'source_orderby' => $orderby,
            'source_order' => $order,
            'source_paged' => $paged,
        );
        $template = $this->readTemplate('editRedirectSourceHiddenInput.html');
        $html = '';
        foreach ($pairs as $name => $value) {
            if ($value === '') {
                continue;
            }
            $line = $this->functions->str_replace('{name}', esc_attr($name), $template);
            $line = $this->functions->str_replace('{value}', esc_attr($value), $line);
            $html .= $line;
        }
        return $html;
    }

    /**
     * Build the back-to-list cancel URL with preserved filter/orderby/order params.
     *
     * @return string
     */
    public function buildCancelUrl(string $sourcePage, string $filter, string $orderby, string $order): string {
        $url = '?page=' . ABJ404_PP;
        $pairs = array(
            'subpage' => $sourcePage,
            'filter' => $filter,
            'orderby' => $orderby,
            'order' => $order,
        );
        foreach ($pairs as $name => $value) {
            if ($value === '') {
                continue;
            }
            // rawurlencode, matching AdminPageUrlBuilder, AdminPaginationLinks
            // and AdminTableColumnHeaders. These are URL COMPONENTS: the filter
            // is free text an admin typed into the list search box, and
            // unencoded 'x&subpage=abj404_options' makes Cancel navigate to a
            // screen nobody chose, because PHP takes the last value for a
            // repeated parameter. esc_attr() does not help -- it escapes HTML
            // and leaves '&' and '=' untouched -- and neither does the esc_url()
            // the caller wraps this in, which validates a URL rather than
            // deciding which '&' the author meant as a separator.
            $url .= '&' . $name . '=' . rawurlencode($value);
        }
        return $url;
    }

    /**
     * Build the Advanced Options section HTML using the template.
     *
     * @param string $startDate ISO date for "Active From", or empty.
     * @param string $endDate ISO date for "Active Until", or empty.
     * @param string $conditionsHtml Already-rendered conditions section.
     * @param bool $isOpen Whether the details element starts open.
     * @return string
     */
    public function buildAdvancedOptionsHtml(string $startDate, string $endDate, string $conditionsHtml, bool $isOpen, ?string $queryMode = null, bool $showQueryMode = true): string {
        $labels = array('default' => __('Routing parameters, pass query (default)', '404-solution'), 'exact' => __('Exact URL, pass query', '404-solution'), 'ignore' => __('Routing parameters, discard query', '404-solution'), 'pass' => __('Path only, pass query', '404-solution'));
        // One pass (KD-596): the stored dates and the conditions markup are never re-scanned for tokens.
        $slots = array(
            '{query_mode_label}' => esc_html__('Query strings', '404-solution'),
            '{query_mode_hidden}' => $showQueryMode ? '' : ' hidden',
            '{query_mode_disabled}' => $showQueryMode ? '' : ' disabled',
            '{advanced_options_label}' => esc_html__('Advanced Options', '404-solution'),
            '{open_attr}' => $isOpen ? ' open' : '',
            '{start_date_label}' => esc_html__('Active From (optional)', '404-solution'),
            '{start_date_value}' => esc_attr($startDate),
            '{start_date_help}' => esc_html__('Leave blank to activate immediately', '404-solution'),
            '{end_date_label}' => esc_html__('Active Until (optional)', '404-solution'),
            '{end_date_value}' => esc_attr($endDate),
            '{end_date_help}' => esc_html__('Leave blank to never expire', '404-solution'),
            '{conditions_section}' => $conditionsHtml,
        );
        foreach ($labels as $mode => $label) {
            $slots['{query_mode_' . $mode . '_label}'] = esc_html($label);
            $slots['{query_mode_' . $mode . '_selected}'] = ($queryMode ?? 'default') === $mode ? ' selected' : '';
        }
        return strtr($this->readTemplate('editRedirectAdvancedOptions.html'), $slots);
    }

    /**
     * @return string
     */
    public function buildRequiredLabel(string $baseLabel): string {
        $html = $this->readTemplate('editRedirectRequiredLabelSuffix.html');
        $html = $this->functions->str_replace('{base_label}', esc_html($baseLabel), $html);
        return $this->functions->str_replace('{required_label}', esc_html__('(Required)', '404-solution'), $html);
    }

    /**
     * Build a single form-table row using the field-row template.
     *
     * @param string $fieldId Form-control id used in the label's `for` attribute.
     * @param string $labelHtml Already-escaped label HTML.
     * @param string $bodyHtml Already-built input/markup for the td cell.
     * @return string
     */
    public function buildFieldRowHtml(string $fieldId, string $labelHtml, string $bodyHtml): string {
        $row = $this->readTemplate('editRedirectFieldRow.html');
        $row = $this->functions->str_replace('{field_id}', esc_attr($fieldId), $row);
        $row = $this->functions->str_replace('{field_label}', $labelHtml, $row);
        return $this->functions->str_replace('{field_body}', $bodyHtml, $row);
    }

    /**
     * @return string
     */
    public function buildManualPickerWrapperHtml(string $hiddenClass, string $innerHtml): string {
        $redirectToBody = $this->readTemplate('editRedirectManualPickerWrapper.html');
        $redirectToBody = $this->functions->str_replace('{hidden_class}', $hiddenClass, $redirectToBody);
        return $this->functions->str_replace('{inner_html}', $innerHtml, $redirectToBody);
    }

    /**
     * @param array<string, string> $parts
     * @return string
     */
    public function buildShellHtml(array $parts): string {
        $shell = $this->readTemplate('editRedirectFormShell.html');
        foreach ($parts as $placeholder => $value) {
            $shell = $this->functions->str_replace($placeholder, $value, $shell);
        }
        return $shell;
    }

    /**
     * @param string $name
     * @return string
     */
    private function readTemplate(string $name): string {
        return ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/' . $name);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectEditFormPresenter::class);
}
