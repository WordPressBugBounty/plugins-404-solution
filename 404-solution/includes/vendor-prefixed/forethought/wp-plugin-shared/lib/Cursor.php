<?php
/** Physical line index for sequential log reads. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** A starting position in a log file. */
final class Cursor
{
    private int $line;

    private function __construct(int $line)
    {
        $this->line = $line;
    }

    /** Start reading at the specified physical line index. */
    public static function fromLine(int $line): self
    {
        return new self($line);
    }

    /** Start at the first physical line. */
    public static function start(): self
    {
        return self::fromLine(0);
    }

    /** Return the zero-based physical line index. */
    public function line(): int
    {
        return $this->line;
    }
}
