<?php
/** Retain database notices and render them on the owning plugin's screens. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;

/** @internal */
final class NoticeBoard
{
    private const NOTICE_TTL = 86400;
    private const BLOCK_TTL = 900;
    private const BLOCKING = [DatabaseError::READ_ONLY, DatabaseError::DISK_FULL, DatabaseError::QUOTA];
    private const KINDS = [
        'table_damaged_foreign', 'table_damaged_temporary', 'table_damaged_own', 'missing_table_own',
        DatabaseError::DISK_FULL, DatabaseError::READ_ONLY, DatabaseError::QUOTA, DatabaseError::ACCESS_DENIED,
    ];

    /** @internal List the exact notice transients for uninstall, including on external caches. */
    public static function stateKeys(): array
    {
        return array_map(static fn (string $kind): string => 'notice_' . $kind, self::KINDS);
    }

    private TransientState $state;
    private Clock $clock;
    private array $config;

    /** Bind the notice strings without resolving translations at boot time. */
    public function __construct(TransientState $state, Clock $clock, array $config)
    {
        $this->state = $state;
        $this->clock = $clock;
        $this->config = $config;
    }

    /** Install both site and network admin notice renderers. */
    public function register(): void
    {
        \add_action('admin_notices', [$this, 'render']);
        \add_action('network_admin_notices', [$this, 'render']);
    }

    /** Record the newest safe details for this kind. */
    public function record(string $kind, DatabaseError $error): void
    {
        $this->state->write('notice_' . $kind, [
            'table' => $error->table, 'code' => $error->driverCode, 'at' => $this->clock->now(),
        ], self::NOTICE_TTL);
    }

    /** Find the most recent write blocker inside the 900-second window. */
    public function writesBlocked(): ?string
    {
        $kind = null;
        $latest = $this->clock->now() - self::BLOCK_TTL;
        foreach (self::BLOCKING as $candidate) {
            $record = $this->state->read('notice_' . $candidate);
            if (is_array($record) && is_int($record['at'] ?? null) && $record['at'] > $latest) {
                $kind = $candidate;
                $latest = $record['at'];
            }
        }
        return $kind;
    }

    /** Discard write-blocking notices only after a successful write. */
    public function clearWriteBlocks(): void
    {
        foreach (self::BLOCKING as $kind) {
            if ($this->state->read('notice_' . $kind) !== false) {
                $this->state->clear('notice_' . $kind);
            }
        }
    }

    /** A successful repair clears the notice for the repaired table. */
    public function clearRepair(DatabaseError $error): void
    {
        $key = 'notice_table_damaged_own';
        $record = $this->state->read($key);
        if (is_array($record) && ($record['table'] ?? null) === $error->table) {
            $this->state->clear($key);
        }
    }

    /** Render translated notices only for the configured screen and capability. */
    public function render(): void
    {
        if (!\current_user_can($this->config['capability']) || !($this->config['screen'])()) {
            return;
        }
        $records = [];
        foreach (self::KINDS as $kind) {
            $record = $this->state->read('notice_' . $kind);
            if (is_array($record)) {
                $records[$kind] = $record;
            }
        }
        if ($records === []) {
            return;
        }
        $strings = ($this->config['strings'])();
        foreach (array_merge(self::KINDS, ['code']) as $kind) {
            if (!is_array($strings) || !is_string($strings[$kind] ?? null) || $strings[$kind] === '') {
                DatabaseSection::invalid('notices.strings.' . $kind, 'Supply a translated format string.');
            }
        }
        foreach ($records as $kind => $record) {
            // The template escapes the finished text where it is echoed.
            $text = sprintf($strings[$kind], (string) ($record['table'] ?? ''));
            if (is_int($record['code'] ?? null)) {
                $text .= ' ' . sprintf($strings['code'], (string) $record['code']);
            }
            require __DIR__ . '/notice.php';
        }
    }
}
