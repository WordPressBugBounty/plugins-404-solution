<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The trace comment a host appends to a SQL statement, detached before the statement is recognized.
 *
 * WordPress hosts and debugging plugins end a statement with a plain block comment that names its caller (the text
 * "in [file:line]" between a space-delimited comment opener and closer). The native option statement guards (the cron
 * exact event consumer and the settings option writer) recognize an UPDATE or INSERT by its exact shape, so they look at
 * the statement without that one comment, and hand the original statement back when it is not theirs.
 *
 * It is a class of its own, not a part of ABJ404_Solution_NativeOptionSql, because a request that is running while the
 * plugin updates may already hold the previous release's matcher, which has no such member
 * (PluginUpdateReleasedNativeOptionSqlTest). This class did not exist in that release, so the classmap the released
 * autoloader re-reads on a miss resolves it from the files the update left. Delete with 4.4.2 update support: move both
 * members back onto ABJ404_Solution_NativeOptionSql.
 */
final class ABJ404_Solution_SqlTraceComment {

    /** Detach a terminal plain SQL trace comment before recognizing a native write. */
    public static function withoutTrailingPlainComment(string $query): string {
        $end = strlen(rtrim($query, " \t\r\n")) - 2;
        if ($end < 0 || substr($query, $end, 2) !== '*/') {
            return $query;
        }

        $quote = '';
        for ($offset = 0; $offset < $end; $offset++) {
            $char = $query[$offset];
            $next = $query[$offset + 1];
            if ($quote !== '') {
                if (($char === '\\' && $quote !== '`') || ($char === $quote && $next === $quote)) {
                    $offset++;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '#' || ($char === '-' && $next === '-')) {
                return $query;
            }
            if ($char === ';') {
                $following = $offset + 1 + strspn($query, " \t\r\n", $offset + 1);
                if (substr($query, $following, 2) !== '/*') {
                    return $query;
                }
            }
            if ($char === '/' && $next === '*') {
                return self::withoutTerminalPlainCommentAt($query, $offset, $end);
            }
        }
        return $query;
    }

    /** Strip the first unquoted block only if it is the terminal plain trace comment. */
    private static function withoutTerminalPlainCommentAt(string $query, int $offset, int $end): string {
        // Require the host trace form, with a space after /* rather than
        // an executable comment or optimizer hint marker.
        $nested = strpos($query, '/*', $offset + 2);
        if ($offset > 0 && substr($query, $offset - 1, 4) === ' /* '
            && strpos($query, '*/', $offset + 2) === $end
            && ($nested === false || $nested > $end)) {
            return substr($query, 0, $offset - 1);
        }
        return $query;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SqlTraceComment::class);
}
