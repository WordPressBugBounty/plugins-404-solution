<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * A database statement was stopped by the engine at its time limit.
 *
 * Raised by a caller that is able to try again later (a budgeted rebuild unit,
 * a collation lookup made under a per-query budget) when the query result it
 * received carries `timed_out`. A timeout is not an answer: the statement
 * neither succeeded nor proved anything about the data, so the caller must not
 * read it as "no row", "empty" or "no such table". It is a distinct type, not a
 * bare RuntimeException, so that a coordinator can treat exactly this event as
 * "yield now and resume the same unit later" while every other database error
 * keeps its own handling.
 *
 * The message is the engine's own text. Lock-wait timeouts and deadlocks are
 * different events (the statement was refused, not out of time) and are not
 * raised through this type; see {@see ABJ404_Solution_DatabaseQueryContentionException}.
 */
final class ABJ404_Solution_DatabaseQueryTimeoutException extends RuntimeException {

    /** Exception code of a statement that ran out of time (the HTTP "request timeout" status). */
    public const CODE = 408;

    /**
     * @param string $message The engine's error text, or the name of the timed-out operation.
     * @param \Throwable|null $cause The exception that carried the timeout, when one did.
     */
    public function __construct(string $message, ?\Throwable $cause = null) {
        parent::__construct($message, self::CODE, $cause);
    }

    /** @return string What a person reading the log should know about it. */
    public function getHint(): string {
        return 'The database stopped the statement at its time limit. The caller checks its checkpoint '
            . 'and can retry in smaller steps when it can size the work.';
    }

    /**
     * Raise the timeout exception when a query result says the statement timed out.
     *
     * The one place the `timed_out` flag of a queryAndGetResults() result becomes
     * this type, so callers do not each re-implement the check or its message.
     *
     * @param array<string,mixed> $result A queryAndGetResults() result.
     * @param string $operation Name of the operation, used when the engine said nothing.
     * @return void
     * @throws self When `$result['timed_out']` is set.
     */
    public static function throwIfTimedOut(array $result, string $operation): void {
        if (empty($result['timed_out'])) {
            return;
        }
        $engineText = trim(is_scalar($result['last_error'] ?? null) ? (string)$result['last_error'] : '');
        throw new self(\esc_html($engineText !== '' ? $engineText : $operation . ' timed out.'));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseQueryTimeoutException::class);
}
