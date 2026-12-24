<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Renders the "Linked from" expandable internal-source-evidence panel for a
 * captured 404 URL row: looks up which published pages/posts link to a
 * visitor-visible 404 URL, and builds the trigger button + expandable panel
 * HTML for each row. Extracted from View_CapturedURLsTable because internal
 * source-evidence lookup and rendering is a distinct responsibility from the
 * rest of the row's presentation formatting.
 */
class ABJ404_Solution_CapturedSourceEvidenceRenderer {

    /** @var ABJ404_Solution_Functions */
    private $f;

    public function __construct(ABJ404_Solution_Functions $functions) {
        $this->f = $functions;
    }

    private function tpl(string $name): string {
        $raw = ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/' . $name, false);
        return rtrim((string)$raw, "\n");
    }

    /**
     * Single-pass render: a page title or URL bound into one slot is never rescanned by a later key.
     *
     * @param array<string,string> $vars
     */
    private function fillTpl(string $name, array $vars): string {
        return $this->f->renderTemplate($this->tpl($name), $vars);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    public function evidenceByVisibleUrl(array $rows): array {
        $urls = array();
        foreach ($rows as $row) {
            if (isset($row['url']) && is_string($row['url']) && $row['url'] !== '') {
                $urls[] = $row['url'];
            }
        }
        if (empty($urls)) {
            return array();
        }

        $repo = $this->internalSourceEvidenceRepository();
        if (!is_object($repo) || !method_exists($repo, 'getEvidenceForCapturedUrls')) {
            return array();
        }
        $evidence = $repo->getEvidenceForCapturedUrls($urls, 5);
        if (!is_array($evidence)) {
            return array();
        }

        $typedEvidence = array();
        foreach ($evidence as $url => $rowEvidence) {
            if (is_string($url) && is_array($rowEvidence)) {
                // The service is resolved by name, so its rows are only known
                // to be arrays; a row is an evidence record of named fields.
                $typedEvidence[$url] = array_filter($rowEvidence, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }
        return $typedEvidence;
    }

    /** @return mixed */
    private function internalSourceEvidenceRepository() {
        return ABJ404_Solution_ServiceLocator::get('internal_source_evidence_repository');
    }

    /**
     * @param array<string, mixed> $evidence
     * @return array{trigger:string,panel:string}
     */
    public function htmlFor(string $rowId, array $evidence): array {
        $sourceCount = ABJ404_Solution_ExactInteger::readOr(
            $evidence['source_count'] ?? null,
            0,
            0
        );
        $sources = isset($evidence['sources']) && is_array($evidence['sources']) ? $evidence['sources'] : array();
        if ($sourceCount <= 0 || empty($sources)) {
            return array('trigger' => '', 'panel' => '');
        }

        $panelId = 'abj404-source-panel-' . sanitize_key($rowId);
        $trigger = $this->fillTpl('capturedSourceTrigger.html', array(
            '{panel_id}' => esc_attr($panelId),
            '{row_id}' => esc_attr($rowId),
            /* translators: %d: number of recorded sources. */
            '{trigger_label}' => esc_html(sprintf(__('Sources (%d)', '404-solution'), $sourceCount)),
        ));

        $sourceRows = '';
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $sourceRows .= $this->sourceRowHtml($source);
        }
        if ($sourceRows === '') {
            return array('trigger' => '', 'panel' => '');
        }

        $displayedCount = ABJ404_Solution_ExactInteger::readOr(
            $evidence['displayed_source_count'] ?? null,
            0,
            count($sources)
        );
        $truncation = '';
        if ($sourceCount > $displayedCount) {
            $truncation = $this->fillTpl('capturedSourceTruncation.html', array(
                /* translators: %1$d: sources shown. %2$d: total sources. */
                '{truncation_text}' => esc_html(sprintf(__('Showing %1$d of %2$d sources.', '404-solution'), $displayedCount, $sourceCount)),
            ));
        }

        $panel = $this->fillTpl('capturedSourcesPanel.html', array(
            '{panel_id}' => esc_attr($panelId),
            '{heading}' => esc_html__('Linked from', '404-solution'),
            '{source_rows}' => $sourceRows,
            '{truncation}' => $truncation,
        ));

        return array('trigger' => $trigger, 'panel' => $panel);
    }

    /** @param array<array-key, mixed> $source */
    private function sourceRowHtml(array $source): string {
        $title = isset($source['post_title']) && is_scalar($source['post_title']) ? trim((string)$source['post_title']) : '';
        $referrerUrl = isset($source['referrer_url']) && is_scalar($source['referrer_url']) ? (string)$source['referrer_url'] : '';
        $label = $title !== '' ? $title : $referrerUrl;
        $postId = ABJ404_Solution_ExactInteger::readOr($source['post_id'] ?? null, 0, 0);

        return $this->fillTpl('capturedSourcesRow.html', array(
            '{source_label}' => esc_html($label),
            '{hit_count}' => esc_html((string)ABJ404_Solution_ExactInteger::readOr(
                $source['hit_count'] ?? null,
                0,
                0
            )),
            '{edit_link}' => $this->editLinkHtml($postId),
        ));
    }

    /**
     * Builds the "Edit" admin link for a resolved source post, gated on the
     * current user's edit capability for that specific post.
     *
     * Authorization (current_user_can()) and edit-link construction
     * (get_edit_post_link()) live here -- the caller that renders
     * source-evidence rows -- rather than in
     * ABJ404_Solution_InternalSourceEvidenceRepository, which is a
     * data-access repository and must return only raw post_id/post_title
     * data (CLAUDE.md "Strict layer separation"; c308).
     */
    private function editLinkHtml(int $postId): string {
        if ($postId <= 0) {
            return '';
        }
        if (!function_exists('current_user_can') || !current_user_can('edit_post', $postId)) {
            return '';
        }
        if (!function_exists('get_edit_post_link')) {
            return '';
        }
        $editUrl = (string)get_edit_post_link($postId);
        if ($editUrl === '') {
            return '';
        }

        return $this->fillTpl('capturedSourceEditLink.html', array(
            '{edit_url}' => esc_url($editUrl),
            '{edit_label}' => esc_html__('Edit', '404-solution'),
        ));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CapturedSourceEvidenceRenderer::class);
}
