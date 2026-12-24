<?php
/** Reserve one recovery attempt per key and window, exclusively across concurrent requests. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * @internal
 *
 * Each window is one non-autoloaded row in the current site's options table, named after the job's state key, holding
 * the epoch second the window ends. The row's unique name makes the reservation exclusive: an absent window is taken
 * with an insert only one request can make, and an ended one with a compare-and-swap on the bytes this request read.
 * A transient cannot do this, because WordPress writes it without reporting whether this request's write took the
 * window. The plain runner sends these statements, so a reservation never re-enters the recovery it guards.
 */
final class RecoveryCooldowns
{
    private string $prefix;
    private Clock $clock;
    private Database $database;

    /** Use the job's state key as the option-name prefix and send the statements through the plain runner given. */
    public function __construct(string $prefix, Clock $clock, Database $plain)
    {
        $this->prefix = $prefix;
        $this->clock = $clock;
        $this->database = $plain;
    }

    /** The option name holding a key's window. */
    public static function optionName(string $prefix, string $key): string
    {
        return $prefix . $key;
    }

    /**
     * Take the window for this request.
     *
     * @return bool Whether this request holds the window; false while another request holds it or the store fails.
     */
    public function claim(string $key, int $seconds): bool
    {
        try {
            $option = $this->database->optionRow(self::optionName($this->prefix, $key));
            $row = $option->read();
            $now = $this->clock->now();
            if ($row !== null && ctype_digit($row['option_value']) && (int) $row['option_value'] > $now) {
                return false;
            }
            return $option->swap($row['fingerprint'] ?? null, (string) ($now + $seconds));
        } catch (Throwable $error) {
            // Without a reserved window the attempt could repeat on every request, so the attempt is refused.
            Diagnostic::write(new PackageError('DATABASE_STATE_FAILED', 'database.state.claim',
                'Could not reserve the database recovery attempt.', 'Check availability of the WordPress options table.', $error));
            return false;
        }
    }
}
