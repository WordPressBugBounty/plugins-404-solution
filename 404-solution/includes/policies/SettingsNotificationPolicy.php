<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Applies notification and email digest settings from the settings form payload.
 */
class ABJ404_Solution_SettingsNotificationPolicy {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger) {
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @return string Any translated validation messages.
     */
    public function apply(array &$options, array $postData): string {
        $message = "";

        $message .= $this->applyAdminNotificationThreshold($options, $postData);
        if (isset($postData['admin_notification_email'])) {
            $email = $postData['admin_notification_email'];
            $options['admin_notification_email'] = wp_strip_all_tags(is_string($email) ? $email : '');
        }
        $message .= $this->applyNotificationFrequency($options, $postData);
        $message .= $this->applyDigestLimit($options, $postData);

        return $message;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     */
    private function applyAdminNotificationThreshold(array &$options, array $postData): string {
        if (!isset($postData['admin_notification'])) {
            return "";
        }

        $rawAdminNotification = is_scalar($postData['admin_notification']) ? $postData['admin_notification'] : '';
        // A type=text field: the admin can type a stray space around a valid
        // number. ExactInteger::read() deliberately does not trim, so trim here.
        if (is_string($rawAdminNotification)) {
            $rawAdminNotification = trim($rawAdminNotification);
        }
        $adminNotification = ABJ404_Solution_ExactInteger::read($rawAdminNotification, 0);
        if ($adminNotification !== null) {
            $options['admin_notification'] = $adminNotification;
            return "";
        }

        if (is_numeric($rawAdminNotification)) {
            return __('Error: Admin notification threshold must be a non-negative number', '404-solution') . ".<BR/>";
        }

        return "";
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     */
    private function applyNotificationFrequency(array &$options, array $postData): string {
        if (!isset($postData['admin_notification_frequency'])) {
            return "";
        }

        $allowedFrequencies = array('instant', 'daily', 'weekly', 'never');
        $freq = sanitize_text_field(
            is_string($postData['admin_notification_frequency']) ? $postData['admin_notification_frequency'] : ''
        );
        if (!in_array($freq, $allowedFrequencies, true)) {
            return __('Error: Invalid email notification frequency selected', '404-solution') . ".<BR/>";
        }

        $options['admin_notification_frequency'] = $freq;
        return "";
    }

    /**
     * Make the digest cron match the frequency that is now stored.
     *
     * The schedule is a consequence of the stored frequency, so the caller runs this only after the checked
     * write succeeded: a refused save stores nothing and must leave the schedule alone, and a request that
     * runs between the policy and the write must not see a schedule for settings nobody has stored. It
     * reads the stored value itself (the repository cache was refreshed by that write) instead of being
     * handed the posted one.
     *
     * @param array<string, mixed> $postData The payload apply() was given.
     * @return void
     */
    public function syncDigestScheduleAfterStore(array $postData): void {
        if (!isset($postData['admin_notification_frequency'])) {
            return;
        }

        $emailDigest = new ABJ404_Solution_EmailDigest(
            ABJ404_Solution_ServiceLocator::get('logs_repository'),
            ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__),
            $this->logger
        );
        $emailDigest->scheduleNextDigest();
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     */
    private function applyDigestLimit(array &$options, array $postData): string {
        if (!isset($postData['admin_notification_digest_limit'])) {
            return "";
        }

        if (is_numeric($postData['admin_notification_digest_limit']) && $postData['admin_notification_digest_limit'] >= 1) {
            $options['admin_notification_digest_limit'] = absint($postData['admin_notification_digest_limit']);
            return "";
        }

        return __('Error: Digest limit must be a number greater than or equal to 1', '404-solution') . ".<BR/>";
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsNotificationPolicy::class);
}
