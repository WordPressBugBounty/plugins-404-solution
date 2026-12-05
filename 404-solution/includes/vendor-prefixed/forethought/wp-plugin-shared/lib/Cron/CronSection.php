<?php
/** Validate cron declarations without executing plugin callbacks. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\LocksSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class CronSection
{
    private const CORE_SCHEDULES = ['hourly', 'twicedaily', 'daily'];
    private const EVENT_DEFAULTS = [
        'args' => null, 'schedule' => null, 'first' => null, 'wanted' => null, 'pending' => null,
        'slice' => null, 'lock' => null, 'consume' => 'onComplete', 'on' => 'admin',
    ];

    public string $capability;
    public string $stallOption;
    public string $cooldownPrefix;
    public string $leasePass;
    public string $leaseRearm;
    public string $leasePrefix;
    public array $schedules;
    public array $events = [];

    /** Parse cron for boot or standalone uninstall using the existing locks identity. */
    public static function fromRuntime(RuntimeConfig $runtime, ?LocksSection $locks = null): ?self
    {
        $config = $runtime->section('cron');
        if ($config === null) {
            return null;
        }
        $rawLocks = $runtime->section('locks');
        if ($rawLocks === null) {
            throw self::invalid('locks', 'Configure the locks job before declaring cron events.');
        }
        return new self($runtime, $locks ?? new LocksSection($rawLocks), $config);
    }

    private function __construct(RuntimeConfig $runtime, LocksSection $locks, array $config)
    {
        self::keys($config, ['capability', 'namePrefix', 'names', 'schedules', 'events'], 'cron');
        $config += ['namePrefix' => $locks->namespace . '_', 'schedules' => [], 'events' => []];
        $capability = $config['capability'] ?? null;
        if (!is_string($capability) || trim($capability) === '') {
            throw self::invalid('cron.capability', 'Supply a WordPress capability.');
        }
        $this->capability = $capability;
        $prefix = $config['namePrefix'];
        if (!is_string($prefix) || preg_match('/^[a-z0-9_]+_$/D', $prefix) !== 1) {
            throw self::invalid('cron.namePrefix', 'Supply the plugin WordPress name prefix with a trailing underscore.');
        }
        if ($locks->leasePrefix === null || strpos($locks->leasePrefix, $prefix) !== 0) {
            throw self::invalid('locks.leasePrefix', 'Supply a lease prefix starting with the plugin WordPress name prefix.');
        }
        $this->leasePrefix = $locks->leasePrefix;
        $this->configureNames($config['names'] ?? null, $prefix);
        $this->schedules = self::schedules($config['schedules'], $prefix);
        $events = $config['events'];
        if (!is_array($events) || array_values($events) !== $events) {
            throw self::invalid('cron.events', 'Supply a list of event declarations.');
        }
        $outbox = $runtime->section('sending')['cronHook'] ?? null;
        foreach ($events as $index => $event) {
            $event = $this->event($event, 'cron.events.' . $index, $prefix);
            if ($event['hook'] === $outbox) {
                throw self::invalid(\esc_html('cron.events.' . $index . '.hook'), 'Omit the outbox hook. The sending job supplies its declaration.');
            }
            $this->events[] = $event;
        }
        if ($outbox !== null) {
            self::ownedName($outbox, 'sending.cronHook', $prefix, 172 - strlen($this->cooldownPrefix));
        }
    }

    /** Derive exact cache keys for deactivation as well as the legacy prefix sweep. */
    public function cooldownName(string $hook): string
    {
        return $this->cooldownPrefix . $hook;
    }

    /** @param mixed $names */
    private function configureNames($names, string $prefix): void
    {
        if (!is_array($names)) {
            throw self::invalid('cron.names', 'Supply the stall option, cooldown prefix and both lease names.');
        }
        self::keys($names, ['stallOption', 'cooldownPrefix', 'leasePass', 'leaseRearm'], 'cron.names');
        $this->stallOption = self::ownedName($names['stallOption'] ?? null, 'cron.names.stallOption', $prefix, 191);
        $this->cooldownPrefix = self::ownedName($names['cooldownPrefix'] ?? null, 'cron.names.cooldownPrefix', $prefix, 172);
        $this->leasePass = self::lockName($names['leasePass'] ?? null, 'cron.names.leasePass');
        $this->leaseRearm = self::lockName($names['leaseRearm'] ?? null, 'cron.names.leaseRearm');
        if ($this->leasePass === $this->leaseRearm || in_array(strtolower($this->stallOption), [
            $this->leasePrefix . $this->leasePass, $this->leasePrefix . $this->leaseRearm,
        ], true)) {
            throw self::invalid('cron.names', 'Use a different stored name for the stall option and each lease.');
        }
    }

    /** @param mixed $schedules */
    private static function schedules($schedules, string $prefix): array
    {
        if (!is_array($schedules)) {
            throw self::invalid('cron.schedules', 'Supply a map of custom interval names.');
        }
        foreach ($schedules as $name => $schedule) {
            $path = 'cron.schedules.' . $name;
            self::ownedName($name, $path, $prefix, 191);
            if (!is_array($schedule)) {
                throw self::invalid(\esc_html($path), 'Supply interval and display values.');
            }
            self::keys($schedule, ['interval', 'display'], $path);
            if (!is_int($schedule['interval'] ?? null) || $schedule['interval'] < 1 || !is_string($schedule['display'] ?? null)) {
                throw self::invalid(\esc_html($path), 'Supply a positive interval in seconds and a display string.');
            }
        }
        return $schedules;
    }

    /** @param mixed $event */
    private function event($event, string $path, string $prefix): array
    {
        if (!is_array($event)) {
            throw self::invalid(\esc_html($path), 'Supply an event declaration array.');
        }
        self::keys($event, array_merge(['hook', 'kind'], array_keys(self::EVENT_DEFAULTS)), $path);
        $event += self::EVENT_DEFAULTS;
        self::ownedName($event['hook'] ?? null, $path . '.hook', $prefix, 172 - strlen($this->cooldownPrefix));
        $kind = $event['kind'] ?? null;
        if (!in_array($kind, ['recurring', 'single'], true) || !in_array($event['on'], ['admin', 'any'], true)
            || !in_array($event['consume'], ['before', 'onComplete'], true)) {
            throw self::invalid(\esc_html($path), 'Supply a supported kind, request scope and consume policy.');
        }
        $schedule = $event['schedule'];
        if ($kind === 'recurring' ? !is_string($schedule) || !$this->supports($schedule) : $schedule !== null) {
            throw self::invalid(\esc_html($path . '.schedule'), 'Use a core or declared schedule for recurring events only.');
        }
        if ($event['args'] !== null && !is_array($event['args'])) {
            throw self::invalid(\esc_html($path . '.args'), 'Supply a fixed argument array, or omit args to recover every tuple.');
        }
        foreach (['first', 'wanted', 'pending', 'slice'] as $key) {
            if ($event[$key] !== null && !is_callable($event[$key])) {
                throw self::invalid(\esc_html($path . '.' . $key), 'Supply a callable or omit the key.');
            }
        }
        if ($event['lock'] !== null || ($event['slice'] !== null && $event['consume'] === 'onComplete')) {
            self::lockName($event['lock'], $path . '.lock');
        }
        return $event;
    }

    private function supports(string $schedule): bool
    {
        return isset($this->schedules[$schedule]) || in_array($schedule, self::CORE_SCHEDULES, true)
            || ($schedule === 'weekly' && version_compare(\get_bloginfo('version'), '5.4', '>='));
    }

    /** @param mixed $value */
    private static function ownedName($value, string $path, string $prefix, int $maxLength): string
    {
        if (!is_string($value) || strlen($value) > $maxLength || strpos($value, $prefix) !== 0
            || strlen($value) === strlen($prefix) || preg_match('/^[A-Za-z0-9_.:-]+$/D', $value) !== 1) {
            throw self::invalid(\esc_html($path), 'Supply a name under the plugin WordPress name prefix and keep it within WordPress name limits.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function lockName($value, string $path): string
    {
        if (!is_string($value) || preg_match('/^[a-z0-9_.:-]{1,64}$/D', $value) !== 1) {
            throw self::invalid(\esc_html($path), 'Supply the existing logical lock or lease name.');
        }
        return $value;
    }

    private static function keys(array $values, array $allowed, string $path): void
    {
        foreach (array_diff_key($values, array_fill_keys($allowed, true)) as $key => $unused) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html($path . '.' . $key), 'Cron configuration key is unrecognized.', 'Remove the key.');
        }
    }

    private static function invalid(string $path, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', \esc_html($path), 'Cron configuration is invalid.', \esc_html($hint));
    }
}
