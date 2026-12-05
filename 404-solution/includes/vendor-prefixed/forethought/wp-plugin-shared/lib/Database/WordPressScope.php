<?php
/** Keep WordPress's own statements on the pinned native session inside a transaction. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

/**
 * Registers a `query` filter for the life of one transaction that runs WordPress APIs.
 *
 * wpdb::query() answers "server has gone away" by reconnecting and replaying that one statement
 * on a new autocommit session, outside the transaction and its row lock. The filter runs first
 * on every wpdb statement, proves the original session still answers, and throws before wpdb
 * can send the statement, so wpdb never reaches its reconnect branch for a session that is
 * already gone.
 *
 * @internal
 */
final class WordPressScope
{
    private NativeSession $session;
    private string $name;
    /** @var callable */
    private $filter;

    public function __construct(NativeSession $session, string $name)
    {
        $this->session = $session;
        $this->name = $name;
        $this->filter = function ($query) {
            $this->session->probe(WpdbConnection::current($this->name), $this->name);
            return $query;
        };
        \add_filter('query', $this->filter, PHP_INT_MIN, 1);
    }

    /** Remove the filter. Safe to call more than once. */
    public function close(): void
    {
        \remove_filter('query', $this->filter, PHP_INT_MIN);
    }
}
