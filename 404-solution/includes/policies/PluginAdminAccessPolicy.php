<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/PluginAdminAuthorization.php';

/**
 * Authorization policy: decides whether the current WordPress user
 * counts as a "plugin admin" for 404 Solution and grants the
 * `manage_options` capability on the plugin's own admin screens via
 * the `user_has_cap` filter.
 *
 * Owns logic previously hosted on PluginLogic (userIsPluginAdmin and
 * the static override_user_can_access_admin_page filter callback).
 * Composed through ABJ404_Solution_ServiceLocator::get('admin_access_policy'). The static
 * `wpUserHasCapFilter` is wired into WordPress by
 * WordPressHookRegistrar::registerAdminHooks() during bootstrap so the
 * filter signature matches WP's expectations.
 */
class ABJ404_Solution_PluginAdminAccessPolicy {

    /**
     * Avoid infinite recursion when current_user_can() re-enters via filter.
     * @var bool
     */
    private static $checkingIsAdmin = false;

    /** @var self|null */
    private static $instance = null;

    /** @var object|null */
    private $optionsRepo;

    /** @var object|null */
    private $functions;

    /** @var object|null */
    private $logger;

    /**
     * @param object|null $optionsRepo Anything responding to getOptions($skipDbCheck)
     * @param object|null $functions   Functions facade (removeEmptyCustom, explodeNewline)
     * @param object|null $logger      Logger facade (debugMessage)
     */
    public function __construct($optionsRepo = null, $functions = null, $logger = null) {
        $this->optionsRepo = $optionsRepo;
        $this->functions = $functions;
        $this->logger = $logger;
    }

    /** @return self */
    public static function getInstance(): self {
        if (self::$instance !== null) {
            return self::$instance;
        }
        self::$instance = new self();
        return self::$instance;
    }

    /**
     * Test-seam: install an externally-constructed instance, or pass null to
     * clear the cached singleton. Accepting null keeps a uniform contract with
     * the other singletons' setInstance() seams (M105 singleton-reset).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance(?self $instance): void {
        self::$instance = $instance;
    }

    /** Test-seam reset. @return void */
    public static function reset(): void {
        self::$instance = null;
        self::$checkingIsAdmin = false;
    }

    /**
     * Resolve the registered policy and return the current plugin-admin decision.
     *
     * Production call sites should use this accessor instead of reading
     * WordPress capabilities directly. The method fails closed when service
     * resolution is unavailable and logs the underlying context where possible.
     *
     * @return bool
     */
    public static function currentUserCanAccessPluginAdmin(): bool {
        return ABJ404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin();
    }

    /**
     * Whether the current WP user qualifies as a 404 Solution admin.
     *
     * Capability sources, ORed together:
     *   - manage_options or the administrator role
     *   - multisite super admin
     *   - presence in the plugin's plugin_admin_users option (login match)
     *
     * The result then runs through the abj404_userIsPluginAdmin filter
     * so site owners can override either direction.
     *
     * Recursion-safe: re-entry returns false to avoid the filter chain
     * looping back into itself.
     *
     * @return bool
     */
    public function isPluginAdmin(): bool {
        if (self::$checkingIsAdmin) {
            return false;
        }

        self::$checkingIsAdmin = true;
        try {
            $options = $this->loadOptions();
            $logger = $this->logger !== null ? $this->logger : ABJ404_Solution_ServiceLocator::get('logging');
            $logger = is_object($logger) ? $logger : null;
            $currentUserName = $this->currentUserName();
            $capability = $this->currentUserAdminCapability();

            $isPluginAdmin = $capability['is_plugin_admin'] ||
                $this->currentUserIsListedPluginAdmin($options, $currentUserName);

            $filtered = apply_filters('abj404_userIsPluginAdmin', $isPluginAdmin);

            $this->logPluginAdminDecision(
                $logger,
                $options,
                $currentUserName,
                $capability['can_manage_options'],
                $isPluginAdmin,
                (bool) $filtered
            );

            return (bool) $filtered;
        } finally {
            self::$checkingIsAdmin = false;
        }
    }

    /**
     * Whether the signed-in user holds administrator rights in their own right:
     * manage_options or the administrator role as WordPress computes them, or a
     * multisite super admin. Being listed in plugin_admin_users, the
     * abj404_userIsPluginAdmin filter and the manage_options this plugin lends a
     * delegate on its own screen (wpUserHasCapFilter) do not count, so a delegate
     * is never mistaken for a real administrator.
     *
     * @return bool
     */
    public function currentUserHoldsAdminInOwnRight(): bool {
        return $this->currentUserAdminCapability()['is_plugin_admin'];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadOptions(): array {
        $optionsRepo = $this->optionsRepo !== null ? $this->optionsRepo : ABJ404_Solution_ServiceLocator::get('options_repository');
        if (!is_object($optionsRepo) || !method_exists($optionsRepo, 'getOptions')) {
            return array();
        }

        try {
            if (method_exists($optionsRepo, 'getPluginAdminUsersOption')) {
                return array(
                    'plugin_admin_users' => $optionsRepo->getPluginAdminUsersOption(),
                );
            }
            $resolvedOptions = $optionsRepo->getOptions(true);
            return is_array($resolvedOptions) ? $resolvedOptions : array();
        } catch (\Throwable $e) {
            $this->warn('plugin admin option lookup failed (code ' .
                $e->getCode() . '): ' . $e->getMessage());
            return array();
        }
    }

    /**
     * What WordPress itself says about the signed-in user, without the grant this
     * plugin adds. On the plugin's own screen wpUserHasCapFilter() makes
     * current_user_can('manage_options') true for a delegate; it asks isPluginAdmin(),
     * which answers false while $checkingIsAdmin is set, so the flag is held for the
     * reads and put back as it was (isPluginAdmin() already holds it).
     *
     * @return array{can_manage_options: bool, is_plugin_admin: bool}
     */
    private function currentUserAdminCapability(): array {
        $canManageOptions = false;
        $hasAdministratorRole = false;
        $wasChecking = self::$checkingIsAdmin;
        self::$checkingIsAdmin = true;
        try {
            $canManageOptions = function_exists('current_user_can') && current_user_can('manage_options');
            $hasAdministratorRole = function_exists('current_user_can') && current_user_can('administrator');
        } catch (\Throwable $e) {
            $this->warn('plugin admin capability lookup failed (code ' .
                $e->getCode() . '): ' . $e->getMessage());
        } finally {
            self::$checkingIsAdmin = $wasChecking;
        }

        $isPluginAdmin = $canManageOptions || $hasAdministratorRole;
        if (function_exists('is_multisite') && is_multisite() && function_exists('is_super_admin') && is_super_admin()) {
            $isPluginAdmin = true;
        }

        return array(
            'can_manage_options' => $canManageOptions,
            'is_plugin_admin' => $isPluginAdmin,
        );
    }

    /** @return string|null */
    private function currentUserName() {
        global $current_user;
        if (!isset($current_user) || !isset($current_user->user_login)) {
            return null;
        }

        return is_string($current_user->user_login) ? $current_user->user_login : null;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function currentUserIsListedPluginAdmin(array $options, ?string $currentUserName): bool {
        if ($currentUserName === null || $currentUserName === '') {
            return false;
        }

        $extraAdmins = isset($options['plugin_admin_users']) ? $options['plugin_admin_users'] : array();
        $extraAdmins = $this->normalizeExtraAdmins($extraAdmins);
        return in_array($this->loginKey($currentUserName), $extraAdmins, true);
    }

    /**
     * The one spelling a login is compared in. WordPress matches a login without regard to letter case
     * (get_user_by('login') runs WHERE user_login = %s under the users table's case-insensitive collation
     * and trims the value first), so the list and the signed-in user's login are both reduced to this key
     * before they are compared, whatever case the administrator typed or the account was created with.
     */
    private function loginKey(string $login): string {
        $functions = $this->functions !== null ? $this->functions : ABJ404_Solution_ServiceLocator::get('functions');
        $login = trim($login);
        return is_object($functions) && method_exists($functions, 'strtolower')
            ? (string) $functions->strtolower($login)
            : strtolower($login);
    }

    /**
     * The listed logins as comparison keys (see loginKey()), whether the option is held as an array or as
     * the newline-separated text the settings textarea saves.
     *
     * @param mixed $extraAdmins
     * @return array<int, string>
     */
    private function normalizeExtraAdmins($extraAdmins): array {
        $functions = $this->functions !== null ? $this->functions : ABJ404_Solution_ServiceLocator::get('functions');

        if (is_array($extraAdmins)) {
            if (is_object($functions) && method_exists($functions, 'removeEmptyCustom')) {
                $extraAdmins = array_filter($extraAdmins, array($functions, 'removeEmptyCustom'));
            } else {
                // Same rule as removeEmptyCustom(): a user named "0" is not an empty entry.
                $extraAdmins = array_filter($extraAdmins, static fn($name): bool => $name !== null && $name !== false && $name !== '');
            }
            return array_map(array($this, 'loginKey'), $this->stringList($extraAdmins));
        }

        if (is_string($extraAdmins) && is_object($functions) && method_exists($functions, 'explodeNewline')) {
            $splitAdmins = $functions->explodeNewline($extraAdmins);
            // explodeNewline() has already dropped the empty lines; a further bare array_filter() would drop a user named "0".
            return is_array($splitAdmins) ? array_map(array($this, 'loginKey'), $this->stringList($splitAdmins)) : array();
        }

        return array();
    }

    /**
     * @param array<int|string, mixed> $values
     * @return array<int, string>
     */
    private function stringList(array $values): array {
        $strings = array();
        foreach ($values as $value) {
            if (is_scalar($value)) {
                $strings[] = (string) $value;
            }
        }
        return $strings;
    }

    /**
     * @param object|null $logger
     * @param array<string, mixed> $options
     * @return void
     */
    private function logPluginAdminDecision(?object $logger, array $options, ?string $currentUserName, bool $canManageOptions, bool $isPluginAdmin, bool $filtered): void {
        if (($filtered && $filtered === $isPluginAdmin) || !is_object($logger) || !method_exists($logger, 'debugMessage')) {
            return;
        }

        $logger->debugMessage(
            "userIsPluginAdmin detail: result=" . ($filtered ? 'true' : 'false') .
            ", pre-filter=" . ($isPluginAdmin ? 'true' : 'false') .
            ", manage_options=" . ($canManageOptions ? 'yes' : 'no') .
            ", user=" . ($currentUserName !== null ? $currentUserName : '(none)') .
            ", plugin_admin_users=[" . esc_html($this->extraAdminsSummary($options)) . "]" .
            ($filtered !== $isPluginAdmin ? ", NOTE: abj404_userIsPluginAdmin filter changed the result" : "")
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function extraAdminsSummary(array $options): string {
        $rawExtra = isset($options['plugin_admin_users']) ? $options['plugin_admin_users'] : array();
        if (is_string($rawExtra)) {
            return $rawExtra;
        }
        if (!is_array($rawExtra)) {
            return '';
        }

        return implode(', ', $this->normalizeExtraAdmins($rawExtra));
    }

    private function warn(string $message): void {
        $logger = $this->logger !== null ? $this->logger : (class_exists('ABJ404_Solution_ServiceLocator', false) ? ABJ404_Solution_ServiceLocator::optional('logging') : null);
        if (is_object($logger) && method_exists($logger, 'warn')) {
            $logger->warn($message);
            return;
        }

        abj404_logPhpFallback('service-resolution-fallback', $message);
    }

    /**
     * `user_has_cap` filter callback: while a plugin admin is viewing one
     * of the plugin's own admin screens, grant `manage_options` so WP's
     * capability gate lets them through even if their WP role does not.
     *
     * The grant is for the signed-in user only. This filter runs for every
     * `user_can($someUser, ...)` as well as `current_user_can()`, and
     * isPluginAdmin() answers about the signed-in user, so a check about any
     * other user is left exactly as WordPress computed it (KD-589).
     *
     * Static because WordPress invokes filter callbacks by name with a
     * fixed (allcaps, caps, args, user) signature.
     *
     * @param array<string, bool> $allcaps
     * @param array<int, string>  $caps
     * @param array<int, mixed>   $args
     * @param mixed               $user The \WP_User the capability is being checked for.
     * @return array<string, bool>
     */
    public static function wpUserHasCapFilter($allcaps, $caps, $args, $user) {
        if (!is_admin()) {
            return $allcaps;
        }

        try {
            // Core list screens can check capabilities for every item they load.
            if (!self::isRequestForPluginAdminPage()) {
                return $allcaps;
            }

            // isPluginAdmin() describes the signed-in user, so it may only
            // widen the answer for that same user.
            if (!self::isSignedInUser($user)) {
                return $allcaps;
            }

            $policy = ABJ404_Solution_ServiceLocator::get('admin_access_policy');
            if (!is_object($policy) || !method_exists($policy, 'isPluginAdmin')) {
                return $allcaps;
            }

            if ($policy->isPluginAdmin()) {
                $allcaps['manage_options'] = true;
            }
        } catch (\Throwable $e) {
            // user_has_cap fires on every current_user_can() check across
            // all of wp-admin, often many times per page load. A transient
            // failure resolving this plugin's services must not fatal the
            // whole admin page for an unrelated capability check; returning
            // $allcaps unchanged is also the safe failure mode for an
            // authorization filter (it withholds the extra grant rather
            // than risking one).
            if (function_exists('abj404_logRuntimeWarning')) {
                abj404_logRuntimeWarning('wpUserHasCapFilter failed', $e);
            }
        }

        return $allcaps;
    }

    /**
     * Whether the user a capability check is asking about is the signed-in
     * user. Id 0 is WordPress's "nobody" and never matches, so an
     * unauthenticated request (0 on both sides) is not treated as a match, and
     * anything that does not carry a whole-number id is not the signed-in user.
     *
     * @param mixed $user The `user_has_cap` filter's `$user` argument.
     */
    private static function isSignedInUser($user): bool {
        if (!is_object($user) || !isset($user->ID)) {
            return false;
        }
        $checkedId = ABJ404_Solution_ExactInteger::read($user->ID, 1);
        return $checkedId !== null && $checkedId === (int)get_current_user_id();
    }

    /**
     * Whether the current request is actually loading THIS plugin's own admin
     * screen. Scopes the manage_options grant above as narrowly as the
     * user_has_cap filter allows.
     *
     * Binds the two signals WordPress itself uses to route an admin page:
     *   - the `page` query var must EXACTLY equal the plugin page slug
     *     (ABJ404_PP), not merely contain it as a substring, AND
     *   - the current admin file ($pagenow) must be the parent the plugin
     *     registers its menu under: 'admin.php' for the top-level menu
     *     (menuLocation=settingsLevel) or 'options-general.php' for the
     *     Settings submenu (see WordPress_Connector::addMainSettingsPageLink).
     *
     * Without both, a delegated plugin admin (a user listed in
     * plugin_admin_users who lacks manage_options) could decorate any wp-admin
     * URL with the plugin slug and pick up manage_options request-wide:
     * e.g. users.php?s=abj404_solution (slug as a substring) or
     * options.php?page=abj404_solution (right slug, wrong admin file).
     *
     * @return bool
     */
    public static function isRequestForPluginAdminPage(): bool {
        $pagenow = isset($GLOBALS['pagenow']) && is_string($GLOBALS['pagenow'])
            ? $GLOBALS['pagenow'] : '';

        return ($pagenow === 'admin.php' || $pagenow === 'options-general.php')
            && self::currentAdminPageQueryVar() === ABJ404_PP;
    }

    /** Whether WordPress is handling a core list entry point, including custom post types. Delete with 4.4.3 update support: current callers use CoreAdminListRequest. */
    public static function isRequestForCoreAdminList(): bool {
        return ABJ404_Solution_CoreAdminListRequest::isRequested();
    }

    /**
     * Resolve the `page` admin query var from the sanitized UserRequest query
     * string (the same source the filter has always trusted), or null when it
     * is absent or cannot be determined.
     *
     * @return string|null
     */
    private static function currentAdminPageQueryVar(): ?string {
        $userRequest = ABJ404_Solution_UserRequest::getInstance();
        $queryParts = $userRequest !== null ? $userRequest->getQueryString() : null;
        if (!is_string($queryParts) || $queryParts === '') {
            return null;
        }

        $parsed = array();
        parse_str($queryParts, $parsed);

        return isset($parsed['page']) && is_string($parsed['page']) ? $parsed['page'] : null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginAdminAccessPolicy::class);
}
