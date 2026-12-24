<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Proactive Internal Link Scanner.
 *
 * Scans published post/page content for broken internal links — links whose
 * relative path matches a URL captured as a 404 in the plugin's redirect table.
 *
 * No HTTP requests are made: this is entirely database + post_content inspection.
 * @phpstan-type MaintenanceBuild array{pass_id:non-empty-string,after_id:non-negative-int,results:array<int,array{post_id:positive-int,post_title:string,broken_url:string,hit_count:0}>,pending_post?:array{id:positive-int,title:string,hrefs:array<int,string>}}
 */
class ABJ404_Solution_InternalLinkScanner {

    /** Transient key used to cache scan results. */
    const TRANSIENT_KEY = 'abj404_broken_links_scan';

    /** Cache TTL in seconds (6 hours). */
    const CACHE_TTL = 21600;

    /** Maximum posts to inspect in a single batch to guard large sites. */
    const BATCH_LIMIT = 1000;

    /** Page size for streaming captured-404 URLs out of the redirects table. */
    const CAPTURED_URL_PAGE_SIZE = 1000;

    /**
     * Scan all published posts/pages for broken internal links.
     *
     * Broken = URL appears in the captured-404 list (status = ABJ404_STATUS_CAPTURED,
     * disabled = 0).  External links are ignored.
     *
     * @return array<int, array{post_id: int, post_title: string, broken_url: string, hit_count: int}>
     */
    public function scanForBrokenLinks(): array {
        // 1. Collect captured 404 URLs from the redirects table.
        $capturedUrls = $this->getCapturedUrlSet();
        if (empty($capturedUrls)) {
            return array();
        }

        // 2. Get published posts/pages in batches (guard against very large sites).
        $siteHomeUrl = function_exists('home_url') ? (string)home_url() : '';
        $results = array();
        $offset = 0;

        do {
            $posts = $this->fetchPublishedPosts($offset, self::BATCH_LIMIT);
            if (empty($posts)) {
                break;
            }

            foreach ($posts as $post) {
                // Boundary normalizer: WP_Post shape-probing lives in the VO.
                $ref = ABJ404_Solution_PostRef::fromWpPost($post);
                if ($ref === null) {
                    continue;
                }
                $content   = $ref->getContent();
                $postId    = $ref->getId();
                $postTitle = $ref->getTitle();

                if ($content === '') {
                    continue;
                }

                // Extract all href values.
                preg_match_all('/href=["\']([^"\']+)["\']/', $content, $matches);
                $hrefs = $matches[1];

                foreach ($hrefs as $href) {
                    $href = trim($href);
                    if ($href === '') {
                        continue;
                    }

                    // Normalize: strip the home_url prefix to get a relative path.
                    $relative = $this->normalizeToRelative($href, $siteHomeUrl);

                    // Skip purely external links (those we could not strip to a relative path).
                    if ($relative === null) {
                        continue;
                    }

                    // Check if this relative path is a captured 404: the same page, whichever trailing-slash
                    // spelling or letter case the link or the captured row uses.
                    $pageKey = ABJ404_Solution_RedirectPageSpelling::pageKey($relative);
                    if (!isset($capturedUrls[$pageKey])) {
                        continue;
                    }

                    $results[] = array(
                        'post_id'    => $postId,
                        'post_title' => $postTitle,
                        'broken_url' => $relative,
                        'hit_count'  => $capturedUrls[$pageKey],
                    );
                }
            }

            $offset += count($posts);
        } while (count($posts) >= self::BATCH_LIMIT);

        return $results;
    }

    /**
     * Run a scan and cache results in a transient with a 6-hour TTL.
     * Called nightly by the maintenance cron.
     * @return void
     */
    public function runNightlyScan(): void {
        $results = $this->scanForBrokenLinks();
        // allow-cache-empty: Empty array is a valid successful "no broken links found" scan result.
        set_transient(self::TRANSIENT_KEY, $results, self::CACHE_TTL);
    }

    /** One private build belongs to the existing maintenance pass. */
    private const MAINTENANCE_BUILD_OPTION = 'abj404_internal_link_scan_build';
    private const MAINTENANCE_PAGE_SIZE = 50;

    /**
     * Advance the existing nightly scan without exposing a partial result.
     * @return array{complete:bool,progressed:bool,failure?:string}
     */
    public function runMaintenanceScan(string $passId, float $deadline): array {
        if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) { return ['complete' => false, 'progressed' => false]; }
        $stored = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::MAINTENANCE_BUILD_OPTION);
        if ($stored['status'] === 'failed') { return $this->maintenanceFailure('Internal link build read failed'); }
        $build = ['pass_id' => $passId, 'after_id' => 0, 'results' => []];
        if ($stored['status'] === 'found') {
            $saved = maybe_unserialize($stored['value']);
            if ($this->validMaintenanceBuild($saved) && $saved['pass_id'] === $passId) { $build = $saved; }
        }
        $processed = 0;
        $complete = false;
        if (isset($build['pending_post'])) {
            $finished = $this->maintenancePostChunk($build['pending_post'], $build['results'], $deadline);
            if ($finished === null) { return $this->maintenanceFailure('Internal link redirect read failed'); }
            $processed = 1;
            if ($finished) {
                $build['after_id'] = $build['pending_post']['id'];
                unset($build['pending_post']);
            }
        } else {
            $posts = $this->maintenancePosts($build['after_id']);
            if ($posts === null) { return $this->maintenanceFailure('Internal link post read failed'); }
            foreach ($posts as $post) {
                if ($processed > 0 && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) { break; }
                $build['pending_post'] = $this->maintenancePostSnapshot($post);
                $finished = $this->maintenancePostChunk($build['pending_post'], $build['results'], $deadline);
                if ($finished === null) { return $this->maintenanceFailure('Internal link redirect read failed'); }
                $processed++;
                if (!$finished) { break; }
                $build['after_id'] = $post['id'];
                unset($build['pending_post']);
            }
            $complete = count($posts) < self::MAINTENANCE_PAGE_SIZE && $processed === count($posts)
                && !isset($build['pending_post']);
        }
        if (!$this->checkpointMaintenanceBuild($build)) {
            return $this->maintenanceFailure('Internal link build checkpoint failed');
        }
        if ($complete && !ABJ404_Solution_TransientStore::store(self::TRANSIENT_KEY, $build['results'], self::CACHE_TTL)) {
            return $this->maintenanceFailure('Internal link result publication failed');
        }
        return ['complete' => $complete, 'progressed' => $processed > 0];
    }

    /** Persist and verify the private build, including WordPress's false-on-unchanged case.
     * @param array<string,mixed> $build
     */
    private function checkpointMaintenanceBuild(array $build): bool {
        update_option(self::MAINTENANCE_BUILD_OPTION, $build, false);
        $written = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::MAINTENANCE_BUILD_OPTION);
        return $written['status'] === 'found' && maybe_unserialize($written['value']) === $build;
    }

    /**
     * @param mixed $build
     * @phpstan-assert-if-true MaintenanceBuild $build
     */
    private function validMaintenanceBuild($build): bool {
        if (!is_array($build) || !is_string($build['pass_id'] ?? null) || $build['pass_id'] === ''
            || !is_int($build['after_id'] ?? null) || $build['after_id'] < 0 || !is_array($build['results'] ?? null)) { return false; }
        foreach ($build['results'] as $key => $row) {
            if (!is_int($key) || !$this->validMaintenanceResult($row)) { return false; }
        }
        return !array_key_exists('pending_post', $build) || $this->validMaintenancePost($build['pending_post'], $build['after_id']);
    }

    /** Validate an unfinished post snapshot before resuming it.
     * @param mixed $post
     */
    private function validMaintenancePost($post, int $afterId): bool {
        if (!is_array($post) || !is_int($post['id'] ?? null) || $post['id'] <= $afterId
            || !is_string($post['title'] ?? null) || !is_array($post['hrefs'] ?? null)) { return false; }
        foreach ($post['hrefs'] as $key => $href) {
            if (!is_int($key) || !is_string($href)) { return false; }
        }
        return true;
    }

    /**
     * @param mixed $row
     * @phpstan-assert-if-true array{post_id:positive-int,post_title:string,broken_url:string,hit_count:0} $row
     */
    private function validMaintenanceResult($row): bool {
        return is_array($row) && is_int($row['post_id'] ?? null) && $row['post_id'] > 0
            && is_string($row['post_title'] ?? null) && is_string($row['broken_url'] ?? null)
            && ($row['hit_count'] ?? null) === 0;
    }

    /** @return array{complete:bool,progressed:bool,failure:string} */
    private function maintenanceFailure(string $message): array {
        return ['complete' => false, 'progressed' => false, 'failure' => $message];
    }

    /** @return array<int,array{id:int,title:string,content:string}>|null */
    private function maintenancePosts(int $afterId): ?array {
        global $wpdb;
        $table = $wpdb->posts;
        if (!is_string($table) || preg_match('/\A[A-Za-z0-9_]+\z/D', $table) !== 1) { return null; }
        $result = ABJ404_Solution_ServiceLocator::get('db_core')->queryAndGetResults(
            "SELECT ID, post_title, post_content FROM `" . $table . "` WHERE ID > %d AND post_status = 'publish'"
                . " AND post_type IN ('post','page') ORDER BY ID ASC LIMIT %d",
            ['query_params' => [$afterId, self::MAINTENANCE_PAGE_SIZE]]
        );
        if (!$this->maintenanceQuerySucceeded($result)) { return null; }
        $posts = [];
        foreach ($result['rows'] as $row) {
            if (!is_array($row)) { return null; }
            $id = ABJ404_Solution_ExactInteger::read($row['ID'] ?? null, 1);
            if ($id === null || !is_string($row['post_title'] ?? null) || !is_string($row['post_content'] ?? null)) { return null; }
            $posts[] = ['id' => $id, 'title' => $row['post_title'], 'content' => $row['post_content']];
        }
        return $posts;
    }

    /**
     * @param array{id:int,title:string,content:string} $post
     * @return array{id:int,title:string,hrefs:array<int,string>}
     */
    private function maintenancePostSnapshot(array $post): array {
        $siteHome = function_exists('home_url') ? (string)home_url() : '';
        preg_match_all('/href=["\']([^"\']+)["\']/', $post['content'], $matches);
        $hrefs = [];
        foreach ($matches[1] as $href) {
            $relative = $this->normalizeToRelative(trim($href), $siteHome);
            if ($relative !== null && $relative !== '') { $hrefs[] = $relative; }
        }
        return ['id' => $post['id'], 'title' => $post['title'], 'hrefs' => $hrefs];
    }

    /**
     * Finish admitted lookup chunks; preserve the remaining occurrences for the next unit.
     * @param array{id:int,title:string,hrefs:array<int,string>} $post
     * @param array<int,array{post_id:int,post_title:string,broken_url:string,hit_count:int}> $results
     * @return bool|null True when the post finished, null on a source failure.
     */
    private function maintenancePostChunk(array &$post, array &$results, float $deadline): ?bool {
        $offset = 0;
        $total = count($post['hrefs']);
        while ($offset < $total) {
            if ($offset > 0 && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) { break; }
            $hrefs = array_slice($post['hrefs'], $offset, self::MAINTENANCE_PAGE_SIZE);
            $matches = $this->maintenanceCapturedUrls(array_values(array_unique($hrefs)));
            if ($matches === null) { return null; }
            $found = array_fill_keys($matches, true);
            foreach ($hrefs as $url) {
                if (isset($found[$url])) {
                    $results[] = ['post_id' => $post['id'], 'post_title' => $post['title'], 'broken_url' => $url, 'hit_count' => 0];
                }
            }
            $offset += count($hrefs);
        }
        $post['hrefs'] = array_slice($post['hrefs'], $offset);
        return $offset === $total;
    }

    /**
     * @param array<int,string> $urls
     * @return array<int,string>|null
     */
    private function maintenanceCapturedUrls(array $urls): ?array {
        // A request that began before an update can hold the released match class; this pass is retried on the new files.
        if (!method_exists(ABJ404_Solution_StoredValueMatch::class, 'equalsIgnoringCase')) { // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            return null;
        }
        $parts = array_fill(0, count($urls), 'SELECT %s AS url, %s AS twin');
        $candidateParams = [];
        foreach ($urls as $url) {
            array_push($candidateParams, $url, ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($url));
        }
        // A link to "/CASE/" reaches the same missing page as a captured "/Case": neither letter case nor the
        // trailing slash makes a different URL (the redirect lookup agrees). The plain IN list is the index
        // prefilter; the byte compare keeps the rows that differ from either spelling at most in letter case.
        $exact = ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('r.url', 'candidate.url')
            . ' OR ' . ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('r.url', 'candidate.twin');
        $match = sprintf(
            'SELECT 1 FROM {wp_abj404_redirects} r WHERE r.url IN (candidate.url, candidate.twin) AND (%s) AND r.status = %%d AND r.disabled = 0 LIMIT 1',
            $exact
        );
        $sql = 'SELECT candidate.url FROM (' . implode(' UNION ALL ', $parts) . ') candidate WHERE EXISTS (' . $match . ')';
        $result = ABJ404_Solution_ServiceLocator::get('db_core')->queryAndGetResults($sql, ['query_params' => array_merge($candidateParams, [intval(ABJ404_STATUS_CAPTURED)])]);
        if (!$this->maintenanceQuerySucceeded($result)) { return null; }
        $found = [];
        foreach ($result['rows'] as $row) {
            if (!is_array($row) || !is_string($row['url'] ?? null)) { return null; }
            $found[] = $row['url'];
        }
        return $found;
    }

    /**
     * @param array<string,mixed> $result
     * @phpstan-assert-if-true array{rows:array<array-key,mixed>} $result
     */
    private function maintenanceQuerySucceeded(array $result): bool {
        return ($result['query_succeeded'] ?? null) === true && empty($result['timed_out'])
            && empty($result['last_error']) && is_array($result['rows'] ?? null);
    }

    /**
     * Get cached scan results.
     *
     * @return array<int, array{post_id: int, post_title: string, broken_url: string, hit_count: int}>|false
     *         Cached results array, or false if no cache exists.
     */
    public function getCachedResults() {
        $result = get_transient(self::TRANSIENT_KEY);
        return is_array($result) ? $result : false;
    }

    /**
     * Build a map of captured-404 URLs to their hit counts from the redirects table.
     *
     * @return array<string, int>  Keyed by RedirectPageSpelling::pageKey() of the relative URL (one key per page,
     *         whatever its trailing slash or letter case), value = hit count estimate.
     */
    private function getCapturedUrlSet(): array {
        $dbCore = ABJ404_Solution_ServiceLocator::get('db_core');
        $capturedStatus = intval(ABJ404_STATUS_CAPTURED);

        $urlSet = array();
        $pageSize = self::CAPTURED_URL_PAGE_SIZE;
        $offset = 0;

        while (true) {
            $result = $dbCore->queryAndGetResults(
                "SELECT `url` FROM `{wp_abj404_redirects}` WHERE `status` = %d AND `disabled` = 0 ORDER BY `id` ASC LIMIT %d OFFSET %d",
                array('query_params' => array($capturedStatus, $pageSize, $offset))
            );
            if (!empty($result['timed_out']) ||
                (isset($result['last_error']) && $result['last_error'] != '')) {
                return $urlSet;
            }
            $rows = is_array($result['rows'] ?? null) ? $result['rows'] : array();

            if (count($rows) === 0) {
                return $urlSet;
            }

            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['url'])) {
                    continue;
                }
                $url = (string)$row['url'];
                if ($url !== '') {
                    $urlSet[ABJ404_Solution_RedirectPageSpelling::pageKey($url)] = 0;
                }
            }

            if (count($rows) < $pageSize) {
                return $urlSet;
            }
            $offset += $pageSize;
        }
    }

    /**
     * Fetch a batch of published posts and pages.
     *
     * @param int $offset
     * @param int $limit
     * @return array<int, object>
     */
    private function fetchPublishedPosts(int $offset, int $limit): array {
        if (!function_exists('get_posts')) {
            return array();
        }

        $posts = get_posts(array(
            'post_type'      => array('post', 'page'),
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'fields'         => 'all',
            // Suppress filters so we get raw post_content.
            'suppress_filters' => true,
        ));

        return $posts;
    }

    /**
     * Normalize a URL to a relative path by stripping the home_url prefix.
     *
     * Returns null when the URL is purely external (not on this site).
     *
     * @param string $href       The href value extracted from post content.
     * @param string $siteHome   The result of home_url() for this site.
     * @return string|null       Relative path (e.g. "/old-page/") or null for external links.
     */
    private function normalizeToRelative(string $href, string $siteHome): ?string {
        // Already a relative path.
        if (strpos($href, '/') === 0 && strpos($href, '//') !== 0) {
            return $href;
        }

        // Absolute URL: strip the home_url prefix if it matches this site.
        if ($siteHome !== '' && strpos($href, $siteHome) === 0) {
            $relative = substr($href, strlen($siteHome));
            return ($relative === '') ? '/' : $relative;
        }

        // Fragment-only or javascript: — not a real internal link.
        if (strpos($href, '#') === 0 || strpos($href, 'javascript:') === 0 || strpos($href, 'mailto:') === 0) {
            return null;
        }

        // Anything else is an external URL.
        return null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_InternalLinkScanner::class);
}
