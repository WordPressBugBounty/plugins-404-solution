<?php


if (!defined('ABSPATH')) {
    exit;
}

/**
 * A token renewal that returned no token: whether Google rejected the grant
 * itself, and the underlying error behind it.
 *
 * Only a rejection means the admin has to connect again. No answer, a server
 * error, a paused sign-in service or an unreadable reply leave the grant in place.
 */
final class ABJ404_Solution_GscRenewalFailure {

    /** The OAuth token endpoint refuses a grant or a client with these, naming the reason in `error`. */
    private const REJECTION_HTTP_CODES = array(400, 401);

    /** @var bool */
    public $grantRejected;

    /** @var string The error as printed inside a translated screen. */
    public $shownDetail;

    /** @var string The error as logged, including whatever words the other end sent. */
    public $loggedDetail;

    private function __construct(bool $grantRejected, string $shownDetail, string $loggedDetail) {
        $this->grantRejected = $grantRejected;
        $this->shownDetail = $shownDetail;
        $this->loggedDetail = $loggedDetail;
    }

    /**
     * @param array<string, mixed>|WP_Error $response
     * @param array<string, mixed> $body The decoded reply, empty when it could not be read.
     */
    public static function fromResponse($response, array $body): self {
        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            return new self(false, $message, $response->get_error_code() . ': ' . $message);
        }
        $httpCode = (int) wp_remote_retrieve_response_code($response);
        $error = isset($body['error']) && is_string($body['error']) ? $body['error'] : '';
        $description = isset($body['error_description']) && is_string($body['error_description'])
            ? $body['error_description'] : '';
        $reason = $error !== '' && $description !== '' ? $error . ': ' . $description : $error . $description;
        $status = 'HTTP ' . $httpCode;
        $detailed = $reason === '' ? $status : $status . ': ' . $reason;
        $rejected = $error !== '' && in_array($httpCode, self::REJECTION_HTTP_CODES, true);
        // Outside a rejection the words may be our sign-in service's own English
        // sentence, which no translated screen may carry.
        return new self($rejected, $rejected ? $detailed : $status, $detailed);
    }
}
