<?php
/** Validate the sending section and bind one option per configured stream. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledOutbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;

/**
 * Validated sending settings. Treat the fields as read-only after construction.
 *
 * @phpstan-type SendingStore array{store: SingleOptionStore, codec: RecordCodec, kind: string, variant: ?string, maxItems: int, drainOnly: bool}
 */
final class SendingSection
{
    private const REQUIRED = ['stores', 'cronHook', 'signer', 'projector', 'jsonFlags', 'timeoutSeconds'];
    private const DEFAULTS = [
        'groupBy' => 'none', 'perFingerprintPerDay' => null, 'attemptHooks' => null,
        'retryStatuses' => [], 'currentHome' => null, 'bearer' => null,
    ];
    private const STORE_DEFAULTS = ['codec' => null, 'maxItems' => 50, 'drainOnly' => false];
    private const KINDS = [Report::KIND_ERROR, Report::KIND_USAGE, Report::KIND_SURVEY, Report::KIND_SUPPORT];

    /** @var array<string, SendingStore> Stores keyed by kind or kind:variant. */
    public array $stores;
    /** Whether automatic records merge by fingerprint. */
    public string $groupBy;
    /** Optional maximum new automatic records per fingerprint per UTC day. */
    public ?int $perFingerprintPerDay;
    /** WordPress hook used to drain pending work. */
    public string $cronHook;
    /** Pure plugin request builder. */
    public RequestSignerInterface $signer;
    /** @var PayloadProjectorInterface|JsonBodyProjectorInterface Plugin wire projection. */
    public object $projector;
    /** JSON flags matching the plugin's existing wire. */
    public int $jsonFlags;
    /** Per-attempt WordPress HTTP timeout in seconds. */
    public int $timeoutSeconds;
    /** Optional credential-lifecycle observers. */
    public ?AttemptHooksInterface $attemptHooks;
    /** Optional Bearer site credential for blocking attempts. */
    public ?BearerTokenInterface $bearer;
    /** @var list<int> Additional statuses eligible for retry. */
    public array $retryStatuses;
    /** @var (callable(): string)|null The plugin's existing site-home spelling. */
    public $currentHome;

    private function __construct(array $section)
    {
        foreach ($section as $key => $value) {
            $this->{$key} = $value;
        }
    }

    /**
     * Build the configured job or keep the disabled scaffold.
     *
     * @return DisabledOutbox|Outbox
     */
    public static function job(RuntimeConfig $config): Job
    {
        $section = $config->section('sending');
        return $section === null ? new DisabledOutbox() : new Outbox(self::fromArray($section), $config, new SystemClock());
    }

    /** Parse and validate settings without calling plugin callbacks. */
    public static function fromArray(array $section): self
    {
        self::keys($section, self::REQUIRED, self::DEFAULTS, 'sending');
        $section += self::DEFAULTS;
        $section['stores'] = self::stores($section['stores']);
        self::validatePolicy($section);
        self::validateCallbacks($section);
        return new self($section);
    }

    /**
     * Whether the store for a report kind or kind:variant key finishes its records on their first drain.
     *
     * Read from the raw sending section, so a survey can ask before the outbox is built. A key without a
     * configured codec, and any codec that does not implement PreparingRecordCodec, answers false.
     */
    public static function preparesOnDrain(RuntimeConfig $config, string $key): bool
    {
        $section = $config->section('sending');
        $stores = is_array($section) ? ($section['stores'] ?? null) : null;
        $store = is_array($stores) ? ($stores[$key] ?? null) : null;
        return is_array($store) && ($store['codec'] ?? null) instanceof PreparingRecordCodec;
    }

    /** @return list<string> The options used by the configured outbox stores. */
    public function optionNames(): array
    {
        return array_values(array_map(static fn (array $store): string => $store['store']->name(), $this->stores));
    }

    private static function validatePolicy(array $section): void
    {
        if (!in_array($section['groupBy'], ['fingerprint', 'none'], true)) {
            throw self::invalid('sending.groupBy', 'Use fingerprint or none.');
        }
        if ($section['perFingerprintPerDay'] !== null && !self::positive($section['perFingerprintPerDay'])) {
            throw self::invalid('sending.perFingerprintPerDay', 'Supply a positive integer or null.');
        }
        if (!self::name($section['cronHook'])) {
            throw self::invalid('sending.cronHook', 'Supply a non-empty plugin-owned hook name.');
        }
        if (!is_int($section['jsonFlags']) || $section['jsonFlags'] < 0) {
            throw self::invalid('sending.jsonFlags', 'Supply the integer JSON flags used by the plugin.');
        }
        if (!self::positive($section['timeoutSeconds'])) {
            throw self::invalid('sending.timeoutSeconds', 'Supply a positive timeout in seconds.');
        }
        $retry = $section['retryStatuses'];
        if (!is_array($retry) || array_values($retry) !== $retry) {
            throw self::invalid('sending.retryStatuses', 'Supply a list of HTTP status integers.');
        }
        foreach ($retry as $status) {
            if (!is_int($status) || $status < 100 || $status > 599) {
                throw self::invalid('sending.retryStatuses', 'Supply HTTP status integers from 100 to 599.');
            }
        }
    }

    private static function validateCallbacks(array $section): void
    {
        if (!$section['signer'] instanceof RequestSignerInterface) {
            throw self::invalid('sending.signer', 'Supply a RequestSignerInterface implementation.');
        }
        if (!$section['projector'] instanceof PayloadProjectorInterface && !$section['projector'] instanceof JsonBodyProjectorInterface) {
            throw self::invalid('sending.projector', 'Supply a PayloadProjectorInterface or JsonBodyProjectorInterface implementation.');
        }
        if ($section['attemptHooks'] !== null && !$section['attemptHooks'] instanceof AttemptHooksInterface) {
            throw self::invalid('sending.attemptHooks', 'Supply an AttemptHooksInterface implementation or null.');
        }
        if ($section['bearer'] !== null && !$section['bearer'] instanceof BearerTokenInterface) {
            throw self::invalid('sending.bearer', 'Supply a BearerTokenInterface implementation or null.');
        }
        if ($section['currentHome'] !== null && !is_callable($section['currentHome'])) {
            throw self::invalid('sending.currentHome', 'Supply a callable returning the current home, or null.');
        }
    }

    /** @param mixed $stores @return array<string, SendingStore> */
    private static function stores($stores): array
    {
        if (!is_array($stores) || $stores === []) {
            throw self::invalid('sending.stores', 'Configure at least one kind.');
        }
        $result = [];
        $names = [];
        foreach ($stores as $key => $store) {
            $path = 'sending.stores.' . $key;
            [$kind, $variant] = array_pad(explode(':', (string) $key, 2), 2, null);
            if (!in_array($kind, self::KINDS, true) || ($variant !== null && (!self::name($variant) || strpos($variant, ':') !== false))) {
                throw self::invalid(\esc_html($path), 'Use a report kind or kind:variant.');
            }
            if (!is_array($store)) {
                throw self::invalid(\esc_html($path), 'Supply a store configuration array.');
            }
            self::keys($store, ['layout', 'names'], self::STORE_DEFAULTS, $path);
            $store += self::STORE_DEFAULTS;
            $name = self::optionName($store, $path);
            if (isset($names[strtolower($name)])) {
                throw self::invalid(\esc_html($path . '.names.option'), 'Use one distinct option name per store.');
            }
            $names[strtolower($name)] = true;
            $result[$key] = self::store($store, $name, $kind, $variant, $path);
        }
        return $result;
    }

    private static function optionName(array $store, string $path): string
    {
        if ($store['layout'] !== 'single_option') {
            throw self::invalid(\esc_html($path . '.layout'), 'Use the single_option layout.');
        }
        $names = $store['names'];
        if (!is_array($names)) {
            throw self::invalid(\esc_html($path . '.names'), 'Supply the option name.');
        }
        self::keys($names, ['option'], [], $path . '.names');
        if (!self::name($names['option']) || strlen($names['option']) > 191) {
            throw self::invalid(\esc_html($path . '.names.option'), 'Supply a usable WordPress option name.');
        }
        return $names['option'];
    }

    /** @return SendingStore */
    private static function store(array $store, string $name, string $kind, ?string $variant, string $path): array
    {
        if ($store['codec'] !== null && !$store['codec'] instanceof RecordCodec) {
            throw self::invalid(\esc_html($path . '.codec'), 'Supply a RecordCodec implementation or null.');
        }
        if (!self::positive($store['maxItems'])) {
            throw self::invalid(\esc_html($path . '.maxItems'), 'Supply a positive item limit.');
        }
        if (!is_bool($store['drainOnly']) || ($variant !== null && !$store['drainOnly'])) {
            throw self::invalid(\esc_html($path . '.drainOnly'), 'Supply a boolean and use true for a variant store.');
        }
        return [
            'store' => new SingleOptionStore($name), 'codec' => $store['codec'] ?? new ReportRecordCodec(),
            'kind' => $kind, 'variant' => $variant, 'maxItems' => $store['maxItems'], 'drainOnly' => $store['drainOnly'],
        ];
    }

    private static function keys(array $value, array $required, array $defaults, string $path): void
    {
        foreach (array_diff_key($value, array_fill_keys($required, true) + $defaults) as $key => $unused) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html($path . '.' . $key), 'The sending key is unrecognized.', 'Remove this key.');
        }
        foreach (array_diff_key(array_fill_keys($required, true), $value) as $key => $unused) {
            throw new ConfigError('CONFIG_MISSING_KEY', \esc_html($path . '.' . $key), 'The sending key is required.', 'Supply the missing key.');
        }
    }

    /** @param mixed $value */
    private static function name($value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value && strpos($value, "\0") === false;
    }

    /** @param mixed $value */
    private static function positive($value): bool
    {
        return is_int($value) && $value > 0;
    }

    private static function invalid(string $path, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', $path, 'The sending configuration value is invalid.', $hint);
    }
}
