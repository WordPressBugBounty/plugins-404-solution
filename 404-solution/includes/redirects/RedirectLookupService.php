<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves request URLs to active or existing redirect rows.
 */
class ABJ404_Solution_RedirectLookupService {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_RedirectLookupRepository */
    private $lookupRepository;

    /** @var ABJ404_Solution_PluginLogicUrlNormalization|null */
    private $urlNormalization;

    /**
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_RedirectLookupRepository $lookupRepository
     * @param ABJ404_Solution_PluginLogicUrlNormalization|null $urlNormalization
     */
    public function __construct(
        $functions,
        ABJ404_Solution_RedirectLookupRepository $lookupRepository,
        ?ABJ404_Solution_PluginLogicUrlNormalization $urlNormalization = null
    ) {
        $this->f = $functions;
        $this->lookupRepository = $lookupRepository;
        $this->urlNormalization = $urlNormalization;
    }

    /**
     * @param string $url
     * @param bool $degradedMode
     * @return array<string, mixed>
     */
    public function getActiveRedirectForURL($url, $degradedMode = false): array {
        $candidates = $this->normalizedCandidates($url);
        $exact = $this->findFirstCandidate($candidates, function($candidate) use ($degradedMode) {
            return $this->lookupRepository->getActiveRedirectForNormalizedUrl($candidate, $degradedMode);
        });
        if (!empty($exact['last_error']) || ABJ404_Solution_ExactInteger::readOr($exact['id'] ?? null, 1, 0) !== 0 || strpos($url, '?') === false) {
            return $exact;
        }
        // An in-flight request may still hold the previous lookup repository.
        if (method_exists($this->lookupRepository, 'getActiveRedirectForQueryOrder')) {
            $ordered = $this->lookupRepository->getActiveRedirectForQueryOrder($candidates, (bool)$degradedMode);
            if (!empty($ordered['last_error']) || ABJ404_Solution_ExactInteger::readOr($ordered['id'] ?? null, 1, 0) !== 0) {
                return $this->assocRedirectRow($ordered);
            }
        }
        $routingKey = ABJ404_Solution_ServiceLocator::get('query_string_helper')->routingKey($url);
        if ($routingKey !== $url) {
            $routing = $this->findFirstCandidate($this->normalizedCandidates($routingKey), function($candidate) use ($degradedMode) {
                return $this->lookupRepository->getActiveRedirectForNormalizedUrl($candidate, $degradedMode, 'routing');
            });
            if (!empty($routing['last_error']) || ABJ404_Solution_ExactInteger::readOr($routing['id'] ?? null, 1, 0) !== 0) { return $routing; }
        }
        $path = explode('?', $url, 2)[0];
        if ($path === $routingKey) { return array('id' => 0); }
        return $this->findFirstCandidate($this->normalizedCandidates($path), function($candidate) use ($degradedMode) {
            return $this->lookupRepository->getActiveRedirectForNormalizedUrl($candidate, $degradedMode, 'pass');
        });
    }

    /** @param array<string, int> $context @return self */
    public function withLookupContext(array $context): self {
        return new self($this->f, $this->lookupRepository->withLookupContext($context), $this->urlNormalization);
    }

    /**
     * @param string $url
     * @return array<string, mixed>
     */
    public function getExistingRedirectForURL($url): array {
        return $this->findFirstCandidate($this->normalizedCandidates($url), function($candidate) {
            return $this->lookupRepository->getExistingRedirectForPage($candidate);
        });
    }

    /** @return list<string> Storage spellings whose presence requires the ordered import lookup. */
    public function existingPageSpellings(string $url): array {
        $spellings = array();
        foreach ($this->normalizedCandidates($url) as $candidate) {
            $spellings[] = $candidate;
            $spellings[] = ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($candidate);
        }
        return $spellings;
    }

    /**
     * @param array<int, string> $candidates
     * @param callable $lookup
     * @return array<string, mixed>
     */
    private function findFirstCandidate(array $candidates, callable $lookup): array {
        foreach ($candidates as $candidate) {
            $redirect = $lookup($candidate);
            if (!is_array($redirect)) {
                continue;
            }
            $assocRedirect = $this->assocRedirectRow($redirect);
            if (!empty($assocRedirect['last_error'])) {
                return $assocRedirect;
            }
            if (isset($assocRedirect['id']) && $assocRedirect['id'] !== 0) {
                return $assocRedirect;
            }
        }

        return array('id' => 0);
    }

    /** @return array<int, string> */
    private function normalizedCandidates(?string $url): array {
        $url = $this->f->sanitizeInvalidUTF8($url);
        if (function_exists('mb_check_encoding') && !mb_check_encoding($url, 'UTF-8')) {
            return array();
        }
        return $this->urlNormalization()->getNormalizedUrlCandidates($url);
    }

    /**
     * @param array<mixed, mixed> $redirect
     * @return array<string, mixed>
     */
    private function assocRedirectRow(array $redirect): array {
        $assoc = array();
        foreach ($redirect as $key => $value) {
            if (is_string($key) && $key !== 'query_order_key') {
                $assoc[$key] = $value;
            }
        }
        return $assoc;
    }

    /**
     * @return ABJ404_Solution_PluginLogicUrlNormalization
     */
    private function urlNormalization() {
        if ($this->urlNormalization !== null) {
            return $this->urlNormalization;
        }
        $pluginLogic = class_exists('ABJ404_Solution_ServiceLocator')
            ? ABJ404_Solution_ServiceLocator::optional('plugin_logic') : null;
        if (is_object($pluginLogic) && method_exists($pluginLogic, 'urlNormalization')) {
            $normalization = $pluginLogic->urlNormalization();
            if ($normalization instanceof ABJ404_Solution_PluginLogicUrlNormalization) {
                return $normalization;
            }
        }
        return new ABJ404_Solution_PluginLogicUrlNormalization($this->f, '', 0);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectLookupService::class);
}
