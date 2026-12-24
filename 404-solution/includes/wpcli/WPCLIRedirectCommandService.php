<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered through public WP-CLI command entry points in tests/WPCLICommandsTest.php

/**
 * Application service for WP-CLI redirect commands.
 */
class ABJ404_Solution_WPCLIRedirectCommandService {

    /** @return array<int, string> */
    public function validStatusLabels(): array {
        return array('manual', 'auto', 'captured', 'regex', 'ignored', 'later');
    }

    /**
     * @param string $status
     * @param string $format
     * @return array<string, mixed>
     */
    public function listRedirects(string $status, string $format): array {
        if ($status !== '' && !in_array($status, $this->validStatusLabels(), true)) {
            return $this->error('Invalid --status value. Choose one of: ' . implode(', ', $this->validStatusLabels()));
        }

        $rows = $this->fetchRedirectRows(ABJ404_Solution_ServiceLocator::get('db_core'), $this->statusStringToTypes($status), 2000);
        if (empty($rows)) {
            return $this->line('No redirects found.');
        }

        foreach ($rows as &$row) {
            $rawStatus = $row['status'] ?? 0;
            $row['status'] = $this->statusIntToLabel(
                ABJ404_Solution_ExactInteger::readOr($rawStatus, 0, 0)
            );
        }
        unset($row);

        return array(
            'type' => 'format',
            'format' => $format,
            'rows' => $rows,
            'fields' => array('id', 'url', 'status', 'type', 'final_dest', 'code', 'disabled', 'timestamp'),
        );
    }

    /**
     * @param string $from
     * @param string $to
     * @param string|int $codeText The --code value as typed; a value that is not a supported redirect code is refused, never
     *     rewritten. An int is a released caller's: see the comment at the check below.
     * @param bool $regex
     * @param array{query_mode?: mixed} $options
     * @return array<string, mixed>
     */
    public function createRedirect(string $from, string $to, $codeText, bool $regex, array $options = array()): array {
        if ($from === '') {
            return $this->error('--from is required.');
        }
        // Release 4.4.2's `wp abj404 create` reads --code with (int), so a --code that is not a whole number reaches this
        // method as 0, and 4.4.2 had no code 0 (it rewrote an unsupported code to 301). The meta-refresh page is a code
        // now, asked for by typing 0, so a released caller's 0 is a value it could not read: it is refused like any other.
        // Delete with 4.4.2 update support.
        if ($codeText === 0) {
            return $this->error('Redirect code is not supported. Use one of: '
                . implode(', ', array_merge(ABJ404_Solution_RedirectCodePolicy::locationCodes(), ABJ404_Solution_RedirectCodePolicy::terminalCodes())) . '.');
        }

        try {
            $queryMode = ABJ404_Solution_QueryStringHelper::queryMode($options['query_mode'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
        $warnings = array();
        if ($from[0] !== '/' && !preg_match('#^https?://#i', $from)) {
            $warnings[] = "--from '{$from}' does not start with '/'. Incoming requests are matched against the path (e.g. /old-page), so this redirect may never fire.";
        }

        $code = ABJ404_Solution_RedirectCodePolicy::read($codeText);
        if ($code === null) {
            return $this->error(ABJ404_Solution_RedirectCodePolicy::refusal($codeText), $warnings);
        }

        $isTerminalCode = ABJ404_Solution_RedirectCodePolicy::isTerminal($code);
        if ($to === '' && !$isTerminalCode) {
            return $this->error('--to is required (omit only when --code is 410 or 451).', $warnings);
        }
        if (!$isTerminalCode && !$this->isValidDestination($to)) {
            return $this->error('Invalid --to value. Use an absolute http(s) URL or a site-relative path starting with /.', $warnings);
        }

        if ($isTerminalCode) {
            $dest = '0';
            $type = (string)ABJ404_TYPE_404_DISPLAYED;
        } else {
            $resolved = $this->resolveDestinationType($to);
            $type = $resolved['type'];
            $dest = $resolved['dest'];
        }

        $status = $regex ? (string)ABJ404_STATUS_REGEX : (string)ABJ404_STATUS_MANUAL;
        try {
            $insertedId = ABJ404_Solution_ServiceLocator::get('redirects_repository')->setupRedirect(
                ABJ404_Solution_RedirectSpec::fromArray(array(
                    'fromURL' => $from,
                    'status' => $status,
                    'type' => $type,
                    'finalDest' => $dest,
                    'code' => (string)$code,
                    'disabled' => 0,
                    'engine' => 'wp-cli',
                    'query_mode' => $queryMode,
                ))
            );
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            return $this->error($e->getMessage(), $warnings);
        }
        if (!$insertedId) {
            $cycleError = method_exists(ABJ404_Solution_ServiceLocator::get('redirects_repository'), 'getLastWriteError')
                ? (string)ABJ404_Solution_ServiceLocator::get('redirects_repository')->getLastWriteError() : '';
            if ($cycleError !== '') {
                return $this->error($cycleError, $warnings);
            }
            return $this->error('Failed to create redirect. Check that the source URL is unique.', $warnings);
        }

        $displayDest = $isTerminalCode ? '(none ' . "\xE2\x80\x94" . " {$code})" : $to;
        return $this->success("Redirect created (ID: {$insertedId}): {$from} " . "\xE2\x86\x92" . " {$displayDest} [{$code}]", $warnings);
    }

    /**
     * @param string $idOrUrl
     * @return array<string, mixed>
     */
    public function deleteRedirect(string $idOrUrl): array {
        if ($idOrUrl === '') {
            return $this->error('Please provide a redirect ID or source URL.');
        }

        $redirectsRepository = ABJ404_Solution_ServiceLocator::get('redirects_repository');
        $messages = array();
        if (ctype_digit($idOrUrl)) {
            $id = (int)$idOrUrl;
            if ($id === 0) {
                return $this->error('Invalid redirect ID.');
            }
        } else {
            $redirect = $redirectsRepository->getExistingRedirectForURL($idOrUrl);
            if (!isset($redirect['id']) || (int)(is_scalar($redirect['id']) ? $redirect['id'] : 0) === 0) {
                return $this->error("No redirect found for URL: {$idOrUrl}");
            }
            $id = (int)(is_scalar($redirect['id']) ? $redirect['id'] : 0);
            $messages[] = "Resolved '{$idOrUrl}' to redirect ID {$id}.";
        }

        $error = ctype_digit($idOrUrl)
            ? $redirectsRepository->moveRedirectsToTrash($id, 1)
            : $redirectsRepository->moveSourceRedirectsToTrash($id);
        if ($error !== '') {
            return $this->error("No redirect with ID {$id} found, or database error: {$error}", array(), $messages);
        }

        return $this->success("Redirect ID {$id} moved to trash.", array(), $messages);
    }

    /**
     * @param string $type
     * @return array<string, mixed>
     */
    public function preparePurge(string $type): array {
        if ($type !== 'captured') {
            return $this->error('Only "captured" is a valid purge target. Usage: wp abj404 purge captured');
        }

        $count = $this->countCapturedRows();
        if ($count === 0) {
            return $this->line('No captured 404 entries to purge.');
        }

        return array('type' => 'confirm', 'count' => $count);
    }

    /**
     * Permanently delete every live captured, ignored and later row, in LIMIT-bounded batches.
     *
     * The operator asked for every one of those rows, so the command keeps deleting batches
     * (ABJ404_Solution_BoundedWriteSweep: 1,000 rows, halved after a slow statement) until a batch comes back short.
     * A table too large for the sweep's time budget is not an error: the rows not reached keep their state, the
     * message says some remain, and running the command again continues, because the statement matches only live rows
     * (`disabled = 0`). One DELETE over every captured row would hold its row locks until it finished and be killed
     * half way by a host's statement limit (KD-510).
     *
     * @param int|null $releasedCount Upgrade-only: 4.4.2's WPCLICommands, still in memory during an update, passes the
     *     count it confirmed. Every live row is deleted whatever it was. Delete with 4.4.2 update support.
     * @return array<string, mixed>
     */
    public function purgeCaptured(?int $releasedCount = null): array {
        $dbCore = ABJ404_Solution_ServiceLocator::get('db_core');
        // The rows this command deletes, named once for the count snapshot, the DELETE and the count sync.
        $purgedRows = "status IN ({$this->capturedStatusSql()}) AND disabled = 0";
        $counts = new ABJ404_Solution_StatusCountsMutationSync($dbCore);
        $before = $counts->snapshot($purgedRows);

        $sweep = new ABJ404_Solution_BoundedWriteSweep($dbCore);
        $purged = $sweep->drain(
            "DELETE FROM {wp_abj404_redirects} WHERE {$purgedRows} LIMIT %d",
            array(),
            'captured entries purge'
        );
        $deleted = $purged['affected'];

        // The admin tab badges are cache-only reads, so the rows this purge removed must leave them now, whether the
        // purge finished, spent its budget or stopped on an error: the delta is measured between two reads of the
        // same rows, not assumed from the outcome.
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'status-count-invalidation' => static function (): void {
                ABJ404_Solution_ServiceLocator::get('view_read_service')->invalidateStatusCountsCache();
            },
            'count-sync' => static function () use ($counts, $before, $purgedRows): void {
                $counts->syncSince($before, $purgedRows);
            },
        ));

        if ($purged['error'] !== '') {
            return $this->error('Database error: ' . rtrim($purged['error'], '. ') . '.'
                . ($deleted > 0 ? " {$deleted} captured 404 entries were purged before it stopped." : '')
                . ' Deleting captured entries is safe to repeat: check what remains with `wp abj404 list --status=captured`, '
                . 'then run the purge again.');
        }
        if (!$purged['complete']) {
            return $this->success("Purged {$deleted} captured 404 entries, and more remain. Deleting captured entries is safe to repeat: "
                . 'run the purge again to remove the rest.');
        }
        return $this->success("Purged {$deleted} captured 404 entries.");
    }

    /**
     * Report what a visit to the address would get, as the front end would answer it
     * ({@see ABJ404_Solution_RedirectForecast}).
     *
     * @param string $url
     * @return array<string, mixed>
     */
    public function testRedirect(string $url): array {
        if ($url === '') {
            return $this->error('Please provide a URL to test. Usage: wp abj404 test <url>');
        }

        $forecaster = ABJ404_Solution_ServiceLocator::get('redirect_forecast');
        // A process that booted on the release before this one cannot forecast without sending (Delete with 4.4.2 update support).
        if (!$forecaster->canAnswerInThisRequest()) {
            return $this->error('The plugin was updated while this command was starting, so the address could not be tested. Run the command again.');
        }
        $forecast = $forecaster->forUrl($url);
        if ($forecast['reason'] === 'loop') {
            return $this->line("Redirect refused because it would loop (ID: {$forecast['ruleId']}): {$url} " . "\xE2\x86\x92" . " {$forecast['to']}");
        }
        if (!$forecast['matched']) {
            if ($forecast['reason'] === 'ignored') {
                return $this->line("No redirect found for: {$url} (the address is on the ignore list)");
            }
            if ($forecast['reason'] === 'served') {
                return $this->line("No redirect found for: {$url} (WordPress finds a page at this address, so a visit is not redirected)");
            }
            $customPage = $forecast['to'] !== '' ? "; a visit is sent on to the custom 404 page: {$forecast['to']} [{$forecast['code']}]" : '';
            return $this->line("No redirect found for: {$url}{$customPage}");
        }

        $labels = array(
            'stored' => "Exact match found (ID: {$forecast['ruleId']})",
            'regex' => "Regex match found (ID: {$forecast['ruleId']}, pattern: {$forecast['pattern']})",
            'canonical' => 'WordPress canonical redirect',
            'auto' => 'Automatic redirect (a visit would file it)',
            'wp_guess' => "WordPress's own guess",
            'page_id' => 'Post ID redirect',
        );
        $label = $labels[$forecast['kind']] ?? $forecast['kind'];
        $destination = $forecast['to'] !== '' ? $forecast['to'] : '(no destination)';
        return $this->success("{$label}: {$url} " . "\xE2\x86\x92" . " {$destination} [{$forecast['code']}]");
    }

    /** @return int */
    private function countCapturedRows(): int {
        return ABJ404_Solution_ServiceLocator::get('db_core')->queryScalarInt(
            "SELECT COUNT(*) AS c FROM `{$this->redirectsTable()}` WHERE status IN ({$this->capturedStatusSql()}) AND disabled = 0"
        );
    }

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param array<int, int> $types
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    private function fetchRedirectRows($dbCore, array $types, int $limit): array {
        $where = '';
        if (!empty($types)) {
            $where = 'WHERE status IN (' . implode(', ', array_map('absint', $types)) . ')';
        }

        $result = $dbCore->queryAndGetResults(
            "SELECT id, url, status, type, final_dest, code, disabled, timestamp
                  FROM `{$dbCore->doTableNameReplacements('{wp_abj404_redirects}')}`
                  {$where}
                  ORDER BY id DESC
                  LIMIT " . absint($limit)
        );

        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        $output = array();
        foreach ($rows as $row) {
            if (is_array($row)) {
                $output[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }
        return $output;
    }

    /**
     * @param string $status
     * @return array<int, int>
     */
    private function statusStringToTypes(string $status): array {
        $map = array(
            'manual' => ABJ404_STATUS_MANUAL,
            'auto' => ABJ404_STATUS_AUTO,
            'captured' => ABJ404_STATUS_CAPTURED,
            'ignored' => ABJ404_STATUS_IGNORED,
            'later' => ABJ404_STATUS_LATER,
            'regex' => ABJ404_STATUS_REGEX,
        );
        return isset($map[$status]) ? array($map[$status]) : array();
    }

    private function statusIntToLabel(int $status): string {
        $map = array(
            ABJ404_STATUS_MANUAL => 'manual',
            ABJ404_STATUS_AUTO => 'auto',
            ABJ404_STATUS_CAPTURED => 'captured',
            ABJ404_STATUS_IGNORED => 'ignored',
            ABJ404_STATUS_LATER => 'later',
            ABJ404_STATUS_REGEX => 'regex',
        );
        return isset($map[$status]) ? $map[$status] : (string)$status;
    }

    /** @return array{type: string, dest: string} */
    private function resolveDestinationType(string $to): array {
        if (preg_match('#^https?://#i', $to)) {
            return array('type' => (string)ABJ404_TYPE_EXTERNAL, 'dest' => $to);
        }

        $trimmed = trim($to, '/ ');
        if ($trimmed === '') {
            return array('type' => (string)ABJ404_TYPE_HOME, 'dest' => (string)ABJ404_TYPE_HOME);
        }

        if (function_exists('url_to_postid') && function_exists('home_url')) {
            $postId = url_to_postid(home_url($to));
            if ($postId > 0) {
                return array('type' => (string)ABJ404_TYPE_POST, 'dest' => (string)$postId);
            }
        }

        return array('type' => (string)ABJ404_TYPE_EXTERNAL, 'dest' => $to);
    }

    private function isValidDestination(string $to): bool {
        if (preg_match('#^https?://#i', $to)) {
            return filter_var($to, FILTER_VALIDATE_URL) !== false;
        }
        return isset($to[0]) && $to[0] === '/' && (!isset($to[1]) || $to[1] !== '/');
    }

    private function redirectsTable(): string {
        return ABJ404_Solution_ServiceLocator::get('db_core')->doTableNameReplacements('{wp_abj404_redirects}');
    }

    private function capturedStatusSql(): string {
        return implode(', ', array(ABJ404_STATUS_CAPTURED, ABJ404_STATUS_IGNORED, ABJ404_STATUS_LATER));
    }

    /**
     * @param array<int, string> $warnings
     * @param array<int, string> $lines
     * @return array{type: string, message: string, warnings: array<int, string>, lines: array<int, string>}
     */
    private function error(string $message, array $warnings = array(), array $lines = array()): array {
        return array('type' => 'error', 'message' => $message, 'warnings' => $warnings, 'lines' => $lines);
    }

    /** @return array<string, mixed> */
    private function line(string $message): array {
        return array('type' => 'line', 'message' => $message);
    }

    /**
     * @param array<int, string> $warnings
     * @param array<int, string> $lines
     * @return array{type: string, message: string, warnings: array<int, string>, lines: array<int, string>}
     */
    private function success(string $message, array $warnings = array(), array $lines = array()): array {
        return array('type' => 'success', 'message' => $message, 'warnings' => $warnings, 'lines' => $lines);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WPCLIRedirectCommandService::class);
}
