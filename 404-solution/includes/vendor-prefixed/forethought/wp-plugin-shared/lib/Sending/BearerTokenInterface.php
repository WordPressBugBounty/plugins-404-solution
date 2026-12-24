<?php
/** Optional site credential for blocking outbox delivery. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;

/** A Bearer site token the package presents, re-reads and re-registers inside one blocking attempt. */
interface BearerTokenInterface
{
    /** The stored token, read past any object cache; '' when none is stored or it is unusable. No network call, and no change to the credential or the outbox; cache invalidation and a local diagnostic are allowed. */
    public function stored(): string;

    /**
     * Build the registration request for this attempt's report. No network call, and no change to the credential or the outbox; a WordPress filter and a local diagnostic are allowed.
     * $reportUrl is the URL of the attempt's signed report request (the resolved report endpoint); $json is its exact unsigned body.
     */
    public function registration(string $reportUrl, string $json): SignedRequest;

    /**
     * Read the new token from the registration response and persist it; '' when the response carries no usable token.
     * Once the response carries a valid token, it is returned even when persisting it or any notice fails; those failures are logged, not thrown.
     * $replacing is true when the server refused a token earlier in this attempt.
     */
    public function registered(AttemptResult $response, bool $replacing): string;
}
