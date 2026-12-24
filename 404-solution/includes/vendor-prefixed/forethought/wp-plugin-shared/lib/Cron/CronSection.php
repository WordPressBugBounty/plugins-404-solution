<?php
/** Validate cron declarations without executing plugin callbacks. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\LocksSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class CronSection
{
    /** The lease a visitor claims before sending the recovery loopback, under the plugin's own lease prefix. */
    public const LEASE_LOOPBACK = 'cron_recovery_loopback';

    private const CORE_SCHEDULES = ['hourly', 'twicedaily', 'daily'];
    private const EVENT_DEFAULTS = [
        'args' => null, 'schedule' => null, 'first' => null, 'wanted' => null, 'pending' => null,
        'slice' => null, 'lock' => null, 'consume' => 'onComplete', 'on' => 'admin', 'write' => null,
    ];

    public ?string $capability;
    /** @var (callable(string, string, ?array): bool)|null */
    public $admit;
    public string $stallOption;
    /** @var callable(array): mixed The plugin's literal write of the stall option. */
    public $writeStall;
    public string $cooldownTransient;
    /** @var callable(array, int): mixed The plugin's literal write of the cooldown transient. */
    public $writeCooldown;
    public string $recoveryAction;
    /** @var callable(callable): mixed The plugin's literal AJAX subscriptions of the recovery action. */
    public $subscribeRecovery;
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
        self::keys($config, ['capability', 'admit', 'namePrefix', 'names', 'writeStall', 'writeCooldown', 'subscribeRecovery',
            'schedules', 'events'], 'cron');
        $config += ['namePrefix' => $locks->namespace . '_', 'schedules' => [], 'events' => []];
        $capability = $config['capability'] ?? null;
        $admit = $config['admit'] ?? null;
        if ($admit !== null && (!is_callable($admit) || $capability !== null)) {
            throw self::invalid('cron.admit', 'Supply an admission callable in place of cron.capability.');
        }
        if ($admit === null && (!is_string($capability) || trim($capability) === '')) {
            throw self::invalid('cron.capability', 'Supply a WordPress capability or configure cron.admit.');
        }
        $this->capability = $capability;
        $this->admit = $admit;
        $prefix = $config['namePrefix'];
        if (!is_string($prefix) || preg_match('/^[a-z0-9_]+_$/D', $prefix) !== 1) {
            throw self::invalid('cron.namePrefix', 'Supply the plugin WordPress name prefix with a trailing underscore.');
        }
        if ($locks->leasePrefix === null || strpos($locks->leasePrefix, $prefix) !== 0) {
            throw self::invalid('locks.leasePrefix', 'Supply a lease prefix starting with the plugin WordPress name prefix.');
        }
        $this->leasePrefix = $locks->leasePrefix;
        $this->configureNames($config['names'] ?? null, $prefix);
        foreach (['writeStall', 'writeCooldown', 'subscribeRecovery'] as $key) {
            if (!is_callable($config[$key] ?? null)) {
                throw self::invalid(\esc_html('cron.' . $key), 'Supply a callable that writes the declared name as a literal.');
            }
            $this->{$key} = $config[$key];
        }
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
            self::ownedName($outbox, 'sending.cronHook', $prefix, 191);
        }
    }

    /** @param mixed $names */
    private function configureNames($names, string $prefix): void
    {
        if (!is_array($names)) {
            throw self::invalid('cron.names', 'Supply the stall option, cooldown transient, recovery action and both lease names.');
        }
        self::keys($names, ['stallOption', 'cooldownTransient', 'recoveryAction', 'leasePass', 'leaseRearm'], 'cron.names');
        $this->stallOption = self::ownedName($names['stallOption'] ?? null, 'cron.names.stallOption', $prefix, 191);
        $this->cooldownTransient = self::ownedName($names['cooldownTransient'] ?? null, 'cron.names.cooldownTransient', $prefix, 172);
        $this->recoveryAction = self::ownedName($names['recoveryAction'] ?? null, 'cron.names.recoveryAction', $prefix, 191);
        $this->leasePass = self::lockName($names['leasePass'] ?? null, 'cron.names.leasePass');
        $this->leaseRearm = self::lockName($names['leaseRearm'] ?? null, 'cron.names.leaseRearm');
        $leases = [$this->leasePass, $this->leaseRearm, self::LEASE_LOOPBACK];
        if (array_unique($leases) !== $leases || in_array(strtolower($this->stallOption),
            array_map(fn (string $lease): string => $this->leasePrefix . $lease, $leases), true)) {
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
        self::ownedName($event['hook'] ?? null, $path . '.hook', $prefix, 191);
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
        foreach (['first', 'wanted', 'pending', 'slice', 'write'] as $key) {
            if ($event[$key] !== null && !is_callable($event[$key])) {
                throw self::invalid(\esc_html($path . '.' . $key), 'Supply a callable or omit the key.');
            }
        }
        $schedulable = $kind === 'recurring' || ($event['pending'] !== null && $event['args'] !== null);
        if ($schedulable && $event['write'] === null) {
            throw self::invalid(\esc_html($path . '.write'), 'Supply a callable that schedules this hook by its literal name.');
        }
        $lock = $event['lock'];
        if (is_string($lock)) {
            self::lockName($lock, $path . '.lock');
        } elseif (!is_callable($lock) && ($lock !== null || ($event['slice'] !== null && $event['consume'] === 'onComplete'))) {
            throw self::invalid(\esc_html($path . '.lock'), 'Supply a lock name or a callable taking the recovery operation.');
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
