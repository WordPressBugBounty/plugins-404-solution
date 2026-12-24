<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../settings/StorageOptionContracts.php';
require_once __DIR__ . '/Dest404PageFence.php';

/**
 * Decides whether the value WordPress filtered on its way into the settings row
 * may be written: it is string-keyed, it keeps the storage contract, and its
 * 404 destination can be published.
 */
final class ABJ404_Solution_SettingsValueAdmission {

    /**
     * Why the value may not be written, or empty when it may. Contract
     * violations name fields and types only, so the answer is safe to log.
     *
     * @param mixed $candidate The value after every option filter has run.
     * @param array{status:string,value:string} $expected The row the write replaces.
     * @return string
     */
    public static function refusal($candidate, array $expected, ABJ404_Solution_Dest404PageFence $fence): string {
        $value = self::stringKeyed($candidate);
        if ($value === null) {
            return 'value-not-string-keyed';
        }
        $violations = ABJ404_Solution_StorageOptionContracts::validateCurrentValue(
            ABJ404_Solution_StorageOptionContracts::OPTION_SETTINGS, $value
        );
        if (!empty($violations)) {
            $more = count($violations) - 1;
            return 'value-breaks-contract (' . reset($violations)
                . ($more > 0 ? '; ' . $more . ' more' : '') . ')';
        }
        return $fence->isFreshlyPublishable($value, $expected) ? '' : 'destination-unpublishable';
    }

    /**
     * @param mixed $candidate
     * @return array<string,mixed>|null
     */
    private static function stringKeyed($candidate): ?array {
        if (!is_array($candidate)) {
            return null;
        }
        $value = array();
        foreach ($candidate as $key => $item) {
            if (!is_string($key)) {
                return null;
            }
            $value[$key] = $item;
        }
        return $value;
    }
}
