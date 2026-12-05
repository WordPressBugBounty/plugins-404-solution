<?php
/** Result of a successful database write. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

final class WriteResult
{
    public int $affected;
    public int $insertId;

    /** Affected rows are changed rows. An insert ID of zero means none was returned. */
    public function __construct(int $affected, int $insertId)
    {
        $this->affected = $affected;
        $this->insertId = $insertId;
    }
}
