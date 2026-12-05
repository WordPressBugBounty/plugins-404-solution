<?php
/** Classification and response data from one report attempt. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\RedactionError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;

/** Delivery result passed by value to plugin observers. */
final class AttemptResult
{
    /** The response confirms success. */
    public const SUCCESS = 'success';
    /** The report remains queued for the next attempt. */
    public const RETRYABLE = 'retryable';
    /** The report cannot be delivered on this request ID. */
    public const PERMANENT = 'permanent';

    /** HTTP status, or zero if WordPress did not receive a response. */
    public int $status;
    /** One of the classified outcomes. */
    public string $outcome;
    /** Attempt number for the stable request ID, beginning with one. */
    public int $attempt;
    /** Stored replay identifier. */
    public string $requestId;
    /** At most 4096 response bytes for plugin token handling. */
    public string $body;
    /**
     * Package code naming why there is no HTTP status (SENDING_HTTP_ERROR, SENDING_SIGNER_FAILED,
     * SENDING_TRANSPORT_FAILED, SENDING_RECORD_INVALID). Empty when a status exists or WordPress
     * returned neither a status nor a WP_Error.
     */
    public string $reason;
    /** Redacted, single-line, at most 240 bytes: the underlying cause. */
    public string $detail;

    /** Describe a classified HTTP result. */
    public function __construct(
        int $status,
        string $outcome,
        int $attempt,
        string $requestId,
        string $body = '',
        string $reason = '',
        string $detail = ''
    ) {
        $this->status = $status;
        $this->outcome = $outcome;
        $this->attempt = $attempt;
        $this->requestId = $requestId;
        $this->body = substr($body, 0, 4096);
        $this->reason = $reason;
        $this->detail = self::bound($detail);
    }

    private static function bound(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = str_replace(array_merge(array_map('chr', range(0, 31)), ["\x7F"]), ' ', $text);
        try {
            $text = (new Redactor())->redact($text);
        } catch (RedactionError $error) {
            return (string) $error->getCode();
        }
        $text = trim($text);
        if (strlen($text) <= 240) {
            return $text;
        }
        $cut = substr($text, 0, 240);
        if (preg_match('//u', $text) === 1) {
            for ($dropped = 0; $dropped < 3 && preg_match('//u', $cut) !== 1; $dropped++) {
                $cut = substr($cut, 0, -1);
            }
        }
        return $cut;
    }
}
