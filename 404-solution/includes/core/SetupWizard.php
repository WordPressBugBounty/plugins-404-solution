<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../repositories/SiteResourceLock.php';
require_once __DIR__ . '/../settings/BoundSettingsRead.php';

/**
 * Raised when a setup wizard presentation asset cannot be loaded.
 */
class ABJ404_Solution_SetupWizardAssetException extends RuntimeException {
}

/**
 * Setup Wizard for first-time plugin configuration
 * Shows a welcome modal on first visit to 404 Solution admin pages
 *
 * @since 3.0.5
 */
class ABJ404_Solution_SetupWizard {

    /**
     * Option name for storing setup completion date
     */
    const OPTION_NAME = ABJ404_Solution_SetupWizardOptionStore::OPTION_NAME;

    /**
     * Initialize the setup wizard functionality
     * @return void
     */
    public static function init(): void {
        // Handle form submission immediately (must run before any output)
        // This is called early during plugin load, so we check and handle here
        // handleFormSubmission() verifies the nonce and reads the form; here only the request method is needed.
        if (is_admin() && RequestInput::method() === 'POST') {
            // Use admin_init to ensure WordPress is fully loaded for nonce verification
            ABJ404_Solution_GuardedHooks::addAction('admin_init', array(__CLASS__, 'handleFormSubmission'), 1);
        }

        // AJAX handler for skip/close (no page reload needed)
        ABJ404_Solution_GuardedHooks::addAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_dismiss_setup_wizard'), array(__CLASS__, 'handleAjaxDismiss'));

        // Enqueue assets and output modal on 404 Solution pages
        ABJ404_Solution_GuardedHooks::addAction('admin_enqueue_scripts', array(__CLASS__, 'enqueueAssets'));
    }

    /**
     * Handle AJAX dismiss (skip/close) - no settings changed, just mark complete
     * @return void
     */
    public static function handleAjaxDismiss(): void {
        ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce('abj404_setup_wizard');

        ABJ404_Solution_SetupWizardOptionStore::markCompleteToday();

        // Response is intentionally minimal; the UI uses a fire-and-forget request.
        wp_send_json_success(array('message' => ''));
    }

    /**
     * Check if setup wizard should be shown
     *
     * @return bool True if wizard should display
     */
    private static function shouldShowWizard() {
        return !ABJ404_Solution_SetupWizardOptionStore::isComplete();
    }

    /**
     * Check if current page is a 404 Solution admin page
     *
     * @return bool True if on 404 Solution page
     */
    private static function isPluginPage() {
        if (!is_admin()) {
            return false;
        }

        // Check for the plugin's page parameter
        return RequestInput::query()->line('page') === 'abj404_solution';
    }

    /**
     * Handle form submission for setup wizard
     * @return void
     */
    public static function handleFormSubmission(): void {
        // Check if this is our form submission
        $post = RequestInput::post();
        $action = $post->line('abj404_setup_wizard_action');
        if ($action === null) {
            return;
        }

        // Verify nonce with error feedback (Bug #10 fix)
        $nonce = $post->line('abj404_setup_wizard_nonce');
        if ($nonce === null || !wp_verify_nonce($nonce, 'abj404_setup_wizard')) {
            wp_die(
                esc_html__('Security check failed. Please try again.', '404-solution'),
                esc_html__('Error', '404-solution'),
                array('response' => 403, 'back_link' => true)
            );
        }

        // Verify plugin-admin access with error feedback (Bug #10 fix)
        if (!ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin()) {
            wp_die(
                esc_html__('You do not have permission to access this page.', '404-solution'),
                esc_html__('Error', '404-solution'),
                array('response' => 403, 'back_link' => true)
            );
        }

        $answers = ABJ404_Solution_SetupWizardAnswerPolicy::answersFromRequest($post);

        // If user clicked "Save & Get Started", apply their settings
        if ($action === 'save') {
            $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
            $checkedWriter = is_callable(array($repository, 'getRawSettingsSnapshot'))
                && is_callable(array($repository, 'updateOptionsChecked'));
            if (!$checkedWriter) {
                wp_die(
                    esc_html__('Settings could not be saved because the checked storage writer is unavailable. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_WRITER_UNAVAILABLE]',
                    esc_html__('Error', '404-solution'), array('response' => 503, 'back_link' => true)
                );
            }
            $saved = ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'),
                static function (ABJ404_Solution_SiteResourceLock $lock) use ($repository, $answers): bool {
                    $written = self::saveAnswersChecked($repository, $answers, $lock);
                    if ($written) {
                        // Completion is durable only after the checked settings write.
                        ABJ404_Solution_SetupWizardOptionStore::markCompleteToday();
                    }
                    return $written;
                },
                static function (): ?bool {
                    return null;
                }
            );
            // wp_die terminates PHP without running finally. Respond only
            // after the connection-owned lock has been released.
            if ($saved === null) {
                wp_die(
                    esc_html__('Settings could not be saved because another update is in progress. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_WRITE_BUSY]',
                    esc_html__('Error', '404-solution'), array('response' => 409, 'back_link' => true)
                );
            }
            if (!$saved) {
                wp_die(
                    esc_html__('Settings could not be saved. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_SAVE_REFUSED]',
                    esc_html__('Error', '404-solution'), array('response' => 409, 'back_link' => true)
                );
            }
        } else {
            ABJ404_Solution_SetupWizardOptionStore::markCompleteToday();
        }

        $redirect_url = ABJ404_Solution_SetupWizardAnswerPolicy::redirectPath($answers);
        $destination = admin_url($redirect_url);
        if (!ABJ404_Solution_RedirectLoopGuard::permitsDestination($destination)) {
            ABJ404_Solution_WPNotices::respondToRedirectRefusal($destination);
            // Keep rendering this admin page. The guard queues the existing
            // plugin notice so the refusal is visible without a new surface.
            return;
        }
        wp_safe_redirect($destination);
        exit;
    }

    /**
     * Apply answers only against the exact settings snapshot which produced them.
     * This operation returns refusal so its caller can release the lock before responding.
     * @param ABJ404_Solution_PluginLogicOptionsResolver $repository
     * @param array{q1:string,q2:string,q3:string} $answers
     */
    private static function saveAnswersChecked($repository, array $answers,
        ABJ404_Solution_SiteResourceLock $lock): bool {
        // Keep the answer base and the raw compare authority paired: the options read may repair or
        // default-persist the row while the lock is held, and the checked write refuses if it moved.
        $bound = ABJ404_Solution_BoundSettingsRead::read($repository,
            static fn(): array => ABJ404_Solution_SetupWizardOptionStore::loadPluginOptions());
        if ($bound === null) {
            return false;
        }
        $options = $bound['options'];
        $expected = $bound['expected'];
        $options = ABJ404_Solution_SetupWizardAnswerPolicy::applyToOptions(
            $options, $answers, ABJ404_Solution_SetupWizardOptionStore::adminEmail()
        );
        try {
            $saved = $repository->updateOptionsChecked($options, $expected, $lock);
        } catch (Throwable $e) {
            ABJ404_Solution_ServiceLocator::get('logging')->warn('Setup settings write refused: ' . $e->getMessage());
            $saved = false;
        }
        if ($saved !== true) {
            return false;
        }
        return true;
    }

    /**
     * Enqueue assets on 404 Solution admin pages
     *
     * @param string $hook Current admin page hook
     * @return void
     */
    public static function enqueueAssets(string $hook): void {
        // Only load on 404 Solution pages
        if (!self::isPluginPage()) {
            return;
        }

        // Only load if wizard should be shown
        if (!self::shouldShowWizard()) {
            return;
        }

        // Only for users authorized for this plugin admin surface.
        if (!ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin()) {
            return;
        }

        // The stylesheet and the footer script, with its translated strings.
        ABJ404_Solution_SetupWizardPresenter::enqueueAssets();

        // Output modal HTML in footer; WordPress prints footer scripts after admin_footer.
        ABJ404_Solution_GuardedHooks::addAction('admin_footer', array(__CLASS__, 'outputModalHTML'));
    }

    /**
     * Output the modal HTML structure
     * @return void
     */
    public static function outputModalHTML(): void {
        ABJ404_Solution_SetupWizardPresenter::outputModalHTML();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(
        ABJ404_Solution_SetupWizardAssetException::class,
        ABJ404_Solution_SetupWizard::class
    );
}
