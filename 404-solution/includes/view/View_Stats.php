<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Statistics dashboard rendering from published counts and cached link results.
 */
class ABJ404_Solution_View_Stats extends ABJ404_Solution_ViewComponent {


    /**
     * Load an HTML template from includes/html/ as a string.
     *
     * Centralized so every section of this class loads templates the same
     * way. Returns the raw template contents; callers perform their own
     * placeholder substitution via Functions::str_replace().
     *
     * @param string $name Filename relative to includes/html/.
     * @return string
     */
    private function tpl($name) {
        return (string)ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/' . $name);
    }

    /**
     * Output the hidden config for stale-while-refresh stats snapshots.
     *
     * @param array{data:array<string,mixed>,hash:string,refreshed_at?:mixed,state?:string,error?:array{code:int|string,message:string}} $statsSnapshot
     * @return void
     */
    private function echoStatsRefreshConfig(array $statsSnapshot) {
        $statsHash = $statsSnapshot['hash'];
        $statsSnapshotAt = is_scalar($statsSnapshot['refreshed_at'] ?? null) ? intval($statsSnapshot['refreshed_at']) : 0;
        $statsServerNow = intval(ABJ404_Solution_ServiceLocator::clock()->now());

        $refresh = $this->tpl('viewStatsRefreshConfig.html');
        $hasPublication = !empty($statsSnapshot['data']);
        $refresh = $this->f->str_replace('{display_style}', $hasPublication ? 'display:none' : '', $refresh);
        $status = $hasPublication ? '' : __('Loading...', '404-solution');
        if (($statsSnapshot['state'] ?? '') === 'unavailable' && isset($statsSnapshot['error'])) {
            $status = $statsSnapshot['error']['message'] . ' (' . (string)$statsSnapshot['error']['code'] . ')';
        }
        $refresh = $this->f->str_replace('{refresh_status}', esc_html($status), $refresh);
        $refresh = $this->f->str_replace('{refresh_nonce}', esc_attr(wp_create_nonce('abj404_refreshStatsDashboard')), $refresh);
        $refresh = $this->f->str_replace('{current_hash}', esc_attr($statsHash), $refresh);
        $refresh = $this->f->str_replace('{available_text}', esc_attr(__('Refresh available', '404-solution')), $refresh);
        $refresh = $this->f->str_replace('{snapshot_at}', esc_attr((string)$statsSnapshotAt), $refresh);
        $refresh = $this->f->str_replace('{server_now}', esc_attr((string)$statsServerNow), $refresh);
        $refresh = $this->f->str_replace('{generation}', esc_attr((string)($statsSnapshot['generation'] ?? '')), $refresh);
        $refresh = $this->f->str_replace('{snapshot_state}', esc_attr((string)($statsSnapshot['state'] ?? 'ready')), $refresh);
        ABJ404_Solution_AdminOutput::emit($refresh);
    }

    /** Render the dashboard from the existing publication and show refresh status. */
    function outputAdminStatsPage(): void {
        $statsSnapshot = $this->statsRepository->getStatsDashboardSnapshot(true);
        $statsData = $statsSnapshot['data'];

        ABJ404_Solution_AdminOutput::emit(strtr($this->tpl('viewStatsPageHeader.html'), array(
            '{title}' => esc_html__('Statistics', '404-solution'),
            '{expand_all}' => esc_html__('Expand All', '404-solution'),
        )));
        $this->echoStatsRefreshConfig($statsSnapshot);
        ABJ404_Solution_AdminOutput::emit($this->tpl('viewStatsFlowLayoutOpen.html'));

        $this->echoTrendsSection();
        // Unknown counts stay absent until the background refresh publishes them.
        if (!empty($statsData)) {
            $this->echoPeriodicStatsCards($statsData);
            $this->echoRedirectStatsCard($statsData);
            $this->echoCapturedStatsCard($statsData);
            $this->echoConfidenceDistributionSection($statsData);
        }
        $this->echoBrokenInternalLinksSection();
        ABJ404_Solution_AdminOutput::emit($this->tpl('viewStatsPageFooter.html'));
    }

    /** @param array<string,mixed> $statsData Published dashboard counters. */
    private function echoRedirectStatsCard(array $statsData): void {
        $counts = is_array($statsData['redirects'] ?? null) ? $statsData['redirects'] : array();
        $simple = ABJ404_Solution_ServiceLocator::get('settings_mode_preference')->getMode() === 'simple';
        $series = array(
            'redirect' => array($simple ? __('Automatic Permanent Redirects', '404-solution')
                : __('Automatic 301 Redirects', '404-solution'), intval($counts['auto301'] ?? 0)),
            'auto-temp' => array($simple ? __('Automatic Temporary Redirects', '404-solution')
                : __('Automatic 302 Redirects', '404-solution'), intval($counts['auto302'] ?? 0)),
            'capture' => array($simple ? __('Manual Permanent Redirects', '404-solution')
                : __('Manual 301 Redirects', '404-solution'), intval($counts['manual301'] ?? 0)),
            'manual-temp' => array($simple ? __('Manual Temporary Redirects', '404-solution')
                : __('Manual 302 Redirects', '404-solution'), intval($counts['manual302'] ?? 0)),
            'unscored' => array(__('Trashed Redirects', '404-solution'), intval($counts['trashed'] ?? 0)),
        );
        $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
            'stats-redirects', 'abj404-redirectStats', __('Redirects', '404-solution'),
            $this->compositionRing($series, __('Total Redirects', '404-solution')), true, ''
        ));
    }

    /** @param array<string,mixed> $statsData Published dashboard counters. */
    private function echoCapturedStatsCard(array $statsData): void {
        $counts = is_array($statsData['captured'] ?? null) ? $statsData['captured'] : array();
        $series = array(
            'not-found' => array(__('Captured URLs', '404-solution'), intval($counts['captured'] ?? 0)),
            'medium' => array(__('Ignored 404 URLs', '404-solution'), intval($counts['ignored'] ?? 0)),
            'unscored' => array(__('Trashed URLs', '404-solution'), intval($counts['trashed'] ?? 0)),
        );
        $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
            'stats-captured', 'abj404-capturedStats', __('Captured URLs', '404-solution'),
            $this->compositionRing($series, __('Total URLs', '404-solution')), true, ''
        ));
    }

    /** @param array<string,array{0:string,1:int}> $series Display label and count keyed by palette color. */
    private function compositionRing(array $series, string $totalLabel): string {
        $counts = array_column($series, 1);
        $total = array_sum($counts);
        $config = ABJ404_Solution_JsonResponseEncoder::encode(array(
            'labels' => array_column($series, 0),
            'counts' => $counts,
            'colors' => array_keys($series),
        ))->json();

        return strtr($this->tpl('viewStatsCompositionRing.html'), array(
            '{config}' => esc_attr($config),
            '{total}' => esc_html(number_format_i18n($total)),
            '{total_label}' => esc_html($totalLabel),
            '{rows}' => $this->compositionRows($series, $total),
        ));
    }

    /** @param array<string,array{0:string,1:int}> $series Display label and count keyed by palette color. */
    private function compositionRows(array $series, int $total): string {
        $tpl = $this->tpl('viewStatsBreakdownRow.html');
        $rows = '';
        foreach ($series as $color => list($label, $count)) {
            $share = $total > 0 ? number_format_i18n($count / $total * 100, 1) . '%' : '';
            $rows .= strtr($tpl, array(
                '{color}' => esc_attr($color),
                '{label}' => esc_html($label),
                '{count}' => esc_html(number_format_i18n($count)),
                '{share}' => esc_html($share),
            ));
        }
        return $rows;
    }

    /** @param array<string,array{0:string,1:int}> $series Display label and count keyed by palette color. */
    private function confidenceSegments(array $series, int $denominator): string {
        $tpl = $this->tpl('viewStatsStackSegment.html');
        $segments = '';
        foreach ($series as $color => list($label, $count)) {
            if ($count <= 0 || $denominator <= 0) {
                continue;
            }
            $segments .= strtr($tpl, array(
                '{color}' => esc_attr($color),
                '{width}' => esc_attr($this->barWidth($count, $denominator)),
                '{hint}' => esc_attr($label . ': ' . number_format_i18n($count)),
            ));
        }
        return $segments;
    }

    /** A shared, zero-based scale for bars within each displayed group. */
    private function barWidth(int $count, int $maximum): string {
        return number_format(max(0, $count) * 100 / max($maximum, 1), 5, '.', '');
    }

    /** @param array<string,mixed> $statsData Published dashboard counters. */
    private function echoPeriodicStatsCards(array $statsData): void {
        $payload = is_array($statsData['periods'] ?? null) ? $statsData['periods'] : array();
        $titles = array(
            'today' => __("Today's Stats", '404-solution'), 'month' => __('This Month', '404-solution'),
            'year' => __('This Year', '404-solution'), 'all' => __('All Stats', '404-solution'),
        );
        $labels = array(
            'disp404' => __('Page Not Found Displayed', '404-solution'),
            'distinct404' => __('Unique Page Not Found URLs', '404-solution'),
            'visitors404' => __('Unique Page Not Found Visitors', '404-solution'),
            'refer404' => __('Unique Page Not Found Referrers', '404-solution'),
            'redirected' => __('Hits Redirected', '404-solution'),
            'distinctredirected' => __('Unique URLs Redirected', '404-solution'),
            'distinctvisitors' => __('Unique Redirected Visitors', '404-solution'),
            'distinctrefer' => __('Unique Redirected Referrers', '404-solution'),
        );
        $periods = array();
        foreach (array_keys($titles) as $key) {
            $counts = is_array($payload[$key] ?? null) ? $payload[$key] : array();
            foreach ($labels as $measure => $label) {
                $periods[$key][$measure] = intval($counts[$measure] ?? 0);
            }
        }
        $activity = strtr($this->tpl('viewStatsActivity.html'), array(
            '{title}' => esc_html__('Activity by period', '404-solution'),
            '{scale}' => esc_html__('Each period uses its own scale. All bars start at zero.', '404-solution'),
            '{not_found}' => esc_html__('Page Not Found', '404-solution'),
            '{redirected}' => esc_html__('Redirected', '404-solution'),
        ));
        ABJ404_Solution_AdminOutput::emit($activity);
        $index = 0;
        foreach ($titles as $key => $title) {
            $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
                'stats-periodic-' . $index, 'abj404-stats' . $index, $title,
                $this->periodBars($periods[$key], $labels), true, ''
            ));
            $index++;
        }
        ABJ404_Solution_AdminOutput::emit($this->periodDetails($periods, $titles, $labels));
    }

    /**
     * @param array<string,int> $counts Counts in the same order as the labels.
     * @param array<string,string> $labels Exact statistic names.
     */
    private function periodBars(array $counts, array $labels): string {
        $measures = array(
            array(__('Hits', '404-solution'), 'disp404', 'redirected'),
            array(__('Unique URLs', '404-solution'), 'distinct404', 'distinctredirected'),
            array(__('Unique Visitors', '404-solution'), 'visitors404', 'distinctvisitors'),
            array(__('Unique Referrers', '404-solution'), 'refer404', 'distinctrefer'),
        );
        $maximum = max(array_merge(array(0), $counts));
        $tpl = $this->tpl('statsPeriodicBox.html');
        $bars = '';
        foreach ($measures as list($measure, $notFound, $redirected)) {
            $notFoundValue = number_format_i18n($counts[$notFound]);
            $redirectedValue = number_format_i18n($counts[$redirected]);
            $bars .= strtr($tpl, array(
                '{measure}' => esc_html($measure),
                '{not_found_label}' => esc_html($labels[$notFound]),
                '{not_found}' => esc_html($notFoundValue),
                '{not_found_width}' => esc_attr($this->barWidth($counts[$notFound], $maximum)),
                '{not_found_hint}' => esc_attr($labels[$notFound] . ': ' . $notFoundValue),
                '{redirected_label}' => esc_html($labels[$redirected]),
                '{redirected}' => esc_html($redirectedValue),
                '{redirected_width}' => esc_attr($this->barWidth($counts[$redirected], $maximum)),
                '{redirected_hint}' => esc_attr($labels[$redirected] . ': ' . $redirectedValue),
            ));
        }
        return $bars;
    }

    /**
     * @param array<string,array<string,int>> $periods Exact snapshot counts.
     * @param array<string,string> $titles Period titles.
     * @param array<string,string> $labels Statistic names.
     */
    private function periodDetails(array $periods, array $titles, array $labels): string {
        $tpl = $this->tpl('viewStatsPeriodRow.html');
        $rows = '';
        foreach ($labels as $key => $label) {
            $rows .= strtr($tpl, array(
                '{label}' => esc_html($label),
                '{today}' => esc_html(number_format_i18n($periods['today'][$key])),
                '{month}' => esc_html(number_format_i18n($periods['month'][$key])),
                '{year}' => esc_html(number_format_i18n($periods['year'][$key])),
                '{all}' => esc_html(number_format_i18n($periods['all'][$key])),
            ));
        }
        return strtr($this->tpl('viewStatsPeriodDetails.html'), array(
            '{exact_values}' => esc_html__('Exact values', '404-solution'),
            '{today}' => esc_html($titles['today']),
            '{month}' => esc_html($titles['month']),
            '{year}' => esc_html($titles['year']),
            '{all}' => esc_html($titles['all']),
            '{rows}' => $rows,
        ));
    }

    /**
     * Show score bands from the publication and the coverage of that distribution.
     * @param mixed $statsData Dashboard publication; legacy snapshots can omit confidence.
     */
    public function echoConfidenceDistributionSection($statsData = array()): void {
        $bands = is_array($statsData) ? ($statsData['confidence'] ?? null) : null;
        if (!is_array($bands)) {
            return;
        }
        $counts = array();
        foreach (array('total', 'high', 'medium', 'low', 'manual') as $key) {
            $value = $bands[$key] ?? 0;
            if (!is_numeric($value) || $value < 0) {
                return;
            }
            $counts[$key] = (int)$value;
        }

        $scored = $counts['high'] + $counts['medium'] + $counts['low'];
        $composition = array(
            'high' => array(__('High (≥80%)', '404-solution'), $counts['high']),
            'medium' => array(__('Medium (50% to below 80%)', '404-solution'), $counts['medium']),
            'low' => array(__('Low (<50%)', '404-solution'), $counts['low']),
        );
        $coverage = array(
            'redirect' => array(__('Scored', '404-solution'), $scored),
            'unscored' => array(__('No score', '404-solution'), $counts['manual']),
        );
        $average = $bands['avg'] ?? null;
        $averageLabel = is_numeric($average)
            /* translators: %s: average confidence score as a percentage. */
            ? sprintf(__('Avg confidence: %s%%', '404-solution'), number_format_i18n((float)$average, 1))
            : '';
        $content = strtr($this->tpl('viewStatsConfidenceDistribution.html'), array(
            '{avg_label}' => esc_html($averageLabel),
            /* translators: %s: number of rows with a confidence score. */
            '{composition_label}' => esc_html(sprintf(__('Share of %s scored rows', '404-solution'), number_format_i18n($scored))),
            /* translators: %s: number of active rows, scored and unscored. */
            '{coverage_label}' => esc_html(sprintf(__('Share of all %s active rows', '404-solution'), number_format_i18n($counts['total']))),
            '{composition_segments}' => $this->confidenceSegments($composition, $scored),
            '{coverage_segments}' => $this->confidenceSegments($coverage, $counts['total']),
            '{composition_rows}' => $this->compositionRows($composition, $scored),
            '{coverage_rows}' => $this->compositionRows($coverage, $counts['total']),
            '{definition}' => esc_html__('No score means the row has no saved confidence, as with manual redirects or unmatched 404s. A score of 0% counts as Low.', '404-solution'),
        ));
        $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
            'stats-confidence', 'abj404-confidenceSection', __('Match Confidence', '404-solution'),
            $content, true, ''
        ));
    }

    /**
     * Output the Trends (time-series charts) section on the Stats page.
     * @return void
     */
    public function echoTrendsSection() {
        $trendNonce = wp_create_nonce('abj404_trendData');
        $ajaxUrl = admin_url('admin-ajax.php');

        $label7d  = esc_html__('7 days', '404-solution');
        $label30d = esc_html__('30 days', '404-solution');
        $label90d = esc_html__('90 days', '404-solution');

        // Trend chart rendering moved to includes/js/statsTrends.js. We emit a
        // small JSON config carrier; the external JS reads ajaxUrl/nonce/labels
        // from #abj404-trends-config's data attribute.
        $labels = array(
            'label404'      => __('404 Hits per Day', '404-solution'),
            'labelRedirect' => __('Redirects per Day', '404-solution'),
            'labelCapture'  => __('New Captures per Day', '404-solution'),
        );
        $trendsConfig = ABJ404_Solution_JsonResponseEncoder::encode(array(
            'ajaxUrl' => $ajaxUrl, 'nonce' => $trendNonce,
        ) + $labels)->json();

        $trendsContent = strtr($this->tpl('viewStatsTrendsSection.html'), array(
            '{period_aria_label}' => esc_attr__('Period', '404-solution'),
            '{label_7d}' => $label7d,
            '{label_30d}' => $label30d,
            '{label_90d}' => $label90d,
            '{loading_text}' => esc_html__('Loading chart data...', '404-solution'),
            '{error_text}' => esc_html__('Could not load chart data.', '404-solution'),
            '{trends_config}' => esc_attr($trendsConfig),
            '{exact_values}' => esc_html__('Exact values', '404-solution'),
            '{date}' => esc_html__('Date', '404-solution'),
            '{hits}' => esc_html($labels['label404']),
            '{redirects}' => esc_html($labels['labelRedirect']),
            '{captures}' => esc_html($labels['labelCapture']),
            '{series_note}' => esc_html__('Dates are in UTC. The New Captures series uses the same daily count as 404 Hits.', '404-solution'),
        ));

        $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
            'stats-trends',
            'abj404-trendsSection',
            __('Trend Analytics', '404-solution'),
            $trendsContent,
            false,
            ''
        ));
    }

    /**
     * Output the Broken Internal Links section on the Stats page (if results are cached).
     * @return void
     */
    public function echoBrokenInternalLinksSection() {
        if (!class_exists('ABJ404_Solution_InternalLinkScanner')) {
            return;
        }

        $scanner = new ABJ404_Solution_InternalLinkScanner();
        $results = $scanner->getCachedResults();

        if ($results === false || !is_array($results)) {
            // No cached results yet — nothing to show.
            return;
        }

        if (empty($results)) {
            $content = $this->tpl('viewStatsBrokenLinksEmpty.html');
            $content = $this->f->str_replace('{empty_text}', esc_html__('No broken internal links found.', '404-solution'), $content);
        } else {
            $postCount = count(array_unique(array_column($results, 'post_id')));
            $rowLinkedTpl = $this->tpl('viewStatsBrokenLinksRowLinked.html');
            $rowPlainTpl  = $this->tpl('viewStatsBrokenLinksRowPlain.html');
            $hitsTpl = $this->tpl('viewStatsBrokenLinksHits.html');
            $maximum = max(array_merge(array(0), array_map('intval', array_column($results, 'hit_count'))));
            $rowsHtml = '';
            foreach ($results as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $postTitle = (string)$item['post_title'];
                $brokenUrl = (string)$item['broken_url'];
                $hitCount  = intval($item['hit_count']);
                $postId    = intval($item['post_id']);
                $editLink  = ($postId > 0) ? get_edit_post_link($postId) : '';
                $rowsHtml .= strtr($editLink ? $rowLinkedTpl : $rowPlainTpl, array(
                    '{edit_link}' => $editLink ? esc_url($editLink) : '',
                    '{post_title}' => esc_html($postTitle),
                    '{broken_url}' => esc_html($brokenUrl),
                    '{hits}' => strtr($hitsTpl, array(
                        '{count}' => esc_html(number_format_i18n($hitCount)),
                        '{width}' => esc_attr($this->barWidth($hitCount, $maximum)),
                    )),
                ));
            }
            $summary = esc_html(sprintf(
                /* translators: 1: number of broken links, 2: number of posts/pages */
                __('Found %1$d broken internal link(s) across %2$d post(s)/page(s).', '404-solution'),
                count($results),
                $postCount
            ));
            $content = $this->tpl('viewStatsBrokenLinksTable.html');
            $content = $this->f->str_replace('{summary_text}', $summary, $content);
            $content = $this->f->str_replace('{th_post}', esc_html__('Post/Page', '404-solution'), $content);
            $content = $this->f->str_replace('{th_broken_url}', esc_html__('Broken URL', '404-solution'), $content);
            $content = $this->f->str_replace('{th_hits}', esc_html__('404 Hits', '404-solution'), $content);
            $content = $this->f->str_replace('{rows}', $rowsHtml, $content);
        }

        $this->adminChrome->echoOptionsSection(new ABJ404_Solution_OptionsSectionView(
            'stats-broken-links',
            'abj404-brokenLinksSection',
            __('Broken Internal Links', '404-solution'),
            $content,
            true,
            ''
        ));
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_View_Stats::class);
}
