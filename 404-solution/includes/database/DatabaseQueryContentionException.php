<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * A database statement was refused by the engine because of lock contention.
 *
 * Raised by a caller that is able to try the same unit again later (a budgeted
 * rebuild unit) when the engine killed its statement to break a deadlock (1213)
 * or when it waited too long for a lock another session held (1205). Neither
 * says anything about the data: the statement changed nothing and a later
 * attempt normally succeeds, because the competing statement has finished by
 * then. It is a sibling of {@see ABJ404_Solution_DatabaseQueryTimeoutException}
 * and is handled the same way by a coordinator ("yield now, resume the same
 * unit later"), but it is its own type because the event is different: the
 * statement was refused rather than out of time, so it neither proves the unit
 * is too big nor deserves the timeout's wording.
 *
 * The message is the engine's own text.
 */
final class ABJ404_Solution_DatabaseQueryContentionException extends RuntimeException {

    /** Exception code of a statement refused over a lock (the HTTP "locked" status). */
    public const CODE = 423;

    /**
     * @param string $message The engine's error text.
     * @param \Throwable|null $cause The exception that carried the error, when one did.
     */
    public function __construct(string $message, ?\Throwable $cause = null) {
        parent::__construct($message, self::CODE, $cause);
    }

    /** @return string What a person reading the log should know about it. */
    public function getHint(): string {
        return 'The database refused the statement because another statement held a conflicting lock. '
            . 'It left no partial result; the caller retries the same unit later.';
    }

    /**
     * Raise the contention exception when an engine error says the statement was a deadlock victim or timed out waiting for a lock.
     *
     * The one place those two engine errors become this type, so callers do not each
     * re-implement the match or its message.
     *
     * @param string $error The engine's error text of a failed statement; empty when it did not fail.
     * @param ABJ404_Solution_DatabaseConnectivityErrorTaxonomy $taxonomy The matcher for the engine's error text.
     * @return void
     * @throws self When the error is a deadlock (1213) or a lock wait timeout (1205).
     */
    public static function throwIfContended(string $error, ABJ404_Solution_DatabaseConnectivityErrorTaxonomy $taxonomy): void {
        if ($taxonomy->isDeadlockOrLockTimeoutError($error)) {
            throw new self(\esc_html($error));
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseQueryContentionException::class);
}
