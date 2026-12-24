<?php
/** The WordPress HTTP boundary for a single report attempt. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Http;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal Only the outbox delivery workflow calls this transport. */
final class Transport
{
    /** @var list<int> */
    private array $retryStatuses;

    /** Install any plugin-specific retryable status codes. */
    public function __construct(array $retryStatuses = [])
    {
        $this->retryStatuses = $retryStatuses;
    }

    /** Send one signed request and classify the observed response. */
    public function attempt(SignedRequest $request, int $timeout, int $attempt, string $requestId, bool $blocking = true): AttemptResult
    {
        $response = Http::post($request->url, [
            'timeout' => $timeout,
            'headers' => $request->headers,
            'body' => $request->body,
            'blocking' => $blocking,
            'redirection' => 0,
        ]);
        if (\is_wp_error($response)) {
            $code = (string) $response->get_error_code();
            Diagnostic::write(new PackageError(
                'SENDING_HTTP_ERROR',
                'sending.transport.' . $code,
                'WordPress did not receive a report response.',
                'Check the WordPress HTTP error code and outbound connection.'
            ));
            $message = (string) $response->get_error_message();
            $detail = $message === '' ? $code : $code . ': ' . $message;
            return new AttemptResult(0, AttemptResult::RETRYABLE, $attempt, $requestId, '', 'SENDING_HTTP_ERROR', $detail);
        }
        $status = (int) \wp_remote_retrieve_response_code($response);
        $body = (string) \wp_remote_retrieve_body($response);
        return new AttemptResult($status, $this->classify($status), $attempt, $requestId, $body);
    }

    private function classify(int $status): string
    {
        if ($status === 0 || $status === 408 || $status === 429 || ($status >= 500 && $status <= 599)
            || in_array($status, $this->retryStatuses, true)
        ) {
            return AttemptResult::RETRYABLE;
        }
        return $status >= 200 && $status < 300 ? AttemptResult::SUCCESS : AttemptResult::PERMANENT;
    }
}
