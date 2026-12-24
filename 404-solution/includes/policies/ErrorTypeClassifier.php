<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Classifies PHP errors for the plugin's capture policy and fatal reactions.
 */
class ABJ404_Solution_ErrorTypeClassifier {

    /**
     * @param int $type PHP error type value.
     * @return bool
     */
    public function isFatalType(int $type): bool {
        $fatalTypes = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR);
        return in_array($type, $fatalTypes, true);
    }

    /**
     * Recognize the E_WARNINGs caused by recoverable host restrictions that
     * should stay in the local debug log and never count as plugin errors.
     * The fragments come from report 104 (headers already sent) and report
     * 149 (open_basedir restriction), respectively.
     *
     * @param int $type PHP error type value.
     * @param string $message The original PHP error message.
     * @return bool
     */
    public function isRecoverableHostWarning(int $type, string $message): bool {
        if ($type !== E_WARNING) {
            return false;
        }
        return strpos($message, 'Cannot modify header information - headers already sent') !== false
            || strpos($message, 'open_basedir restriction in effect') !== false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ErrorTypeClassifier::class);
}
