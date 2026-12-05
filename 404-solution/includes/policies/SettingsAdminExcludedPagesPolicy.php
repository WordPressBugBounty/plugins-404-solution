<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies plugin-admin-user and excluded-page settings.
 */
class ABJ_404_Solution_SettingsAdminExcludedPagesPolicy {

    /** @var ABJ_404_Solution_Functions */
    private $functions;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ_404_Solution_Functions $functions
     * @param ABJ_404_Solution_Logging $logger
     */
    public function __construct($functions, $logger) {
        $this->functions = $functions;
        $this->logger = $logger;
    }

    /**
     * Apply the submitted list of delegated plugin admins, for a user who may change it.
     *
     * Owner decision, 2026-12-03 (KD-591), "Real admins only": only a user who holds administrator rights
     * in their own right may change the list. A delegate's save leaves the stored list as it is whatever
     * the payload says, and an attempt to change it is logged. The read-only field posts the stored list
     * back unchanged, and that is not an attempt.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @return string Empty string; kept for section-updater message contract.
     */
    public function applyAdminUsers(array &$options, array $postData): string {
        if (!isset($postData['plugin_admin_users'])) {
            return "";
        }

        $pluginAdminUsers = $postData['plugin_admin_users'];
        if (is_array($pluginAdminUsers)) {
            $pluginAdminUsers = array_filter($pluginAdminUsers, function ($value) {
                return is_scalar($value) && (bool)$this->functions->removeEmptyCustom((string)$value);
            });
        }

        if (!ABJ_404_Solution_PluginAdminListAccess::currentUserMayChange()) {
            $this->warnIfAdminListChangeRefused($options['plugin_admin_users'] ?? '', $pluginAdminUsers);
            return "";
        }

        $options['plugin_admin_users'] = $pluginAdminUsers;
        return "";
    }

    /**
     * Log a refused change to the plugin admin list. Counts and the user id only: the logins are record
     * contents and stay out of the log.
     *
     * @param mixed $stored
     * @param mixed $submitted
     */
    private function warnIfAdminListChangeRefused($stored, $submitted): void {
        $storedLogins = $this->adminLogins($stored);
        $submittedLogins = $this->adminLogins($submitted);
        if ($storedLogins === $submittedLogins) {
            return;
        }

        $this->logger->warn('Refused a change to the plugin admin list from user ' . (int)get_current_user_id()
            . ', who does not hold administrator rights in their own right (stored: ' . count($storedLogins)
            . ' logins, submitted: ' . count($submittedLogins) . ' logins). The stored list was kept.');
    }

    /**
     * The logins in a stored or submitted list, one comparable spelling each, however the list is held
     * (the stored option is a newline-separated string or an array).
     *
     * @param mixed $list
     * @return array<int, string>
     */
    private function adminLogins($list): array {
        if (is_string($list)) {
            $list = $this->functions->explodeNewline($list);
        }
        if (!is_array($list)) {
            return array();
        }

        $logins = array();
        foreach ($list as $login) {
            if (is_scalar($login) && trim((string)$login) !== '') {
                $logins[] = strtolower(trim((string)$login));
            }
        }
        return $logins;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @return string Empty string; kept for section-updater message contract.
     */
    public function applyExcludedPages(array &$options, array $postData): string {
        if (is_array($options['excludePages[]'])) {
            $this->logger->warn("Exclude pages settings lost.");
            $options['excludePages[]'] = '';
        }

        if (isset($postData['excludePages[]'])) {
            $this->replaceExcludedPages($options, $postData['excludePages[]']);
        } else {
            $this->clearExcludedPages($options);
        }

        return "";
    }

    /**
     * @param array<string, mixed> $options
     * @param mixed $rawExcludedPages
     */
    private function replaceExcludedPages(array &$options, $rawExcludedPages): void {
        $excludePages = is_array($rawExcludedPages) ? $rawExcludedPages : array($rawExcludedPages);
        $encodedPages = json_encode($excludePages);
        $options['excludePages[]'] = is_string($encodedPages) ? $encodedPages : '';
    }

    /** @param array<string, mixed> $options */
    private function clearExcludedPages(array &$options): void {
        $options['excludePages[]'] = null;
    }
}
