<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What started one missing-table repair: the database's own error text and the plugin table it names.
 *
 * {@see ABJ_404_Solution_DatabaseRepairPolicy} builds one per repair and hands it to every step that follows (the
 * retry, the outcome, the failure report), so those steps take one value where they used to take two strings that
 * were interchangeable at the call site. A swap of the two compiled and ran, and put the table name in the place
 * of the error text in the log line and the admin notice.
 */
final class ABJ_404_Solution_MissingTableRepairTrigger {

    /** @var string */
    private $originalSqlError;

    /** @var string */
    private $missingTable;

    /**
     * @param string $originalSqlError The error that started the repair.
     * @param string $missingTable The table that error names, or '' when it could not be parsed.
     */
    public function __construct(string $originalSqlError, string $missingTable) {
        $this->originalSqlError = $originalSqlError;
        $this->missingTable = $missingTable;
    }

    /** @return string The error that started the repair. */
    public function originalSqlError(): string {
        return $this->originalSqlError;
    }

    /** @return string The table that error names, or '' when it could not be parsed. */
    public function missingTable(): string {
        return $this->missingTable;
    }
}
