<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds and reads a DatabaseMutationFailedException whose message is escaped.
 *
 * It is a class of its own because a request that began on 4.4.x can hold the
 * released exception class, which has the same constructor and context but
 * neither a factory nor a raw-text accessor, while it loads current callers.
 */
// allow-no-test-found: covered through the exception's own factory and accessor in tests/DatabaseMutationFailedExceptionTest.php.
final class ABJ404_Solution_MutationFailure {

    /**
     * @param string $failureCode One of the exception's class constants.
     * @param string $databaseError The database's own text, or the caller's explanation of a refusal.
     * @param \Throwable|null $cause The exception that carried the error, when one did.
     * @param array<string,mixed> $context Further structured context; database_error is always the raw text.
     */
    public static function escaped(string $failureCode, string $databaseError, ?\Throwable $cause = null, array $context = array()): ABJ404_Solution_DatabaseMutationFailedException {
        $context['database_error'] = $databaseError;
        return new ABJ404_Solution_DatabaseMutationFailedException($failureCode, \esc_html($databaseError), $cause, $context);
    }

    /** @return string The database's own text, unescaped, or the message of a failure built without one. */
    public static function databaseError(ABJ404_Solution_DatabaseMutationFailedException $failure): string {
        $raw = $failure->getContext()['database_error'] ?? null;
        return is_string($raw) ? $raw : $failure->getMessage();
    }
}
