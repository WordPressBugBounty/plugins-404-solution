<?php
/** Whether two spellings that differ only by letter case name the same table on this database server. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;
use WeakReference;

/**
 * @internal
 *
 * A server that folds names reports `MySite`.`Wp_posts` as `mysite.wp_posts`, while on any other server those are two
 * tables. Callers compare exactly first and ask here only when case alone decides, so most requests send nothing.
 */
final class TableNameCase
{
    private ?WeakReference $db = null;
    private bool $folds = false;

    /** Ask the server once per wpdb object. Without an answer, names that differ by case stay different names. */
    public function folds(object $db): bool
    {
        if ($this->db !== null && $this->db->get() === $db) {
            return $this->folds;
        }
        $this->db = WeakReference::create($db);
        $this->folds = false;
        try {
            $this->folds = Engine::foldsTableNames($db);
        } catch (Throwable $unanswered) {
            Diagnostic::write($unanswered instanceof PackageError ? $unanswered : new PackageError(
                'DATABASE_TABLE_NAME_CASE_UNREAD', 'tables.name_case', 'Could not read the table-name case rule.',
                'Check the lower_case_table_names variable of the database connection.', $unanswered
            ));
        }
        return $this->folds;
    }
}
