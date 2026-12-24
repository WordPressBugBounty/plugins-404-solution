<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/PluginLogicDefaults.php';
require_once __DIR__ . '/../settings/StorageOptionContracts.php';
require_once __DIR__ . '/../policies/SettingsRedirectPolicy.php';

/**
 * The one normalized form of a stored settings array: legacy values brought up
 * to date, unset keys filled from the defaults, and a way to tell whether that
 * changed anything. Every function is pure (arrays in, arrays out), so the
 * stored-settings reconciler decides when to read and write a row and this
 * class decides what the row should look like.
 */
final class ABJ404_Solution_SettingsRowNormalizer {

    /**
     * The settings where an emptied box is the admin's choice: a list that means "none", or wrapper markup that means
     * "no wrapper". A stored empty value of any other setting is a blank to refill with its default, but for these the
     * shipped value must not come back on the next read. The suggestion title and no-results templates are
     * deliberately not here: the settings save and read repair an empty template to the shipped one
     * (SettingsSuggestionPolicy::normalizeTemplateOptions).
     */
    private const SETTINGS_WHERE_EMPTY_IS_A_VALUE = array(
        'ignore_dontprocess', 'ignore_doprocess', 'folders_files_ignore', 'auto_trash_junk_patterns',
        'suggest_before', 'suggest_after', 'suggest_entrybefore', 'suggest_entryafter', 'recognized_post_types',
    );

    /**
     * A stored settings array as it should be used: normalized and completed from
     * the defaults. It has converged when that changes nothing, so no write is
     * needed to make the stored row match it.
     *
     * @param array<mixed, mixed> $stored Raw settings array; unnamed keys are not settings.
     * @return array{options: array<string, mixed>, converged: bool}
     */
    public static function view(array $stored): array {
        $normalized = self::normalizeNamedSettings($stored);
        $filled = self::fillDefaults($normalized);
        return array(
            'options' => $filled['options'],
            'converged' => !$filled['missing'] && self::sameSettings($normalized, $stored),
        );
    }

    /**
     * Normalize legacy settings. A damaged numeric key must not make the storage
     * contract discard otherwise valid named settings; unknown names are kept
     * for compatibility.
     *
     * @param array<mixed, mixed> $stored Raw settings array; unnamed keys are not settings.
     * @return array<string, mixed>
     */
    public static function normalizeNamedSettings(array $stored): array {
        $named = self::namedSettingsOnly($stored);
        // Capture legacy intent before storage migrations fill newer keys.
        if (!isset($named['dest404_behavior']) || $named['dest404_behavior'] === '') {
            $dest = $named['dest404page'] ?? '';
            $named['dest404_behavior'] = ABJ404_Solution_SettingsRedirectPolicy::behaviorFromDestination(
                is_string($dest) ? $dest : ''
            );
        }
        return ABJ404_Solution_StorageOptionContracts::normalizeForRead(
            ABJ404_Solution_StorageOptionContracts::OPTION_SETTINGS,
            $named
        );
    }

    /**
     * Fill unset options from the defaults.
     *
     * A stored '' only counts as missing when the default has content to
     * supply; where the default is '' itself the stored row is already
     * complete, and refilling it would rewrite (and lock) on every read. A list the admin may empty on
     * purpose ({@see self::SETTINGS_WHERE_EMPTY_IS_A_VALUE}) is complete
     * when empty too: emptying the box means "none", and the shipped list must not come back.
     *
     * @param array<string, mixed> $options
     * @return array{options: array<string, mixed>, missing: bool}
     */
    public static function fillDefaults(array $options): array {
        $missing = false;
        $emptyIsAValue = self::SETTINGS_WHERE_EMPTY_IS_A_VALUE;
        foreach (ABJ404_Solution_PluginLogicDefaults::defaults() as $key => $value) {
            $emptyMeansMissing = $value !== '' && !in_array($key, $emptyIsAValue, true);
            if (!isset($options[$key]) || ($options[$key] === '' && $emptyMeansMissing)) {
                $options[$key] = $value;
                $missing = true;
            }
        }
        return array('options' => $options, 'missing' => $missing);
    }

    /**
     * Whether two settings maps hold the same entries. Key order carries no
     * meaning, and the storage contract and the writer each put keys in their
     * own order, so a row that has already converged would otherwise compare as
     * "changed" on every read and be rewritten (taking the initialization lock)
     * on every request.
     *
     * @param array<mixed, mixed> $left
     * @param array<mixed, mixed> $right
     */
    public static function sameSettings(array $left, array $right): bool {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right)) {
                return false;
            }
            $other = $right[$key];
            if (is_array($value) && is_array($other)) {
                if (!self::sameSettings($value, $other)) { return false; }
            } elseif ($value !== $other) {
                return false;
            }
        }
        return true;
    }

    /**
     * Keep only the string-keyed entries of a stored settings array: numeric
     * keys are damage, not settings, and the typed consumers take named keys.
     *
     * @param array<mixed, mixed> $stored
     * @return array<string, mixed>
     */
    public static function namedSettingsOnly(array $stored): array {
        $named = array();
        foreach ($stored as $key => $value) {
            if (is_string($key)) { $named[$key] = $value; }
        }
        return $named;
    }
}
