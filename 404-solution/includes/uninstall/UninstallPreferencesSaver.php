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

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\UserActRequired;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_UninstallPreferencesSaver {

    /** The action the survey job fires: the slug with dashes as underscores, then "_survey_extras". */
    public const EXTRAS_ACTION = '404_solution_survey_extras';

    /** Listen for the dialog's keep-data choices. */
    public static function init(): void {
        ABJ404_Solution_GuardedHooks::addAction(self::EXTRAS_ACTION, array(self::class, 'save'), 10, 3);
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

        $option = ABJ404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES;
        $preferences = ABJ404_Solution_StorageOptionContracts::prepareForWrite($option, array(
            'delete_redirects' => ($values['keep_redirects'] ?? '1') === '0',
            'delete_logs' => ($values['keep_logs'] ?? '1') === '0',
            'delete_cache' => true, // Cache tables can always be rebuilt.
            'send_feedback' => $intent === 'submit',
        ));

        // Breadcrumb without the survey's answers or contact fields. Not gated on WP_DEBUG:
        // debugMessage() writes at once in debug mode and otherwise buffers the line for the
        // next error, and a failed save below is logged unconditionally.
        $logger = ABJ404_Solution_ServiceLocator::get('logging');
        if (is_object($logger) && method_exists($logger, 'debugMessage')) {
            $logger->debugMessage('Uninstall preferences received: intent=' . $intent
                . ', delete_redirects=' . ($preferences['delete_redirects'] ? 'true' : 'false')
                . ', delete_logs=' . ($preferences['delete_logs'] ? 'true' : 'false'));
        }

        $written = $networkWide
            ? update_site_option(ABJ404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES, $preferences)
            : update_option(ABJ404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES, $preferences, false);

        // A concurrent save can leave this request's cache stale after a false write.
        // Refresh the affected scope before deciding whether the choices were stored.
        if ($written === false) {
            if ($networkWide && is_multisite()) {
                $networkId = get_current_network_id();
                wp_cache_delete($networkId . ':' . $option, 'site-options');
                wp_cache_delete($networkId . ':notoptions', 'site-options');
            } else {
                ABJ404_Solution_OptionCacheInvalidator::site($option);
            }
            $stored = $networkWide
                ? ABJ404_Solution_OptionShapeRead::networkArrayValue($option)
                : ABJ404_Solution_OptionShapeRead::arrayValue($option);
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

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallPreferencesSaver::class);
}
