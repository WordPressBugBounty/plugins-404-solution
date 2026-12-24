<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles action 'purgeRedirects': parses the admin form request, delegates
 * the data mutation to the redirects repository, then renders the admin
 * result message.
 */
class ABJ404_Solution_PurgeRedirectsHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    public function nonceAction(): string {
        return 'abj404_purgeRedirects';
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
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedHandlerPost($this);
        if ($post === null) {
            return '';
        }
        $request = $this->parseRequest($post);
        if ($request['status'] !== 'ok') {
            return $this->messageForStatus($request['status'], 0, '');
        }

        $result = $this->parent->getRedirectsRepo()->deleteSpecifiedRedirects(
            $request['types'],
            $request['purge_type']
        );

        $status = isset($result['status']) && is_string($result['status']) ? $result['status'] : 'unknown';
        $rowsAffected = isset($result['rows_affected']) && is_scalar($result['rows_affected'])
            ? (int)$result['rows_affected']
            : 0;

        $error = isset($result['error']) && is_string($result['error']) ? $result['error'] : '';

        return $this->messageForStatus($status, $rowsAffected, $error);
    }

    /**
     * Parse and validate the purge form POST payload.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return array{status: string, types: array<int, int|string>, purge_type: string}
     */
    private function parseRequest(RequestSource $post): array {
        if ($post->line('sanity_purge') !== '1') {
            return array('status' => 'missing_sanity_purge', 'types' => array(), 'purge_type' => '');
        }

        if (!$post->has('types') || $post->line('types') === '') {
            return array('status' => 'missing_types', 'types' => array(), 'purge_type' => '');
        }

        // A types field that is not a list of statuses names no status at all, the same as a list of values the form
        // does not offer, so it gets the same specific answer.
        $types = $post->lines('types');
        if ($types === null) {
            return array('status' => 'no_valid_types', 'types' => array(), 'purge_type' => '');
        }
        $purgeType = $post->line('purgetype') ?? '';

        if ($purgeType != 'abj404_logs' && $purgeType != 'abj404_redirects') {
            $this->parent->getLogger()->debugMessage("Error: An invalid purge type was selected. Type: " .
                    wp_kses_post((string)json_encode($purgeType)));
            return array('status' => 'invalid_purge_type', 'types' => array(), 'purge_type' => '');
        }

        return array('status' => 'ok', 'types' => $types, 'purge_type' => $purgeType);
    }

    /**
     * @param int $rowsAffected The redirect entries moved to the trash by this purge.
     * @return string The sentence that says how many moved, shared by every outcome that moved some.
     */
    private function movedToTrashSentence(int $rowsAffected): string {
        /* translators: %s: the number of redirect entries moved to the trash. */
        return sprintf(_n('%s redirect entry was moved to the trash.',
                '%s redirect entries were moved to the trash.', $rowsAffected, '404-solution'), $rowsAffected);
    }

    /**
     * @param string $status The purge result code.
     * @param int $rowsAffected The redirect entries moved to the trash before the purge ended.
     * @param string $error The database's own reason when the purge ended on a refused statement, else empty.
     * @return string The notice text, already escaped for display.
     */
    private function messageForStatus(string $status, int $rowsAffected, string $error): string {
        switch ($status) {
            case 'missing_sanity_purge':
                return __('Error: You didn\'t check the I understand checkbox. No purging of records for you!', '404-solution');
            case 'missing_types':
                return __('Error: No redirect types were selected. No purges will be done.', '404-solution');
            case 'invalid_purge_type':
                return __('Error: An invalid purge type was selected. Exiting.', '404-solution');
            case 'no_valid_types':
                return __('Error: No valid redirect types were selected. Exiting.', '404-solution');
            case 'redirects_purged':
                return $this->movedToTrashSentence($rowsAffected);
            case 'purge_failed':
                // Batches that went through before the refusal stay in the Trash, so the count is not zero by default.
                $stopped = sprintf(
                    /* translators: %s: the error text the database reported when it refused the purge. */
                    __('The purge stopped because the database reported: %s', '404-solution'),
                    esc_html($error)
                );
                return $this->movedToTrashSentence($rowsAffected) . ' ' . $stopped;
            case 'purge_partial':
                // The request spent its time budget with rows of the chosen statuses left: not an error, and not a
                // finished purge either, so the notice says what moved, that the rest is in place, and what to do (KD-584).
                return $this->movedToTrashSentence($rowsAffected) . ' '
                    . __('The rest of the selected redirects are still in place because there were too many to move in one request. Run the purge again to continue.', '404-solution');
            case 'logs_only':
            case 'noop':
                return '';
        }

        /* translators: %s: the purge result code that was not recognized. */
        return sprintf(__('Error: Unknown purge result: %s', '404-solution'), esc_html($status));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PurgeRedirectsHandler::class);
}
