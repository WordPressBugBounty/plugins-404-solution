<?php
/** The plugin's decision about one native PHP error: its level, whether to send it, and whether PHP's handler runs. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** Runs the plugin's `phpErrorPolicy` callback and accepts only a decision of the documented shape. */
final class NativeErrorPolicy
{
    /** The decision when the plugin has no policy, declines (null), throws or answers an invalid shape. */
    public const DEFAULTS = ['level' => 'warning', 'send' => true, 'standardHandler' => false];

    private CaptureSection $section;
    /** @var callable(string, Throwable): void */
    private $diagnose;

    /**
     * Bind the section's callback without invoking it.
     *
     * @param callable(string, Throwable): void $diagnose Records a package failure once per code.
     */
    public function __construct(CaptureSection $section, callable $diagnose)
    {
        $this->section = $section;
        $this->diagnose = $diagnose;
    }

    /**
     * What to do with one native PHP error: the plugin's policy decision, or the defaults when it declines or is invalid.
     *
     * @return array{level: string, send: bool, standardHandler: bool}
     */
    public function decide(array $error): array
    {
        $policy = $this->section->phpErrorPolicy;
        if ($policy === null) {
            return self::DEFAULTS;
        }
        try {
            $decision = $policy($error);
        } catch (Throwable $cause) {
            $code = 'CAPTURE_ERROR_POLICY_FAILED';
            ($this->diagnose)($code, new PackageError(
                $code, 'capture.phpErrorPolicy', 'The native PHP error policy threw.', 'Check the policy callback.', $cause
            ));
            return self::DEFAULTS;
        }
        if ($decision === null) {
            return self::DEFAULTS;
        }
        if (is_array($decision) && array_diff_key($decision, self::DEFAULTS) === []) {
            $decision += self::DEFAULTS;
            $level = $decision['level'];
            if ($level !== 'fatal' && ($level === 'none' || in_array($level, LogEntry::LEVELS, true))
                && is_bool($decision['send']) && is_bool($decision['standardHandler'])
            ) {
                return $decision;
            }
        }
        $code = 'CAPTURE_ERROR_POLICY_INVALID';
        ($this->diagnose)($code, new PackageError(
            $code, 'capture.phpErrorPolicy', 'The native PHP error policy returned an invalid decision.',
            'Return null or a decision with a supported level and boolean delivery and handler settings.'
        ));
        return self::DEFAULTS;
    }
}
