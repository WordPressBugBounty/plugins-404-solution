<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves legacy frontend pipeline collaborators into typed services.
 */
class ABJ404_Solution_FrontendLegacyAdapters {

    /**
     * @param mixed $logsRepository
     * @param mixed $redirectsRepository
     * @return mixed
     */
    function resolveLogsRepository($logsRepository, $redirectsRepository) {
        if ($logsRepository !== null) {
            return $logsRepository;
        }
        if (is_object($redirectsRepository) && method_exists($redirectsRepository, 'getLogsRepo')) {
            try {
                $resolved = $redirectsRepository->getLogsRepo();
                return ($resolved !== null) ? $resolved : $redirectsRepository;
            } catch (\Throwable $e) {
                // allow-silent-catch: Mockery mocks throw if getLogsRepo() has no expectation;
                // legacy tests may still construct a redirects mock without LogsRepo plumbing.
                return (method_exists($redirectsRepository, 'logRedirectHit'))
                    ? $redirectsRepository
                    : ABJ404_Solution_ServiceLocator::get('logs_repository');
            }
        }
        if (is_object($redirectsRepository) && method_exists($redirectsRepository, 'logRedirectHit')) {
            return $redirectsRepository;
        }
        return ABJ404_Solution_ServiceLocator::get('logs_repository');
    }

    /**
     * @param mixed $notFoundResponse
     * @return ABJ404_Solution_NotFoundResponseService
     */
    function resolveNotFoundResponse($notFoundResponse) {
        $resolved = $notFoundResponse !== null ? $notFoundResponse : ABJ404_Solution_ServiceLocator::get('not_found_response');
        if ($resolved instanceof ABJ404_Solution_NotFoundResponseService) {
            return $resolved;
        }
        if (is_object($resolved)) {
            $forceRedirect = array($resolved, 'forceRedirect');
            $sendTo404Page = array($resolved, 'sendTo404Page');
            $thereIsAUserSpecified404Page = array($resolved, 'thereIsAUserSpecified404Page');
            // The canonical 301 is the container's service unless the double writes it itself: the adapter
            // below has none of the service's collaborators, so it cannot write the redirect on its own.
            $sendCanonicalRedirect = is_callable(array($resolved, 'sendCanonicalRedirect'))
                ? array($resolved, 'sendCanonicalRedirect')
                : static function (string $canonicalUrl): bool {
                    $service = ABJ404_Solution_ServiceLocator::get('not_found_response');
                    // A released service has no canonical writer, so the visit carries on to the normal 404.
                    return method_exists($service, 'sendCanonicalRedirect')
                        && $service->sendCanonicalRedirect($canonicalUrl);
                };
            if (is_callable($forceRedirect)
                    && is_callable($sendTo404Page)
                    && is_callable($thereIsAUserSpecified404Page)) {
                return $this->adaptNotFoundResponse(
                    $forceRedirect, $sendTo404Page, $thereIsAUserSpecified404Page, $sendCanonicalRedirect
                );
            }
        }
        throw new InvalidArgumentException('FrontendRequestPipeline requires NotFoundResponseService.');
    }

    /**
     * @param mixed $requestIgnoreNormalizer
     * @param ABJ404_Solution_RequestIgnoreNormalizerDependencies $deps
     * @return ABJ404_Solution_RequestIgnoreNormalizer
     */
    function resolveRequestIgnoreNormalizer($requestIgnoreNormalizer, ABJ404_Solution_RequestIgnoreNormalizerDependencies $deps) {
        if ($requestIgnoreNormalizer instanceof ABJ404_Solution_RequestIgnoreNormalizer) {
            return $requestIgnoreNormalizer;
        }
        if (is_object($requestIgnoreNormalizer)) {
            $initializeIgnoreValues = array($requestIgnoreNormalizer, 'initializeIgnoreValues');
            $tryNormalPostQuery = array($requestIgnoreNormalizer, 'tryNormalPostQuery');
            if (is_callable($initializeIgnoreValues) && is_callable($tryNormalPostQuery)) {
                return $this->adaptRequestIgnoreNormalizer($initializeIgnoreValues, $tryNormalPostQuery);
            }
        }
        return new ABJ404_Solution_RequestIgnoreNormalizer($deps);
    }

    /**
     * @param mixed $previousRequestCookieTracker
     * @param ABJ404_Solution_Logging $logging
     * @return ABJ404_Solution_PreviousRequestCookieTracker
     */
    function resolvePreviousRequestCookieTracker($previousRequestCookieTracker, $logging) {
        if ($previousRequestCookieTracker instanceof ABJ404_Solution_PreviousRequestCookieTracker) {
            return $previousRequestCookieTracker;
        }
        if (is_object($previousRequestCookieTracker)) {
            $setCookieWithPreviousRequest = array($previousRequestCookieTracker, 'setCookieWithPreviousRequest');
            $readCookieWithPreviousRqeuestShort = array($previousRequestCookieTracker, 'readCookieWithPreviousRqeuestShort');
            if (is_callable($setCookieWithPreviousRequest) && is_callable($readCookieWithPreviousRqeuestShort)) {
                return $this->adaptPreviousRequestCookieTracker($readCookieWithPreviousRqeuestShort, $setCookieWithPreviousRequest);
            }
        }
        return new ABJ404_Solution_PreviousRequestCookieTracker($logging);
    }

    /**
     * @param callable $forceRedirect
     * @param callable $sendTo404Page
     * @param callable $thereIsAUserSpecified404Page
     * @param callable $sendCanonicalRedirect
     * @return ABJ404_Solution_NotFoundResponseService
     */
    private function adaptNotFoundResponse($forceRedirect, $sendTo404Page, $thereIsAUserSpecified404Page, $sendCanonicalRedirect) {
        return new class($forceRedirect, $sendTo404Page, $thereIsAUserSpecified404Page, $sendCanonicalRedirect) extends ABJ404_Solution_NotFoundResponseService {
            /** @var \Closure(string, int, mixed, string, bool, ?string): bool */
            private \Closure $forceRedirectCallback;
            /** @var \Closure(string, string, bool, mixed): void */
            private \Closure $sendTo404PageCallback;
            /** @var \Closure(mixed): bool */
            private \Closure $thereIsAUserSpecified404PageCallback;
            /** @var \Closure(string): bool */
            private \Closure $sendCanonicalRedirectCallback;

            function __construct(callable $forceRedirect, callable $sendTo404Page, callable $thereIsAUserSpecified404Page, callable $sendCanonicalRedirect) {
                $this->forceRedirectCallback = \Closure::fromCallable($forceRedirect);
                $this->sendTo404PageCallback = \Closure::fromCallable($sendTo404Page);
                $this->thereIsAUserSpecified404PageCallback = \Closure::fromCallable($thereIsAUserSpecified404Page);
                $this->sendCanonicalRedirectCallback = \Closure::fromCallable($sendCanonicalRedirect);
            }

            function sendCanonicalRedirect(string $canonicalUrl): bool {
                return (bool)call_user_func($this->sendCanonicalRedirectCallback, $canonicalUrl);
            }

            function forceRedirect(string $location, int $status = 302, $type = -1, string $requestedURL = '', bool $isCustom404 = false, ?string $queryMode = null): bool {
                return (bool)call_user_func($this->forceRedirectCallback, $location, $status, $type, $requestedURL, $isCustom404, $queryMode);
            }

            function sendTo404Page(string $requestedURL, string $reason = '', bool $useUserSpecified404 = true, $optionsOverride = null): void {
                call_user_func($this->sendTo404PageCallback, $requestedURL, $reason, $useUserSpecified404, $optionsOverride);
            }

            function thereIsAUserSpecified404Page($dest404page): bool {
                return (bool)call_user_func($this->thereIsAUserSpecified404PageCallback, $dest404page);
            }
        };
    }

    /**
     * @param callable $initializeIgnoreValues
     * @param callable $tryNormalPostQuery
     * @return ABJ404_Solution_RequestIgnoreNormalizer
     */
    private function adaptRequestIgnoreNormalizer($initializeIgnoreValues, $tryNormalPostQuery) {
        return new class($initializeIgnoreValues, $tryNormalPostQuery) extends ABJ404_Solution_RequestIgnoreNormalizer {
            /** @var \Closure(string, string): void */
            private \Closure $initializeIgnoreValuesCallback;
            /** @var \Closure(array<string, mixed>, ABJ404_Solution_FrontendPipelineTrace|null): void */
            private \Closure $tryNormalPostQueryCallback;

            function __construct(callable $initializeIgnoreValues, callable $tryNormalPostQuery) {
                $this->initializeIgnoreValuesCallback = \Closure::fromCallable($initializeIgnoreValues);
                $this->tryNormalPostQueryCallback = \Closure::fromCallable($tryNormalPostQuery);
            }

            function initializeIgnoreValues(string $urlRequest, string $urlSlugOnly): void {
                call_user_func($this->initializeIgnoreValuesCallback, $urlRequest, $urlSlugOnly);
            }

            function tryNormalPostQuery(array $options, ?ABJ404_Solution_FrontendPipelineTrace $trace = null): void {
                call_user_func($this->tryNormalPostQueryCallback, $options, $trace);
            }
        };
    }

    /**
     * @param callable $readCookieWithPreviousRqeuestShort
     * @param callable $setCookieWithPreviousRequest
     * @return ABJ404_Solution_PreviousRequestCookieTracker
     */
    private function adaptPreviousRequestCookieTracker($readCookieWithPreviousRqeuestShort, $setCookieWithPreviousRequest) {
        return new class($readCookieWithPreviousRqeuestShort, $setCookieWithPreviousRequest) extends ABJ404_Solution_PreviousRequestCookieTracker {
            /** @var \Closure(): string */
            private \Closure $readCookieWithPreviousRqeuestShortCallback;
            /** @var \Closure(): void */
            private \Closure $setCookieWithPreviousRequestCallback;

            function __construct(callable $readCookieWithPreviousRqeuestShort, callable $setCookieWithPreviousRequest) {
                $this->readCookieWithPreviousRqeuestShortCallback = \Closure::fromCallable($readCookieWithPreviousRqeuestShort);
                $this->setCookieWithPreviousRequestCallback = \Closure::fromCallable($setCookieWithPreviousRequest);
            }

            function readCookieWithPreviousRqeuestShort(): string {
                $value = call_user_func($this->readCookieWithPreviousRqeuestShortCallback);
                return is_string($value) ? $value : '';
            }

            function setCookieWithPreviousRequest(): void {
                call_user_func($this->setCookieWithPreviousRequestCallback);
            }
        };
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendLegacyAdapters::class);
}
