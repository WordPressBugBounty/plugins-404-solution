<?php

// allow-no-test-found: covered by tests/SetupWizardFormSubmissionTest.php through setup wizard form submission entry points.

if (!defined('ABSPATH')) {
    exit;
}
/**
 * Reads and persists setup wizard state.
 */
class ABJ_404_Solution_SetupWizardOptionStore {

    public const OPTION_NAME = 'abj404_setup_completed';

    /**
     * Return true when the setup wizard has already been completed.
     *
     * @return bool
     */
    public static function isComplete(): bool {
        $completed = ABJ_404_Solution_OptionShapeRead::scalar(self::OPTION_NAME, '');
        return !empty($completed);
    }

    /**
     * Persist today's setup completion marker.
     *
     * @return void
     */
    public static function markCompleteToday(): void {
        update_option(self::OPTION_NAME, gmdate('Y-m-d', ABJ_404_Solution_ServiceLocator::clock()->now()));
    }

    /**
     * Return the currently persisted plugin options.
     *
     * @return array<string,mixed>
     */
    public static function loadPluginOptions(): array {
        $optionsRepository = ABJ_404_Solution_ServiceLocator::get('options_repository');
        $options = $optionsRepository->getOptions();
        return is_array($options) ? $options : array();
    }

    /**
     * Return the site administrator email used by setup decisions.
     */
    public static function adminEmail(): string {
        $adminEmail = get_option('admin_email');
        return is_string($adminEmail) ? $adminEmail : '';
    }

}
