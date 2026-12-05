<?php
/** Validate the optional capture section and bind its existing runtime sinks. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;

/** Validated capture options. Treat the fields as read-only after construction. */
final class CaptureSection
{
    private const DEFAULTS = [
        'reserveBytes' => 262144, 'beaconFile' => null, 'beaconContext' => null, 'includeMessage' => true,
        'phpErrorPolicy' => null, 'failureFrame' => null,
    ];

    /** Bytes reserved while the request runs, released before shutdown capture. */
    public int $reserveBytes;

    /** @var (callable(): (string|null))|null Resolves the plugin-owned local beacon path at boot. */
    public $beaconFile;

    /** @var (callable(): mixed)|null Plugin callback whose return value is validated on use. */
    public $beaconContext;

    /** Include the original diagnostic message after redaction. */
    public bool $includeMessage;

    /** @var (callable(array): (array|null))|null Classifies scoped native PHP errors. */
    public $phpErrorPolicy;

    /** @var (callable(): (array|null))|null Reads prepared request data for the runtime fatal beacon. */
    public $failureFrame;

    private function __construct(array $section)
    {
        $this->reserveBytes = $section['reserveBytes'];
        $this->beaconFile = $section['beaconFile'];
        $this->beaconContext = $section['beaconContext'];
        $this->includeMessage = $section['includeMessage'];
        $this->phpErrorPolicy = $section['phpErrorPolicy'];
        $this->failureFrame = $section['failureFrame'];
    }

    /**
     * Build the capture job with the runtime's log and outbox, or keep the disabled job.
     *
     * @return DisabledCapture|ErrorCapture
     */
    public static function job(RuntimeConfig $config, Log $log, Outbox $outbox): Job
    {
        $section = $config->section('capture');
        return $section === null ? new DisabledCapture()
            : new ErrorCapture(self::fromArray($section), $config, $log, $outbox, new SystemClock());
    }

    /** Validate settings without running any plugin callable. */
    public static function fromArray(array $section): self
    {
        foreach (array_keys(array_diff_key($section, self::DEFAULTS)) as $key) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html('capture.' . $key), 'Capture configuration key is unrecognized.', 'Remove this key.');
        }

        $section += self::DEFAULTS;
        if (!is_int($section['reserveBytes']) || $section['reserveBytes'] < 1) {
            throw self::invalid('reserveBytes', 'Supply a positive byte count.');
        }
        if (!is_bool($section['includeMessage'])) {
            throw self::invalid('includeMessage', 'Supply true or false.');
        }
        foreach (['beaconFile', 'beaconContext', 'phpErrorPolicy', 'failureFrame'] as $key) {
            if ($section[$key] !== null && !is_callable($section[$key])) {
                throw self::invalid(\esc_html($key), 'Supply a callable or null.');
            }
        }
        return new self($section);
    }

    private static function invalid(string $key, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', 'capture.' . $key, 'Capture configuration value is invalid.', $hint);
    }
}
