<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Execution safety ceiling for one SQL statement. */
final class ABJ404_Solution_StatementTimeout {

    /** Connection backstop for DAO calls without an explicit work budget. */
    public const DEFAULT_SECONDS = 60;

    /** The MariaDB session variable that bounds one statement, which `SET STATEMENT` sets and its error message names. */
    public const MARIADB_VARIABLE = 'max_statement_time';

    private const SAFETY_NET_SECONDS = 20;
    private int $seconds;

    private function __construct(int $seconds) {
        if ($seconds < 1) {
            throw new InvalidArgumentException('A SQL statement timeout needs at least one second.');
        }
        $this->seconds = $seconds;
    }

    /** Background work sizes the next unit from elapsed time. */
    public static function safetyNet(): self {
        return new self(self::SAFETY_NET_SECONDS);
    }

    /** An interactive read may yield to its named, tested fallback. */
    public static function interactiveRead(int $seconds, string $fallback): self {
        if (trim($fallback) === '') {
            throw new InvalidArgumentException('An interactive SQL timeout requires a fallback.');
        }
        return new self($seconds);
    }

    /** A discarded diagnostic result has no effect on application data. */
    public static function diagnostic(int $seconds): self {
        return new self($seconds);
    }

    public function seconds(): int {
        return $this->seconds;
    }

    /** Fit this limit to an absolute request deadline, after any bookkeeping reserve. */
    public function beforeDeadline(float $deadline, ABJ404_Solution_Clock $clock): ?self {
        $remaining = $deadline - $clock->nowFloat();
        if (!is_finite($remaining) || $remaining < 1.0) { return null; }
        return new self((int)floor(min($this->seconds, $remaining)));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatementTimeout::class);
}
