<?php
/** Retain database notices and render them on the owning plugin's screens. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;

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
    private TableNameCase $nameCase;

    /** Bind the notice strings without resolving translations at boot time. */
    public function __construct(TransientState $state, Clock $clock, array $config)
    {
        $this->state = $state;
        $this->clock = $clock;
        $this->config = $config;
        $this->nameCase = new TableNameCase();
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
        $this->clearTable('table_damaged_own', (string) $error->table);
    }

    /** A recreated table clears the missing-table notice that names it. */
    public function clearMissingTable(string $table): void
    {
        $this->clearTable('missing_table_own', $table);
    }

    /** Clear one kind's notice only when the server would read both names as this table; an unknown table matches nothing. */
    private function clearTable(string $kind, string $table): void
    {
        $record = $this->state->read('notice_' . $kind);
        $noticed = is_array($record) ? $record['table'] ?? null : null;
        if ($table === '' || !is_string($noticed) || strcasecmp($noticed, $table) !== 0) {
            return;
        }
        // The notice holds the server's spelling, and the plugin passes its own.
        if ($noticed === $table || $this->nameCase->folds(WpdbConnection::current('database.tableRestored'))) {
            $this->state->clear('notice_' . $kind);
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
