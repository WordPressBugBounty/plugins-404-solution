<?php
/** Per-ID adoption holds and final delivery results kept in a store's own option. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/**
 * The single owner of the option's `receipts` key (docs/outbox-transfer-receipts.md).
 *
 * Every writer edits the decoded option inside the caller's SingleOptionStore::mutate()
 * callback, so a receipt commits in the same option write as the row change it records.
 *
 * @internal
 * @phpstan-type Entry array{adopted?: true, status?: 'sent'|'failed', attempts?: int, explicit?: true}
 */
final class ReceiptLedger
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    private const KEY = 'receipts';

    /** @return Entry|null The retained receipt for one request ID. */
    public static function find(array $option, string $id): ?array
    {
        return self::entries($option)[$id] ?? null;
    }

    /** Hold the ID as transferred by adopt() until the caller releases it. */
    public static function hold(array &$option, string $id, int $limit): void
    {
        $entries = self::entries($option);
        $entries[$id] = ['adopted' => true] + ($entries[$id] ?? []);
        self::write($option, $entries, $limit);
    }

    /** Record the final result of the ID's delivery as the newest result. */
    public static function settle(array &$option, string $id, string $status, int $attempts, bool $explicit, int $limit): void
    {
        $entries = self::entries($option);
        $entry = array_intersect_key($entries[$id] ?? [], ['adopted' => true]);
        unset($entries[$id]);
        $entry += ['status' => $status === self::SENT ? self::SENT : self::FAILED, 'attempts' => max(0, $attempts)];
        if ($explicit) {
            $entry['explicit'] = true;
        }
        $entries[$id] = $entry;
        self::write($option, $entries, $limit);
    }

    /** Drop the adoption hold once the caller deleted its legacy source. */
    public static function release(array &$option, string $id, int $limit): void
    {
        $entries = self::entries($option);
        if (!isset($entries[$id])) {
            return;
        }
        unset($entries[$id]['adopted']);
        if ($entries[$id] === []) {
            unset($entries[$id]);
        }
        self::write($option, $entries, $limit);
    }

    /** @return array<string, Entry> Valid entries in insertion order; anything else reads as absent. */
    private static function entries(array $option): array
    {
        $raw = $option[self::KEY] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $entries = [];
        foreach ($raw as $id => $entry) {
            if (!is_string($id) || !is_array($entry)) {
                continue;
            }
            $kept = [];
            if (($entry['adopted'] ?? null) === true) {
                $kept['adopted'] = true;
            }
            if (in_array($entry['status'] ?? null, [self::SENT, self::FAILED], true)) {
                $kept['status'] = $entry['status'];
                $kept['attempts'] = is_int($entry['attempts'] ?? null) ? max(0, $entry['attempts']) : 0;
                if (($entry['explicit'] ?? null) === true) {
                    $kept['explicit'] = true;
                }
            }
            if ($kept !== []) {
                $entries[$id] = $kept;
            }
        }
        return $entries;
    }

    /** Keep every hold and the newest $limit unheld results. */
    private static function write(array &$option, array $entries, int $limit): void
    {
        $unheld = array_keys(array_filter($entries, static fn (array $entry): bool => !isset($entry['adopted'])));
        foreach (array_slice($unheld, 0, max(0, count($unheld) - $limit)) as $id) {
            unset($entries[$id]);
        }
        if ($entries === []) {
            unset($option[self::KEY]);
            return;
        }
        $option[self::KEY] = $entries;
    }
}
