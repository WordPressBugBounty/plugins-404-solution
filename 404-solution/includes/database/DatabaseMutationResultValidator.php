<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decides whether a queryAndGetResults() envelope proves that a write (DELETE, UPDATE, TRUNCATE and the like) completed.
 *
 * The writer-side counterpart of ABJ404_Solution_DatabaseReadResultValidator, which does the same for reads. A write
 * has no rows to prove it with, so it is confirmed by what the envelope does say: no database error, no timeout and an
 * explicit successful status. Anything else (a null driver return, a dropped flag) is a write that is not known to have
 * happened, never a quiet success.
 *
 * It only reports. What a caller does with a refusal (log it, show it to an administrator, stop a batch) stays with
 * the caller, because queryAndGetResults() has already logged the database error itself.
 */
final class ABJ404_Solution_DatabaseMutationResultValidator {

    /**
     * Report whether one write envelope confirms the write.
     *
     * @param mixed $result Whatever queryAndGetResults() returned.
     * @param string $fallback What to say when the envelope carries no database error but still does not confirm the
     *   write. A database error text is returned verbatim, without this label.
     * @return string Empty only for a confirmed successful write; otherwise the database's own error text, or $fallback
     *   when the database gave none.
     */
    public static function errorOf($result, string $fallback): string {
        $databaseError = self::databaseErrorOf($result);
        if ($databaseError !== '') {
            return $databaseError;
        }
        return self::confirms($result) ? '' : $fallback;
    }

    /**
     * The database's own error text for one write envelope.
     *
     * A caller that treats a write the database refused differently from one that is only unconfirmed (the redirect
     * edit purges caches after the second, because a native false can follow a committed write) asks this first and
     * {@see confirms()} second.
     *
     * @param mixed $result Whatever queryAndGetResults() returned.
     * @return string The trimmed last_error text, empty when the envelope carries none (or is not an envelope).
     */
    public static function databaseErrorOf($result): string {
        if (!is_array($result)) {
            return '';
        }
        return isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
    }

    /**
     * Whether one write envelope proves the write: no database error, no timeout and an explicit successful status.
     *
     * @param mixed $result Whatever queryAndGetResults() returned.
     * @return bool False for anything that is not an envelope, and for an envelope that leaves the write unproven.
     */
    public static function confirms($result): bool {
        return is_array($result)
            && self::databaseErrorOf($result) === ''
            && array_key_exists('query_succeeded', $result) && $result['query_succeeded'] === true
            && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseMutationResultValidator::class);
}
