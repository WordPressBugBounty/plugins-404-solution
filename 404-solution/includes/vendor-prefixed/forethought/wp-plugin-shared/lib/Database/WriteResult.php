<?php
/** Result of a successful database write. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

final class WriteResult
{
    public int $affected;
    public int $insertId;
    /** @var list<array<string, mixed>> */
    public array $rows;

    /**
     * Affected rows are changed rows. An insert ID of zero means none was returned.
     *
     * @param list<array<string, mixed>> $rows Result rows from the same statement, if any.
     */
    public function __construct(int $affected, int $insertId, array $rows = [])
    {
        $this->affected = $affected;
        $this->insertId = $insertId;
        $this->rows = $rows;
    }
}
