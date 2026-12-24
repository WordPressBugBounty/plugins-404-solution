<?php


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
 * AJAX handler for restoring plugin settings to canonical defaults.
 *
 * Entry point: wp_ajax_abj404_restore_defaults.
 * Gates: valid nonce ('abj404_restore_defaults') AND plugin admin capability.
 * Action: writes PluginLogicDefaults::defaults() through PluginLogic::updateOptions(),
 * preserving the DB_VERSION key so a settings restore does not trigger a schema downgrade.
 */
class ABJ404_Solution_Ajax_RestoreDefaults {

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    /** @return self */
    public static function getInstance(): self {
        if (self::$instance == null) {
            self::$instance = new ABJ404_Solution_Ajax_RestoreDefaults();
        }
        return self::$instance;
    }

    /**
     * Initialize AJAX handler.
     * @return void
     */
    static function init(): void {
        $me = ABJ404_Solution_Ajax_RestoreDefaults::getInstance();
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_restore_defaults'),
            array($me, 'handleRestoreDefaults'));
    }

    /**
     * Handle the restore-defaults AJAX request. Verifies nonce + admin
     * capability, then overwrites abj404_settings with PluginLogicDefaults::defaults().
     * DB_VERSION is preserved from the current settings so a settings reset
     * does not look like a schema downgrade to DatabaseUpgradesEtc.
     * @return void
     */
    function handleRestoreDefaults(): void {
        $post = ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce('abj404_restore_defaults');
        if ($post === null || !ABJ404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-restore-defaults', $post)) {
            return;
        }

        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');

        $defaults = ABJ404_Solution_PluginLogicDefaults::defaults();

        $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
        if (!is_callable(array($repository, 'getRawSettingsSnapshot'))
            || !is_callable(array($repository, 'updateOptionsChecked'))) {
            wp_send_json_error(array(
                'message' => __('Settings could not be restored because the checked storage writer is unavailable.', '404-solution') . ' [ABJ404_SETTINGS_WRITER_UNAVAILABLE]',
            ), 503);
        }
        // JSON responses terminate PHP without running finally. Keep every response
        // outside the connection-owned lock's lifetime: the hold ends before one is sent.
        $restored = ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'),
            function (ABJ404_Solution_SiteResourceLock $lock) use ($repository, $defaults): bool {
                return $this->restoreOptionsChecked($repository, $defaults, $lock);
            },
            static function (): ?bool {
                return null;
            }
        );
        if ($restored === null) {
            wp_send_json_error(array(
                'message' => __('Settings could not be restored because another update is in progress.', '404-solution') . ' [ABJ404_SETTINGS_WRITE_BUSY]',
            ), 409);
        }
        if (!$restored) {
            wp_send_json_error(array(
                'message' => __('Settings could not be restored. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_RESTORE_REFUSED]',
            ), 409);
        }

        wp_send_json_success(array(
            'message' => __('Settings restored to defaults.', '404-solution'),
        ));
    }

    /**
     * Restore defaults only while their preserved values have a stable raw authority.
     * @param ABJ404_Solution_PluginLogicOptionsResolver $repository
     * @param array<string,mixed> $defaults
     */
    private function restoreOptionsChecked($repository, array $defaults,
        ABJ404_Solution_SiteResourceLock $lock): bool {
        // Preserve DB_VERSION so the restore does not appear as a schema
        // downgrade to the upgrade engine.
        $bound = ABJ404_Solution_BoundSettingsRead::read($repository,
            static fn() => $repository->getOptions(true));
        if ($bound === null) {
            return false;
        }
        $current = $bound['options'];
        $expected = $bound['expected'];
        if (is_array($current) && array_key_exists('DB_VERSION', $current)) {
            $defaults['DB_VERSION'] = $current['DB_VERSION'];
        }
        // KD-591: only a user who holds administrator rights in their own right may change the list of
        // delegated plugin admins, and restoring defaults resets it to empty. A delegate's restore keeps it.
        if (array_key_exists('plugin_admin_users', $current)
            && !ABJ404_Solution_PluginAdminListAccess::currentUserMayChange()) {
            $defaults['plugin_admin_users'] = $current['plugin_admin_users'];
        }
        if ($repository->updateOptionsChecked($defaults, $expected, $lock) !== true) {
            return false;
        }
        return true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_RestoreDefaults::class);
}
