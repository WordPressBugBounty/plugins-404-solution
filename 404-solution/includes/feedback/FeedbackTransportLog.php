<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared diagnostic sink for report collection and delivery adapters.
 *
 * Routes through the plugin's Logging service when the service container is
 * up, falls back to the centralized PHP error-log sink so messages aren't
 * lost in standalone tests or early-boot contexts.
 */
class ABJ_404_Solution_FeedbackTransportLog {

    /**
     * @param string $level 'info' | 'warn' | 'error'
     * @param string $message
     * @return void
     */
    public static function log(string $level, string $message): void {
        if (class_exists('ABJ_404_Solution_ServiceLocator', false)) {
            try {
                $logger = ABJ_404_Solution_ServiceLocator::optional('logging');
                if (is_object($logger)) {
                    if ($level === 'info' && method_exists($logger, 'infoMessage')) {
                        $logger->infoMessage($message);
                        return;
                    }
                    if ($level === 'warn' && method_exists($logger, 'warn')) {
                        $logger->warn($message);
                        return;
                    }
                    if ($level === 'error' && method_exists($logger, 'errorMessage')) {
                        $logger->errorMessage($message);
                        return;
                    }
                }
            } catch (\Throwable $e) {
                abj404_logPhpFallback(
                    'transport-fallback',
                    'Feedback logger lookup failed (' . get_class($e) . ' code ' . $e->getCode() . '); falling back to PHP error log'
                );
            }
        }
        abj404_logPhpFallback('transport-fallback', $message);
    }
}
