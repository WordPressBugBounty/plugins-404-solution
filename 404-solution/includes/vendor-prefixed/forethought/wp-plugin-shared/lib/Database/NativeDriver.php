<?php
/** Send one statement on a raw mysqli or PDO handle and return its rows and write result, or its classified failure. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PDO;
use PDOException;
use PDOStatement;

/**
 * @internal The driver keeps the state of a refusal only until the next statement on the handle, so nothing here calls
 * WordPress between a refusal and its classification.
 */
final class NativeDriver
{
    /**
     * @param mysqli|PDO $handle
     * @return array{rows: list<array<string, mixed>>, write: WriteResult, confirmed: bool}
     */
    public static function run(object $handle, string $name, string $sql): array
    {
        try {
            return $handle instanceof mysqli ? self::mysqliQuery($handle, $name, $sql) : self::pdoQuery($handle, $name, $sql);
        } catch (mysqli_sql_exception $error) {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_sqlstate -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
            $state = $handle instanceof mysqli ? mysqli_sqlstate($handle) : null;
            // The classifier reads the driver text and emits a fixed summary.
            $classified = ErrorClassifier::classify($name, $error->getMessage(), (int) $error->getCode(), $state);
            throw $classified;
        } catch (PDOException $error) {
            $classified = self::pdoError($name, $error->errorInfo ?? [], $error->getMessage());
            throw $classified;
        } catch (\Error $error) {
            // A closed mysqli object throws an Error instead of providing diagnostics.
            $classified = self::closedSession($name);
            throw $classified;
        }
    }

    /** A routing drop-in closes the connection it replaces, which can be the pinned one. */
    private static function closedSession(string $name): DatabaseError
    {
        return ErrorClassifier::classify($name, 'Lost connection to the native database session.');
    }

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult, confirmed: bool} */
    private static function mysqliQuery(mysqli $handle, string $name, string $sql): array
    {
        $result = MysqliReports::withoutErrorWarnings(static fn () => @$handle->query($sql));
        if ($result === false) {
            // PHP 7.4 answers false for a closed object where PHP 8 throws, and warns on each property read.
            if (@$handle->errno === false) {
                $classified = self::closedSession($name);
                throw $classified;
            }
            // The classifier reads the driver text and emits a fixed summary.
            $classified = ErrorClassifier::classify($name, $handle->error, $handle->errno ?: null, $handle->sqlstate);
            throw $classified;
        }
        $rows = [];
        if ($result instanceof mysqli_result) {
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
            $result->free();
        }
        $affected = $result instanceof mysqli_result ? 0 : $handle->affected_rows;
        return ['rows' => $rows, 'write' => new WriteResult(
            $affected,
            self::inserts($sql) ? (int) $handle->insert_id : 0,
            $rows
        ), 'confirmed' => $affected > 0];
    }

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult, confirmed: bool} */
    private static function pdoQuery(PDO $handle, string $name, string $sql): array
    {
        $warns = $handle->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_WARNING;
        if ($warns) {
            $handle->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        }
        try {
            $result = @$handle->query($sql);
            if (!$result instanceof PDOStatement) {
                $classified = self::pdoError($name, $handle->errorInfo());
                throw $classified;
            }
            if ($result->columnCount() > 0) {
                $rows = $result->fetchAll(PDO::FETCH_ASSOC);
                if (!is_array($rows)) {
                    $classified = self::pdoError($name, $result->errorInfo());
                    throw $classified;
                }
                return ['rows' => $rows, 'write' => new WriteResult(0, 0, $rows), 'confirmed' => false];
            }
            $affected = $result->rowCount();
            return ['rows' => [], 'write' => new WriteResult(
                $affected, self::inserts($sql) ? (int) $handle->lastInsertId() : 0
            ), 'confirmed' => $affected > 0];
        } finally {
            if ($warns) {
                $handle->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
            }
        }
    }

    private static function inserts(string $sql): bool
    {
        return preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $sql) === 1;
    }

    private static function pdoError(string $name, array $info, string $message = 'PDO refused the statement.'): DatabaseError
    {
        $text = $info[2] ?? $message;
        $number = isset($info[1]) ? (int) $info[1] : null;
        $state = $info[0] ?? null;
        // Drop raw arguments before the classifier allocates the throwable and captures its trace.
        $info = [];
        $message = '';
        return ErrorClassifier::classify($name, $text, $number, $state);
    }
}
