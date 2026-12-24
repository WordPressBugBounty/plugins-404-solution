<?php
/** Convert a shared sending result into the support response fields. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Receipt;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_FeedbackReceiptDiagnostics {

    /** @return array{http_status: int|null, http_reason: string, http_detail: string} */
    public static function read(?Receipt $receipt, ?Throwable $failure): array {
        if ($failure !== null) {
            $code = $failure->getCode();
            return self::fields(null, is_string($code) && $code !== '' ? $code : 'send_threw',
                $failure instanceof PackageError ? '' : get_class($failure));
        }
        $result = $receipt !== null ? $receipt->result : null;
        if ($result === null) {
            return self::fields(null, 'not_attempted', '');
        }
        if ($result->status === 0) {
            return self::fields(null, $result->reason === 'SENDING_HTTP_ERROR' ? 'wp_error' : $result->reason, $result->detail);
        }
        $detail = $result->status >= 200 && $result->status < 300 ? '' : self::serverDetail($result->body);
        return self::fields($result->status, 'http_' . $result->status, $detail);
    }

    /** @return array{http_status: int|null, http_reason: string, http_detail: string} */
    private static function fields(?int $status, string $reason, string $detail): array {
        return ['http_status' => $status, 'http_reason' => $reason, 'http_detail' => $detail];
    }

    private static function serverDetail(string $body): string {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) && is_scalar($decoded['message'] ?? null) ? trim((string)$decoded['message']) : '';
        $field = is_array($decoded) && is_scalar($decoded['field'] ?? null) ? trim((string)$decoded['field']) : '';
        $text = $message === '' ? trim($body) : $message . ($field === '' ? '' : ' [field=' . $field . ']');
        if ($text === '') {
            return '';
        }
        try {
            $text = (new Redactor())->redact($text);
        } catch (Throwable $cause) {
            ABJ404_Solution_FeedbackTransportLog::log('warn', 'abj404_transport: server detail redaction failed ('
                . ($cause instanceof PackageError ? $cause->getCode() : get_class($cause)) . ')');
            return '';
        }
        $text = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', wp_check_invalid_utf8($text, true)) ?? '');
        $bounded = substr($text, 0, 240);
        while (preg_match('//u', $bounded) !== 1) {
            $bounded = substr($bounded, 0, -1);
        }
        return $bounded;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackReceiptDiagnostics::class);
}
