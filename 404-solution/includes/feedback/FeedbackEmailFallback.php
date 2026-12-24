<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/FeedbackTransportLog.php';

/**
 * First-failure mail fallback. Both delivery channels use the same frozen
 * JSON, including the original reply address and diagnostic evidence.
 */
class ABJ404_Solution_FeedbackEmailFallback {

    /**
     * Send the exact report JSON and return whether WordPress confirmed mail.
     */
    public static function send(string $payloadJson, string $type): bool {
        if (!function_exists('wp_mail')) {
            ABJ404_Solution_FeedbackTransportLog::log('warn', 'abj404_transport: wp_mail is unavailable (email_unavailable)');
            return false;
        }
        $payload = json_decode($payloadJson, true, 513, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new ABJ404_Solution_FeedbackReportError(
                'report_mail_payload_invalid', 'The frozen email fallback payload is invalid.',
                'Check the report projection and outbox record.'
            );
        }
        $mail = $type === 'support_request'
            ? self::supportRequest($payload, $payloadJson)
            : self::genericReport($payload, $payloadJson, $type);
        $to = defined('ABJ404_AUTHOR_EMAIL') ? ABJ404_AUTHOR_EMAIL : 'support@forethought-studio.com';
        $headers = array('Content-Type: text/plain; charset=UTF-8');
        if ($mail['reply'] !== '') {
            $headers[] = 'Reply-To: ' . $mail['reply'];
        }
        $confirmed = wp_mail($to, $mail['subject'], $mail['body'], $headers) === true;
        if (!$confirmed) {
            ABJ404_Solution_FeedbackTransportLog::log(
                'warn', 'abj404_transport: wp_mail() did not confirm a send (email_unconfirmed)'
            );
        }
        return $confirmed;
    }

    /**
     * @param array<mixed, mixed> $payload
     * @return array{subject: string, body: string, reply: string}
     */
    private static function genericReport(array $payload, string $payloadJson, string $type): array {
        return [
            'subject' => sprintf('[404 Solution] %s report (HTTP fallback) v%s',
                $type, self::text($payload['plugin_version'] ?? null)),
            'body' => $payloadJson,
            'reply' => self::replyAddress($payload['contact_email'] ?? null),
        ];
    }

    /**
     * Build the wp_mail() body for type='support_request' fallbacks. The
     * user-facing fields (their message and reply address) lead the body so
     * a reviewer can act on the request without scrolling past the
     * diagnostic block. The standard payload dump and any captured log
     * excerpt follow as appendices.
     *
     * @param array<mixed, mixed> $payload
     * @return array{subject: string, body: string, reply: string}
     */
    private static function supportRequest(array $payload, string $payloadJson): array {
        $version = self::text($payload['plugin_version'] ?? null);

        $userMessage = self::text($payload['user_message'] ?? null);
        $replyEmail = self::replyAddress($payload['reply_email'] ?? null);
        $triggeredFrom = self::text($payload['triggered_from'] ?? null);
        $logExcerpt = self::text($payload['debug_log_excerpt'] ?? null);

        $bodyLines = array();
        $bodyLines[] = '=== USER SUPPORT REQUEST ===';
        $bodyLines[] = '';
        $bodyLines[] = 'Reply-To: ' . ($replyEmail !== '' ? $replyEmail : '(not provided)');
        $bodyLines[] = 'Triggered from: ' . ($triggeredFrom !== '' ? $triggeredFrom : '(unknown)');
        $bodyLines[] = '';
        $bodyLines[] = '--- User message ---';
        $bodyLines[] = $userMessage !== '' ? $userMessage : '(no message provided)';
        $bodyLines[] = '';
        $bodyLines[] = '=== DIAGNOSTICS ===';
        $bodyLines[] = '';
        $bodyLines[] = 'Plugin version: ' . $version;
        $bodyLines[] = 'PHP version: ' . self::text($payload['php_version'] ?? null);
        $bodyLines[] = 'WP version: ' . self::text($payload['wp_version'] ?? null);
        $bodyLines[] = 'DB: ' . self::text($payload['db_type'] ?? null) . ' ' . self::text($payload['db_version'] ?? null);
        $bodyLines[] = 'Site URL: ' . self::text($payload['site_url'] ?? null);
        $bodyLines[] = 'Multisite: ' . (!empty($payload['is_multisite']) ? 'yes' : 'no');
        $bodyLines[] = '';
        if ($logExcerpt !== '') {
            $bodyLines[] = '=== DEBUG LOG EXCERPT ===';
            $bodyLines[] = '';
            $bodyLines[] = $logExcerpt;
            $bodyLines[] = '';
        }
        $bodyLines[] = '=== FULL PAYLOAD (JSON) ===';
        $bodyLines[] = $payloadJson;

        return [
            'subject' => sprintf('[404 Solution] Support request v%s', $version),
            'body' => implode("\n", $bodyLines),
            'reply' => $replyEmail,
        ];
    }

    /** @param mixed $value Frozen display field. */
    private static function text($value): string {
        return is_scalar($value) ? (string)$value : '';
    }

    /** @param mixed $address Frozen Reply-To field. */
    private static function replyAddress($address): string {
        return is_string($address) ? $address : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackEmailFallback::class);
}
