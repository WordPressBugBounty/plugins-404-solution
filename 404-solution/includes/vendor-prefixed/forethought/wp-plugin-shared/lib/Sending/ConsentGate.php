<?php
/** Policy for automatic delivery and persisted proof of an explicit send. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class ConsentGate
{
    /** Package-owned persisted marker for an explicit user act. */
    public const USER_ACT = 'user_initiated';

    private RuntimeConfig $config;

    /** Keep the plugin's consent reader live for every boundary check. */
    public function __construct(RuntimeConfig $config)
    {
        $this->config = $config;
    }

    /** Read automatic consent now, using RuntimeConfig's fail-closed policy. */
    public function allowsAutomatic(): bool
    {
        return $this->config->consent();
    }

    /** Whether a send may proceed now: an explicit user act always, an automatic one only while consent holds. */
    public function permits(bool $explicit): bool
    {
        return $explicit || $this->allowsAutomatic();
    }

    /** Check the package marker or the plugin codec's legacy attestation. */
    public static function hasUserAct(array $record, RecordCodec $codec): bool
    {
        return ($record[self::USER_ACT] ?? null) === true || $codec->isUserInitiated($record);
    }
}
