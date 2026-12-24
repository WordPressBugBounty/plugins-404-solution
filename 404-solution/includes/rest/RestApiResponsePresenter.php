<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Shapes REST API responses for the abj404/v1 namespace.
 */
final class ABJ404_Solution_RestApiResponsePresenter {

    /**
     * @param array<int|string, mixed> $rows
     * @return \WP_REST_Response
     */
    public function paginated(array $rows, int $total, int $page, int $perPage): \WP_REST_Response {
        return new \WP_REST_Response(array(
            'items'       => array_values($rows),
            'total'       => intval($total),
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int)ceil(intval($total) / $perPage)),
        ), 200);
    }

    /**
     * @param int|string $status
     * @return \WP_REST_Response
     */
    public function redirectCreated(int $id, string $from, string $to, int $code, $status): \WP_REST_Response {
        return new \WP_REST_Response(array(
            'id'     => $id,
            'from'   => $from,
            'to'     => $to,
            'code'   => $code,
            'status' => (string)$status,
        ), 201);
    }

    /**
     * @param int|string $status
     * @return \WP_REST_Response
     */
    public function redirectUpdated(int $id, string $from, string $to, int $code, $status): \WP_REST_Response {
        return new \WP_REST_Response(array(
            'id'     => $id,
            'from'   => $from,
            'to'     => $to,
            'code'   => $code,
            'status' => (string)$status,
        ), 200);
    }

    public function redirectTrashed(int $id): \WP_REST_Response {
        return new \WP_REST_Response(array('trashed' => true, 'id' => $id), 200);
    }

    public function capturedPromoted(int $id, string $from, string $to, int $code): \WP_REST_Response {
        return new \WP_REST_Response(array(
            'id'   => $id,
            'from' => $from,
            'to'   => $to,
            'code' => $code,
        ), 200);
    }

    /**
     * @param array<string, mixed> $data
     * @return \WP_REST_Response
     */
    public function stats(array $data): \WP_REST_Response {
        $redirects = isset($data['redirects']) && is_array($data['redirects']) ? $data['redirects'] : array();
        $captured  = isset($data['captured']) && is_array($data['captured']) ? $data['captured'] : array();

        return new \WP_REST_Response(array(
            'redirects' => array(
                'auto_301'   => $this->scalarInt($redirects, 'auto301'),
                'auto_302'   => $this->scalarInt($redirects, 'auto302'),
                'manual_301' => $this->scalarInt($redirects, 'manual301'),
                'manual_302' => $this->scalarInt($redirects, 'manual302'),
                'trashed'    => $this->scalarInt($redirects, 'trashed'),
            ),
            'captured' => array(
                'captured' => $this->scalarInt($captured, 'captured'),
                'ignored'  => $this->scalarInt($captured, 'ignored'),
                'trashed'  => $this->scalarInt($captured, 'trashed'),
            ),
        ), 200);
    }

    /**
     * Preserve unknown counts until the first durable publication exists.
     * @param array<string,mixed> $snapshot
     */
    public function statsPending(array $snapshot): \WP_REST_Response {
        $state = ($snapshot['state'] ?? 'pending') === 'unavailable' ? 'unavailable' : 'pending';
        $data = array('state' => $state, 'generation' => $snapshot['generation'] ?? '',
            'redirects' => null, 'captured' => null);
        if (isset($snapshot['error'])) { $data['error'] = $snapshot['error']; }
        return new \WP_REST_Response($data, $state === 'unavailable' ? 503 : 202);
    }

    /**
     * @param array<string, mixed> $source
     */
    private function scalarInt(array $source, string $key): int {
        $value = $source[$key] ?? 0;
        return intval(is_scalar($value) ? $value : 0);
    }

    /**
     * @param string $typed The address as it was sent.
     * @param array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int} $forecast
     *     What a visit to the address would get ({@see ABJ404_Solution_RedirectForecast::forUrl()}).
     */
    public function testForecast(string $typed, array $forecast): \WP_REST_Response {
        if (!$forecast['matched']) {
            $answer = array(
                'matched' => false,
                'url'     => $forecast['from'] !== '' ? $forecast['from'] : $typed,
                'reason'  => $forecast['reason'],
            );
            if ($forecast['reason'] === 'loop') {
                // The rule that matched and where it would have sent the visitor, so the admin can fix it.
                $answer['redirect_id'] = $forecast['ruleId'];
                $answer['to'] = $forecast['to'];
            } elseif ($forecast['to'] !== '') {
                // No rule answered, and the visitor is still sent on: to the custom 404 page the admin chose.
                $answer['to'] = $forecast['to'];
                $answer['code'] = $forecast['code'];
            }
            return new \WP_REST_Response($answer, 200);
        }

        $answer = array(
            'matched'     => true,
            'type'        => $forecast['kind'],
            'redirect_id' => $forecast['ruleId'],
            'from'        => $forecast['from'],
            'to'          => $forecast['to'],
            'code'        => $forecast['code'],
        );
        if ($forecast['kind'] === 'stored') {
            // A stored match has always said which kind of row it is (manual or automatic); a pattern rule has not.
            $answer['status'] = $forecast['status'];
        }
        return new \WP_REST_Response($answer, 200);
    }

    /**
     * The three answers the redirect tester gave through 4.4.2. A request that runs while the plugin updates can still
     * hold that release's RestApiReadService, which asks for them by these names after matching the address itself. Each
     * is the current answer for the same match ({@see self::testForecast()}), so a REST client reads one response
     * contract whichever release served the request.
     *
     * @param array<string, mixed> $redirect The stored redirect row the released service matched.
     */
    public function testStoredMatch(string $normalizedUrl, array $redirect): \WP_REST_Response {
        return $this->testForecast($normalizedUrl, $this->releasedMatchForecast('stored', $normalizedUrl, $redirect));
    }

    /**
     * @param array<string, mixed> $redirect The regex redirect row the released service matched.
     * @see self::testStoredMatch()
     */
    public function testRegexMatch(string $normalizedUrl, array $redirect): \WP_REST_Response {
        return $this->testForecast($normalizedUrl, $this->releasedMatchForecast('regex', $normalizedUrl, $redirect));
    }

    /** @see self::testStoredMatch() */
    public function testNoMatch(string $normalizedUrl): \WP_REST_Response {
        return $this->testForecast($normalizedUrl, array(
            'matched' => false, 'kind' => '', 'ruleId' => 0, 'pattern' => '', 'from' => $normalizedUrl, 'to' => '',
            'code' => 0, 'reason' => 'no_match', 'status' => 0,
        ));
    }

    /**
     * @param array<string, mixed> $redirect
     * @return array{matched: bool, kind: string, ruleId: int, pattern: string, from: string, to: string, code: int, reason: string, status: int}
     */
    private function releasedMatchForecast(string $kind, string $normalizedUrl, array $redirect): array {
        $pattern = $redirect['url'] ?? '';
        $dest = $redirect['final_dest'] ?? '';
        return array(
            'matched' => true,
            'kind' => $kind,
            'ruleId' => $this->scalarInt($redirect, 'id'),
            'pattern' => is_string($pattern) ? $pattern : '',
            'from' => $normalizedUrl,
            'to' => is_string($dest) ? $dest : '',
            'code' => isset($redirect['code']) && is_scalar($redirect['code']) ? intval($redirect['code']) : 301,
            'reason' => '',
            'status' => $this->scalarInt($redirect, 'status'),
        );
    }

    public function createFailed(string $message = ''): \WP_Error {
        $message = $message !== '' ? $message : __('Failed to create redirect.', '404-solution');
        return new \WP_Error('create_failed', $message, array('status' => 500));
    }

    public function updateFailed(string $errorCode): \WP_Error {
        $message = strpos($errorCode, 'Redirect loop:') === 0
            ? $errorCode : $this->messageForRedirectUpdateError($errorCode);
        return new \WP_Error('update_failed', $message, array('status' => 500));
    }

    public function trashFailed(string $error): \WP_Error {
        return new \WP_Error('trash_failed', $error, array('status' => 500));
    }

    public function capturedNotFound(): \WP_Error {
        return new \WP_Error('not_found', __('Captured 404 not found.', '404-solution'), array('status' => 404));
    }

    public function capturedBadRecord(): \WP_Error {
        return new \WP_Error('bad_record', __('The captured 404 record has no URL.', '404-solution'), array('status' => 500));
    }

    public function statsError(\Throwable $e): \WP_Error {
        return new \WP_Error('stats_error', $e->getMessage(), array('status' => 500));
    }

    private function messageForRedirectUpdateError(string $errorCode): string {
        if ($errorCode === 'bad_update_request') {
            return __('Error: Bad data passed for update redirect request.', '404-solution');
        }

        return sprintf(
            /* translators: %s: the repository's error code for the failed update. */
            __('Error: Unable to update redirect data. Repository result: %s', '404-solution'),
            esc_html($errorCode)
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RestApiResponsePresenter::class);
}
