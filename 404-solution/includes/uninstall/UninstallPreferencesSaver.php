<?php
/**
 * Store what the person chose to keep when they deactivate 404 Solution.
 *
 * The shared deactivation survey fires one WordPress action for every
 * submission that carries plugin-owned checkboxes: for Send and for Skip,
 * after the nonce and screen capability are proven and before any report is built;
 * never for Cancel, which posts nothing. This class listens on it and writes
 * abj404_uninstall_preferences, which the uninstaller and the deactivation
 * drain read. The survey's answers are not stored here: they travel in the
 * report the outbox holds, so the option keeps only the keep-or-delete flags
 * and whether feedback is waiting to be sent.
 */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\UserActRequired;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_UninstallPreferencesSaver {

    /** The action the survey job fires: the slug with dashes as underscores, then "_survey_extras". */
    public const EXTRAS_ACTION = '404_solution_survey_extras';

    /** Listen for the dialog's keep-data choices. */
    public static function init(): void {
        add_action(self::EXTRAS_ACTION, array(self::class, 'save'), 10, 3);
    }

    /**
     * Persist the keep-data choices and whether feedback follows.
     *
     * A checkbox the request did not post keeps the data: deleting someone's
     * redirects takes an explicit "0".
     *
     * @param array<string, string> $values The posted extras, '1' or '0' per checkbox.
     * @param string $intent 'submit' when feedback is being sent, 'skip' otherwise.
     * @param string $screen The Plugins screen the survey authorized.
     * @throws UserActRequired When the current user cannot save network-wide choices.
     * @throws PackageError UNINSTALL_PREFERENCES_NOT_SAVED when the stored option does not hold the choices.
     */
    public static function save(array $values, string $intent, string $screen): void {
        $networkWide = $screen === SurveySection::NETWORK_SCREEN;
        if ($networkWide && !current_user_can('manage_network_plugins')) {
            throw new UserActRequired(
                'USER_ACT_CAPABILITY_MISSING', 'survey.extras',
                'The current user cannot manage network plugins.',
                'Use a WordPress account with the manage_network_plugins capability.'
            );
        }

        $option = ABJ_404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES;
        $preferences = ABJ_404_Solution_StorageOptionContracts::prepareForWrite($option, array(
            'delete_redirects' => ($values['keep_redirects'] ?? '1') === '0',
            'delete_logs' => ($values['keep_logs'] ?? '1') === '0',
            'delete_cache' => true, // Cache tables can always be rebuilt.
            'send_feedback' => $intent === 'submit',
        ));

        // Breadcrumb without the survey's answers or contact fields. Not gated on WP_DEBUG:
        // debugMessage() writes at once in debug mode and otherwise buffers the line for the
        // next error, and a failed save below is logged unconditionally.
        $logger = ABJ_404_Solution_ServiceLocator::get('logging');
        if (is_object($logger) && method_exists($logger, 'debugMessage')) {
            $logger->debugMessage('Uninstall preferences received: intent=' . $intent
                . ', delete_redirects=' . ($preferences['delete_redirects'] ? 'true' : 'false')
                . ', delete_logs=' . ($preferences['delete_logs'] ? 'true' : 'false'));
        }

        $written = $networkWide
            ? update_site_option($option, $preferences)
            : update_option($option, $preferences, false);

        // false means "unchanged" as often as "failed": only a stored value that
        // differs from the choices is a real failure.
        if ($written === false) {
            $stored = $networkWide
                ? ABJ_404_Solution_OptionShapeRead::networkArrayValue($option)
                : ABJ_404_Solution_OptionShapeRead::arrayValue($option);
            if ($stored !== $preferences) {
                if (is_object($logger) && method_exists($logger, 'warn')) {
                    $logger->warn('Deactivation preferences were not stored: option ' . $option
                        . ' did not round-trip (multisite=' . (is_multisite() ? '1' : '0') . ', network=' . ($networkWide ? '1' : '0') . ').');
                }
                throw new PackageError(
                    'UNINSTALL_PREFERENCES_NOT_SAVED', 'survey.extras',
                    'The deactivation choices could not be stored.',
                    'Check that the options table is writable.'
                );
            }
        }
    }
}
