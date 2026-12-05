<?php
/** Convert a shared sending result into the support response fields. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Receipt;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_FeedbackReceiptDiagnostics {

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
            $redactor = ABJ_404_Solution_ServiceLocator::optional('pii_redactor');
            if (!$redactor instanceof ABJ_404_Solution_PiiRedactor) {
                ABJ_404_Solution_FeedbackTransportLog::log('warn',
                    'abj404_transport: server detail redactor unavailable (server_detail_redactor_unavailable)');
                return '';
            }
            $text = $redactor->redact($text);
        } catch (Throwable $cause) {
            ABJ_404_Solution_FeedbackTransportLog::log('warn', 'abj404_transport: server detail redaction failed (server_detail_redaction_failed)');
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
