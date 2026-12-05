<?php
/** The HTTP parameters produced by a plugin's pure signer. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/** A report request ready for the package's transport. */
final class SignedRequest
{
    /** Destination URL. */
    public string $url;
    /** Request headers. */
    public array $headers;
    /** Exact bytes sent over HTTP after any reversible encoding such as gzip. */
    public string $body;

    /** Supply WordPress HTTP with the signer's request data. */
    public function __construct(string $url, array $headers, string $body)
    {
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
    }
}
