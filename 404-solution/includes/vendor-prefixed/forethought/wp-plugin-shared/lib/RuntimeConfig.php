<?php
/** Top-level configuration and automatic-send consent for one plugin. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use Throwable;

/** Validated configuration, with per-job parsing delegated to job factories. */
final class RuntimeConfig
{
    private const REQUIRED = ['slug', 'version', 'scopePaths', 'consent'];
    private const JOB_SECTIONS = ['capture', 'log', 'sending', 'survey', 'database', 'locks', 'uninstall', 'cron'];

    private array $config;
    private bool $loggedConsentFailure = false;

    private function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Validate the runtime keys without running any plugin callbacks.
     *
     * @throws ConfigError If a top-level key is missing, unknown or invalid.
     */
    public static function fromArray(array $config): self
    {
        $allowed = array_flip(array_merge(self::REQUIRED, self::JOB_SECTIONS, ['tablePrefix']));
        foreach (array_keys(array_diff_key($config, $allowed)) as $key) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html((string) $key), 'Runtime configuration key is unrecognized.', 'Remove this key.');
        }
        foreach (self::REQUIRED as $key) {
            if (!array_key_exists($key, $config)) {
                throw new ConfigError('CONFIG_MISSING_KEY', \esc_html($key), 'Runtime configuration key is missing.', 'Supply this required key.');
            }
        }
        foreach (['slug', 'version'] as $key) {
            if (!is_string($config[$key]) || trim($config[$key]) === '') {
                throw self::invalid(\esc_html($key), 'Supply a non-empty string.');
            }
        }
        self::validateScopePaths($config['scopePaths']);
        if (!is_callable($config['consent'])) {
            throw self::invalid('consent', 'Supply a callable returning a boolean.');
        }
        $config += ['tablePrefix' => 'wordpress'];
        if (!in_array($config['tablePrefix'], ['wordpress', 'lowercase'], true)) {
            throw self::invalid('tablePrefix', 'Use wordpress or lowercase.');
        }
        foreach (self::JOB_SECTIONS as $key) {
            if (array_key_exists($key, $config) && !is_array($config[$key])) {
                throw self::invalid(\esc_html($key), 'Supply a job configuration array or omit this section.');
            }
        }
        return new self($config);
    }

    /** Return the owning plugin's slug. */
    public function slug(): string
    {
        return $this->config['slug'];
    }

    /** Return the owning plugin's version. */
    public function version(): string
    {
        return $this->config['version'];
    }

    /** Return how this plugin maps WordPress prefixes for its own tables. */
    public function tablePrefixMode(): string
    {
        return $this->config['tablePrefix'];
    }

    /** Map the WordPress prefix while preserving the configured table suffix. */
    public static function physicalTablePrefix(string $mode, string $wordpressPrefix): string
    {
        return $mode === 'lowercase' ? strtolower($wordpressPrefix) : $wordpressPrefix;
    }

    /** @return list<string> Absolute plugin paths in caller order. */
    public function scopePaths(): array
    {
        return $this->config['scopePaths'];
    }

    /** Return a job's raw section, or null if the plugin omitted it. */
    public function section(string $job): ?array
    {
        return in_array($job, self::JOB_SECTIONS, true) ? ($this->config[$job] ?? null) : null;
    }

    /** Read fresh consent and fail closed on any error or non-boolean result. */
    public function consent(): bool
    {
        try {
            $value = ($this->config['consent'])();
        } catch (Throwable $cause) {
            return $this->denyConsent(new ConfigError(
                'CONFIG_CONSENT_FAILED',
                'consent',
                'The consent callable threw.',
                'Check the plugin consent reader.',
                $cause
            ));
        }
        if (is_bool($value)) {
            return $value;
        }
        return $this->denyConsent(new ConfigError(
            'CONFIG_CONSENT_NOT_BOOLEAN',
            'consent',
            'The consent callable did not return a boolean.',
            'Return true or false from the plugin consent reader.'
        ));
    }

    private function denyConsent(ConfigError $error): bool
    {
        if (!$this->loggedConsentFailure) {
            $this->loggedConsentFailure = true;
            Diagnostic::write($error);
        }
        return false;
    }

    /** @param mixed $paths */
    private static function validateScopePaths($paths): void
    {
        $hint = 'Supply a list of absolute paths.';
        if (!is_array($paths) || array_values($paths) !== $paths) {
            throw self::invalid('scopePaths', \esc_html($hint));
        }
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
                throw self::invalid('scopePaths', \esc_html($hint));
            }
            $absolute = $path[0] === '/' || substr($path, 0, 2) === '\\\\'
                || preg_match('~^[a-z]:/~i', str_replace('\\', '/', $path)) === 1;
            if (!$absolute) {
                throw self::invalid('scopePaths', \esc_html($hint));
            }
        }
    }

    private static function invalid(string $key, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', $key, 'Runtime configuration value is invalid.', $hint);
    }
}
