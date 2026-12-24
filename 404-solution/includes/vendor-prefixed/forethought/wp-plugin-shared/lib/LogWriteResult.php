<?php
/** Durable outcome of one structured log write. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

/** Where one log write was retained. */
final class LogWriteResult
{
    /** The record is in the active log file. */
    public const FILE = 'file';
    /** The configured DB fallback ring accepted the record, cut to its line limit if needed; a later file write drains it unless newer fallback lines evict it first. */
    public const FALLBACK = 'fallback';
    /** No durable sink confirmed the record. */
    public const REFUSED = 'refused';

    /** One of FILE, FALLBACK or REFUSED. */
    public string $sink;

    /** Record the sink supplied by the log implementation. */
    public function __construct(string $sink)
    {
        $this->sink = $sink;
    }

    /** Whether a durable sink confirmed the record. */
    public function durable(): bool
    {
        return $this->sink !== self::REFUSED;
    }
}
