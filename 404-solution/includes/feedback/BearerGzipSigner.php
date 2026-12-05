<?php
/** Gzip the frozen 404 Solution report for the package HTTP transport. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\RequestSignerInterface;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\SignedRequest;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_BearerGzipSigner implements RequestSignerInterface {

    /** Keep WordPress's home URL out of the default User-Agent. */
    public const USER_AGENT = '404 Solution';

    private ?string $endpoint = null;

    /** Install the result of endpoint resolution immediately before signing. */
    public function setEndpoint(?string $endpoint): void {
        $this->endpoint = $endpoint;
    }

    /** Compress the exact JSON bytes. The outbox supplies the Bearer header. */
    public function sign(string $kind, string $body): SignedRequest {
        if ($this->endpoint === null) {
            throw new PackageError(
                'report_endpoint_unavailable', 'sending.endpoint',
                'The report endpoint could not be resolved.', 'Check the report endpoint constant and filter.'
            );
        }
        $gzip = function_exists('gzencode') ? gzencode($body, 6) : false;
        if ($gzip === false) {
            throw new PackageError(
                'gzencode_failed', 'sending.body',
                'The report JSON could not be compressed.', 'Check the PHP zlib extension.'
            );
        }
        return new SignedRequest($this->endpoint, [
            'Content-Type' => 'application/json',
            'Content-Encoding' => 'gzip',
            'User-Agent' => self::USER_AGENT,
        ], $gzip);
    }
}
