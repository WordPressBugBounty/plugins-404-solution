<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * mbstring-backed implementation of ABJ404_Solution_RegexHelper.
 *
 * Use when the PHP mbstring extension is loaded. The regex methods wrap
 * mb_ereg / mb_eregi / mb_ereg_replace, which use POSIX regex syntax (no
 * delimiters, no PCRE shorthand like \d). Callers wanting PCRE syntax must
 * use RegexHelperPreg directly.
 */
class ABJ404_Solution_RegexHelperMb extends ABJ404_Solution_RegexHelper {

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** In the default UTF-8 mode, matching is case-sensitive and ^ anchors the subject. */
    public function usesDefaultMatchingMode(): bool {
        return self::callMbRegex(static function (): bool {
            return mb_regex_set_options() === 'pr' && mb_regex_encoding() === 'UTF-8';
        });
    }

    /**
     * @param array<int, string>|null $regs
     * @return bool|int
     */
    public function regexMatch(string $pattern, string $string, ?array &$regs = null) {
        return self::callMbRegex(static function () use ($pattern, $string, &$regs) {
            return mb_ereg($pattern, $string, $regs);
        });
    }

    /**
     * @param array<int, string>|null $regs
     * @return bool|int
     */
    public function regexMatchi(string $pattern, string $string, ?array &$regs = null) {
        return self::callMbRegex(static function () use ($pattern, $string, &$regs) {
            return mb_eregi($pattern, $string, $regs);
        });
    }

    /** @return string|null */
    public function regexReplace($pattern, $replacement, $string) {
        $result = self::callMbRegex(static fn() => mb_ereg_replace($pattern, $replacement, $string));
        return is_string($result) ? $result : $string;
    }

    /**
     * Keep saved mbregex patterns working while PHP 8.6 emits a deprecation.
     * The previous handler still receives compiler errors and all other diagnostics.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private static function callMbRegex(callable $call) {
        if (PHP_VERSION_ID < 80600) {
            return $call();
        }

        $previous = null;
        $previous = set_error_handler(static function (
            int $severity,
            string $message,
            string $file,
            int $line
        ) use (&$previous): bool {
            if ($severity === E_DEPRECATED
                && (strpos($message, 'Function mb_ereg') === 0
                    || strpos($message, 'Function mb_regex_set_options()') === 0
                    || strpos($message, 'Function mb_regex_encoding()') === 0)
                && strpos($message, ' is deprecated since 8.6') !== false) {
                return true;
            }
            return $previous !== null && $previous($severity, $message, $file, $line) !== false;
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RegexHelperMb::class);
}
