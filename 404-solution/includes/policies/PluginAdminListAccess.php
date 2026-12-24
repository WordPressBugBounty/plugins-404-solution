<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Who may change the list of delegated plugin admins (the `plugin_admin_users` option).
 *
 * Owner decision, 2026-12-03 (KD-591), "Real admins only": only a user who holds administrator rights in their own
 * right may change the list, never a delegate the plugin lends access to. Every writer of the option (settings save,
 * restore defaults) and the settings view ask this one question, so the rule has one owner. The answer comes from the
 * registered admin access policy, which computes it without the manage_options the plugin lends on its own screen.
 *
 * This is a class of its own, not a method on PluginAdminAuthorization or PluginAdminAccessPolicy, because both of
 * those shipped before it: a request that began on the previous release holds that release's copy of them in memory
 * while this class (which the release did not have, so it is always the new one) is autoloaded after the update, and a
 * method added to the old copy would not exist there. The policy is therefore asked behind a method_exists guard, and
 * when its copy cannot answer the answer is "no" with a warning: the stored list is kept, which is the safe side.
 */
final class ABJ404_Solution_PluginAdminListAccess {

    /**
     * Whether the signed-in user may change the plugin-admin list. Fails closed when no policy can answer.
     *
     * @return bool
     */
    public static function currentUserMayChange(): bool {
        try {
            $policy = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('admin_access_policy') : null;
            if (is_object($policy) && method_exists($policy, 'currentUserHoldsAdminInOwnRight')) {
                return (bool)$policy->currentUserHoldsAdminInOwnRight();
            }

            self::warn('plugin admin list access resolution failed because admin_access_policy cannot say whether the user holds administrator rights in their own right.');
            return false;
        } catch (\Throwable $e) {
            self::warn('plugin admin list access resolution failed', $e);
            return false;
        }
    }

    private static function warn(string $message, ?\Throwable $throwable = null): void {
        if (function_exists('abj404_logRuntimeWarning')) {
            abj404_logRuntimeWarning($message, $throwable);
            return;
        }

        $line = $message;
        if ($throwable !== null) {
            $line .= ' (code ' . (string)$throwable->getCode() . ') at ' .
                $throwable->getFile() . ':' . (string)$throwable->getLine() .
                ': ' . $throwable->getMessage();
        }
        abj404_logPhpFallback('service-resolution-fallback', $line);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginAdminListAccess::class);
}
