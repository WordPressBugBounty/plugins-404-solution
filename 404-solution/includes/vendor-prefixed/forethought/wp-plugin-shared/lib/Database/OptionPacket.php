<?php
/** Refuse an option statement the writer's max_allowed_packet cannot accept, before any byte of it is sent. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class OptionPacket
{
    /** The stable error code of a refusal, additive to the typed DatabaseError surface. */
    public const REFUSED = 'DATABASE_OPTION_TOO_LARGE';

    /** The smallest max_allowed_packet MySQL and MariaDB accept: a statement within it needs no limit read. */
    private const SMALLEST_LIMIT = 1024;

    /**
     * The refusal for $sql, or null when it fits or the writer's limit is unknown.
     *
     * The caller returns the refusal as the attempt's value instead of throwing it: nothing was sent, so it is no
     * failure to classify, report or replay. A limit read that fails is the attempt's own failure and propagates as
     * the statement's would, inside the option deadline. A limit that cannot be read as an integer sends as before.
     *
     * @param NativeSession|null $on The session that will send $sql, so the limit is the writer's own.
     */
    public static function refusal(object $db, string $name, string $sql, string $table, ?NativeSession $on): ?DatabaseError
    {
        // WordPress strips its placeholder escape before sending the SQL, and COM_QUERY adds one command byte.
        $wire = method_exists($db, 'remove_placeholder_escape') ? $db->remove_placeholder_escape($sql) : $sql;
        $size = strlen($wire) + 1;
        if ($size <= self::SMALLEST_LIMIT) {
            return null;
        }
        $limit = self::limit($db, $name, $table, $on);
        // Both engines refuse a packet as long as the limit, not only a longer one (net_realloc compares with >=), and the
        // refusal drops the connection: the largest packet that is accepted is one byte below max_allowed_packet.
        if ($limit === null || $size < $limit) {
            return null;
        }
        return new DatabaseError(\esc_html($name), DatabaseError::PACKET_TOO_LARGE, [
            'code' => self::REFUSED,
            'summary' => 'The option statement needs ' . $size . ' bytes and the database accepts packets smaller than ' . $limit . ' bytes.',
            'hint' => 'Store less in this option, or raise max_allowed_packet on the database server.',
        ]);
    }

    /**
     * Read the session's max_allowed_packet from a statement that names the options table, so a routing drop-in
     * picks the dataset that table writes to.
     */
    private static function limit(object $db, string $name, string $table, ?NativeSession $on): ?int
    {
        $sql = 'SELECT @@SESSION.max_allowed_packet AS packet_limit FROM ' . $table . ' LIMIT 1';
        if ($on === null) {
            WpdbConnection::preferPrimary($db);
            $rows = WpdbConnection::query($db, $name, $sql)['rows'];
        } else {
            $rows = $on->query($name, $sql)['rows'];
        }
        $limit = ServerInteger::exact($rows[0]['packet_limit'] ?? null);
        return $limit === null ? null : (int) $limit;
    }
}
