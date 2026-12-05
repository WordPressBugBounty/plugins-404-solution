<?php
/** Bind new outbox records to their site and hold records copied from another home. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class HomeBinding
{
    private const SCHEMA = 'ownership_schema_version';
    private const VERSION = 1;

    /** @var callable(): mixed */
    private $home;

    /** Keep the current home spelling used by the originating plugin. */
    public function __construct(?callable $home)
    {
        $this->home = $home ?? static fn () => \get_option('home', '');
    }

    /** Resolve a usable home in the current WordPress site context. */
    public function current(): string
    {
        try {
            $home = ($this->home)();
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $unavailable = self::unavailable($cause);
            throw $unavailable;
        }
        if (!self::usable($home)) {
            throw self::unavailable();
        }
        return $home;
    }

    /** Keep the historical origin and owner keys used by Link Rot Repair. */
    public static function stamp(array $record, string $home): array
    {
        $record['origin_home_url'] = $home;
        $record['owner_home_url'] = $home;
        return $record;
    }

    /** Initialize ownership schema metadata when adding a bound record. */
    public static function initialize(array &$option, array $record): void
    {
        if (array_key_exists('owner_home_url', $record) && !array_key_exists(self::SCHEMA, $option)) {
            $option[self::SCHEMA] = self::VERSION;
        }
    }

    /** Match the stored owner exactly, allowing wholly unbound legacy records. */
    public function allows(array $option, array $record, ?string $current = null): bool
    {
        if (!array_key_exists('origin_home_url', $record) && !array_key_exists('owner_home_url', $record)) {
            return true;
        }
        return ($option[self::SCHEMA] ?? self::VERSION) === self::VERSION
            && self::usable($record['origin_home_url'] ?? null)
            && self::usable($record['owner_home_url'] ?? null)
            && $record['owner_home_url'] === ($current ?? $this->current());
    }

    /** @param mixed $home */
    private static function usable($home): bool
    {
        return is_string($home) && $home !== '';
    }

    private static function unavailable(?Throwable $cause = null): PackageError
    {
        return new PackageError(
            'SENDING_HOME_UNAVAILABLE',
            'sending.currentHome',
            'The site home could not be resolved.',
            'Check the site home option or configured home reader.',
            $cause
        );
    }
}
