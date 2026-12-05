<?php
/** Validate the log job's config and resolve plugin-owned file names. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledLog;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;
use Throwable;

/** Log configuration with lazy path resolution for each site context. */
final class LogSection
{
    private const KEYS = ['directory', 'basename', 'rotation', 'dbFallbackOption', 'redactor'];
    private const ROTATION_DEFAULTS = [
        'maxBytes' => 1048576,
        'keep' => 4,
        'archiveName' => null,
        'onRotated' => null,
    ];

    private array $config;

    private function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Build the job for Runtime, keeping the disabled scaffold when omitted.
     *
     * @return DisabledLog|FileLog
     */
    public static function job(RuntimeConfig $config): Job
    {
        $section = $config->section('log');
        return $section === null ? new DisabledLog() : new FileLog(self::fromArray($section), new SystemClock());
    }

    /** Validate the section without invoking any of the plugin's callbacks. */
    public static function fromArray(array $section): self
    {
        self::knownKeys($section, self::KEYS, 'log');
        foreach (self::KEYS as $key) {
            self::requireKey($section, $key, 'log');
        }
        foreach (['directory', 'basename'] as $key) {
            if (!is_callable($section[$key])) {
                throw self::invalid(\esc_html('log.' . $key), 'Supply a callable returning a string.');
            }
        }
        $option = $section['dbFallbackOption'];
        if ($option !== null) {
            $prefix = 'log.dbFallbackOption';
            if (!is_array($option)) {
                throw self::invalid(\esc_html($prefix), "Supply null or ['name' => ..., 'versionKey' => 'v'|'schema_version'].");
            }
            self::knownKeys($option, ['name', 'versionKey'], $prefix);
            self::requireKey($option, 'name', $prefix);
            self::requireKey($option, 'versionKey', $prefix);
            $name = $option['name'];
            if (!is_string($name) || trim($name) === '' || strpos($name, "\0") !== false) {
                throw self::invalid(\esc_html($prefix . '.name'), 'Supply an option name.');
            }
            if (!in_array($option['versionKey'], ['v', 'schema_version'], true)) {
                throw self::invalid(
                    \esc_html($prefix . '.versionKey'),
                    "Supply the version key your plugin's existing reader of this option requires: 'v' or 'schema_version'."
                );
            }
        }
        $section['rotation'] = self::rotation($section['rotation']);
        $section['redactor'] = self::redaction($section['redactor']);
        return new self($section);
    }

    /** Return the active path in the current WordPress site context. */
    public function path(): string
    {
        $directory = $this->nameFrom('directory');
        $normalized = str_replace('\\', '/', $directory);
        $absolute = $directory !== '' && ($directory[0] === '/' || strpos($directory, '\\\\') === 0
            || preg_match('~^[a-z]:/~i', $normalized) === 1);
        if (!$absolute || strpos($directory, "\0") !== false) {
            throw self::invalid('log.directory', 'Return an absolute local directory.');
        }
        $basename = $this->nameFrom('basename');
        self::assertFilename($basename, 'log.basename');
        return rtrim($directory, '/\\') . '/' . $basename;
    }

    /**
     * Return the configured option, or null for file and PHP error log only.
     *
     * @return array{name: string, versionKey: string}|null
     */
    public function fallbackOption(): ?array
    {
        return $this->config['dbFallbackOption'];
    }

    /** Return whether IP addresses are masked. */
    public function redactIps(): bool
    {
        return $this->config['redactor']['redactIps'];
    }

    /** Build the redactor from the validated log policy. */
    public function redactor(): Redactor
    {
        $config = $this->config['redactor'];
        return new Redactor($this->redactIps(), $config['policy'], $config['secretValues']);
    }

    /** Return the size at which the active file is due to rotate. */
    public function maxBytes(): int
    {
        return $this->config['rotation']['maxBytes'];
    }

    /** @return array<int, string> Archive paths from newest to oldest, keyed by archive number. */
    public function archives(string $active): array
    {
        $paths = [];
        $directory = dirname($active) . '/';
        $basename = basename($active);
        $archiveName = $this->config['rotation']['archiveName'];
        $seen = [
            strtolower($basename) => true,
            strtolower($basename) . '.lock' => true,
            strtolower(basename(DrainRecord::pathFor($basename))) => true,
        ];
        for ($n = 1; $n <= $this->config['rotation']['keep']; $n++) {
            $name = $archiveName === null
                ? $basename . '.' . $n
                : self::invoke($archiveName, 'log.rotation.archiveName', [$n]);
            self::assertFilename($name, 'log.rotation.archiveName');
            $key = strtolower($name);
            if (isset($seen[$key])) {
                throw self::invalid('log.rotation.archiveName', 'Return a distinct name for each archive.');
            }
            $seen[$key] = true;
            $paths[$n] = $directory . $name;
        }
        return $paths;
    }

    /**
     * Notify the plugin after the active file's lines leave it (rename or in-place replacement),
     * while the rotation lock is still owned.
     */
    public function notifyRotated(): void
    {
        $callback = $this->config['rotation']['onRotated'];
        if ($callback !== null) {
            self::invoke($callback, 'log.rotation.onRotated');
        }
    }

    /** @param mixed $section */
    private static function rotation($section): array
    {
        $prefix = 'log.rotation';
        if (!is_array($section)) {
            throw self::invalid(\esc_html($prefix), 'Supply a rotation array.');
        }
        self::knownKeys($section, array_keys(self::ROTATION_DEFAULTS), $prefix);
        $policy = $section + self::ROTATION_DEFAULTS;
        foreach (['maxBytes', 'keep'] as $key) {
            if (!is_int($policy[$key]) || $policy[$key] < 1) {
                throw self::invalid(\esc_html($prefix . '.' . $key), 'Supply a positive integer.');
            }
        }
        if (array_key_exists('archiveName', $section) && !is_callable($policy['archiveName'])) {
            throw self::invalid(\esc_html($prefix . '.archiveName'), 'Supply an archive name callable.');
        }
        if ($policy['onRotated'] !== null && !is_callable($policy['onRotated'])) {
            throw self::invalid(\esc_html($prefix . '.onRotated'), 'Supply a rotation callback or null.');
        }
        return $policy;
    }

    /** @param mixed $section */
    private static function redaction($section): array
    {
        $prefix = 'log.redactor';
        if (!is_array($section)) {
            throw self::invalid(\esc_html($prefix), 'Supply a redaction array.');
        }
        self::knownKeys($section, ['redactIps', 'policy', 'secretValues'], $prefix);
        self::requireKey($section, 'redactIps', $prefix);
        if (!is_bool($section['redactIps'])) {
            throw self::invalid(\esc_html($prefix . '.redactIps'), 'Supply a boolean.');
        }
        $policy = $section + ['policy' => Redactor::DIAGNOSTIC, 'secretValues' => []];
        if (!in_array($policy['policy'], [Redactor::DIAGNOSTIC, Redactor::PRIVATE], true)) {
            throw self::invalid('log.redactor.policy', 'Supply diagnostic or private.');
        }
        $secretValues = $policy['secretValues'];
        if (!is_array($secretValues) || array_values($secretValues) !== $secretValues) {
            throw self::invalid('log.redactor.secretValues', 'Supply a list of non-empty strings.');
        }
        foreach ($secretValues as $secret) {
            if (!is_string($secret) || $secret === '') {
                throw self::invalid('log.redactor.secretValues', 'Supply a list of non-empty strings.');
            }
        }
        return $policy;
    }

    private function nameFrom(string $key): string
    {
        $name = self::invoke($this->config[$key], 'log.' . $key);
        if (!is_string($name)) {
            throw self::invalid(\esc_html('log.' . $key), 'Return a string.');
        }
        return $name;
    }

    /** @param mixed $name */
    private static function assertFilename($name, string $key): void
    {
        if (!is_string($name) || trim($name) === '' || strpbrk($name, "/\\:\0") !== false
            || in_array(strtolower($name), ['.', '..', '.htaccess', 'index.html'], true)) {
            throw self::invalid(\esc_html($key), 'Return one filename inside the log directory.');
        }
    }

    /** @return mixed */
    private static function invoke(callable $callback, string $key, array $args = [])
    {
        try {
            return $callback(...$args);
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = new ConfigError('CONFIG_LOG_CALLBACK_FAILED', \esc_html($key), 'A log callback failed.', 'Check the plugin log callback.', $cause);
            throw $failure;
        }
    }

    private static function knownKeys(array $section, array $allowed, string $prefix): void
    {
        foreach (array_diff(array_keys($section), $allowed) as $key) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html($prefix . '.' . $key), 'Log configuration key is unrecognized.', 'Remove this key.');
        }
    }

    private static function requireKey(array $section, string $key, string $prefix): void
    {
        if (!array_key_exists($key, $section)) {
            throw new ConfigError('CONFIG_MISSING_KEY', \esc_html($prefix . '.' . $key), 'Log configuration key is missing.', 'Supply this required key.');
        }
    }

    private static function invalid(string $key, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', $key, 'Log configuration value is invalid.', $hint);
    }
}
