<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The regex rules to try for one 404 request, in the order they are tried.
 *
 * The matcher decides whether a rule's pattern matches the visitor's URL; this class decides
 * which rule rows are offered to it and in what order:
 *
 *  1. The stored regex rules, read from the view-read service in ascending-ID order. The
 *     read is given a literal-prefix hint when the regex engine's matching mode allows
 *     narrowing the read by it.
 *  2. A rule the admin is saving but has not stored yet ("pending_regex") takes the place
 *     the stored rule it replaces held, so the preview matches in the order the saved rule would.
 *  3. The rule being edited ("excluded_redirect_id") is left out of the stored rows.
 *  4. MANUAL rows whose URL is unambiguously a regex come last, as extra candidates.
 *
 * Which stored rows may be offered at all (the Active From / Active Until window) is decided
 * where the rows are read, in the regex queries of ViewQueryBuilder, not here.
 */
class ABJ404_Solution_RegexRuleCandidates {

    /** @var mixed The view-read service: an object with getRedirectsWithRegEx() and getManualRedirectsWithRegexMetachars(). */
    private $viewReadService;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param mixed $viewReadService
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct($viewReadService, $functions, $logger) {
        $this->viewReadService = $viewReadService;
        $this->f = $functions;
        $this->logger = $logger;
    }

    /**
     * @param string $requestedURL The visitor's requested URL.
     * @param array<string, mixed> $context The matching options (excluded_redirect_id, pending_regex).
     * @param bool $isDebug Whether the request logs at debug level.
     * @return iterable<int, array<string, mixed>>
     */
    public function forRequest(string $requestedURL, array $context, bool $isDebug): iterable {
        $stored = $this->projectPendingRegex($this->excludeRedirectRows($this->readRegexRows($requestedURL), $context), $context);
        foreach ($stored as $row) {
            yield $row;
        }
        foreach ($this->excludeRedirectRows($this->iterateRuntimeRegexFallbackRows($requestedURL, $isDebug), $context) as $row) {
            yield $row;
        }
    }

    /** @return iterable<int, array<string, mixed>> */
    private function readRegexRows(string $requestedURL): iterable {
        $reader = array($this->viewReadService, 'getRedirectsWithRegEx');
        if (!is_object($this->viewReadService) || !is_callable($reader)) {
            return array();
        }
        $regexHelper = $this->f->getRegexHelper();
        $canFilter = $regexHelper instanceof ABJ404_Solution_RegexHelperPreg
            || ($regexHelper instanceof ABJ404_Solution_RegexHelperMb
                && is_callable(array($regexHelper, 'usesDefaultMatchingMode'))
                && $regexHelper->usesDefaultMatchingMode());
        if (!$canFilter) {
            $rows = call_user_func($reader);
            return is_iterable($rows) ? $rows : array();
        }

        // The trailing slash makes this literal segment part of the path under
        // every query-string policy. An empty prefix admits the general rules.
        $literalPrefix = preg_match('~\A/[A-Za-z0-9_-]+(?=/)~', $requestedURL, $literal) === 1
            ? '^' . $literal[0] : '';
        $rows = call_user_func($reader, $literalPrefix);
        return is_iterable($rows) ? $rows : array();
    }

    /** @return iterable<int, array<string, mixed>> */
    private function readManualRegexMetacharRows(): iterable {
        if (!is_object($this->viewReadService) || !is_callable(array($this->viewReadService, 'getManualRedirectsWithRegexMetachars'))) {
            return array();
        }
        $rows = call_user_func(array($this->viewReadService, 'getManualRedirectsWithRegexMetachars'));
        return is_iterable($rows) ? $rows : array();
    }

    /**
     * @param iterable<int, array<string, mixed>> $rows
     * @param array<string, mixed> $context
     * @return iterable<int, array<string, mixed>>
     */
    private function excludeRedirectRows(iterable $rows, array $context): iterable {
        $excludedRaw = $context['excluded_redirect_id'] ?? null;
        $excludedID = ABJ404_Solution_ExactInteger::readOr($excludedRaw, 1, 0);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowID = ABJ404_Solution_ExactInteger::readOr($row['id'] ?? null, 1, 0);
            if ($excludedID > 0 && $rowID === $excludedID) {
                continue;
            }
            yield $row;
        }
    }

    /**
     * Merge a pending save into the same ascending-ID regex order as persisted rules.
     * @param iterable<int, array<string, mixed>> $rows
     * @param array<string, mixed> $context
     * @return iterable<int, array<string, mixed>>
     */
    private function projectPendingRegex(iterable $rows, array $context): iterable {
        $pending = isset($context['pending_regex']) && is_array($context['pending_regex'])
            ? $context['pending_regex'] : null;
        $position = ABJ404_Solution_ExactInteger::readOr($context['excluded_redirect_id'] ?? null, 1, PHP_INT_MAX);
        foreach ($rows as $row) {
            $rowID = ABJ404_Solution_ExactInteger::readOr($row['id'] ?? null, 1, 0);
            if ($pending !== null && $rowID > $position) {
                yield $pending;
                $pending = null;
            }
            yield $row;
        }
        if ($pending !== null) {
            yield $pending;
        }
    }

    /**
     * MANUAL rows whose URL is unambiguously a regex, offered to the matcher as extra
     * candidates after the real regex rows.
     *
     * @param string $requestedURL
     * @param bool $isDebug
     * @return iterable<int, array<string, mixed>>
     */
    private function iterateRuntimeRegexFallbackRows(string $requestedURL, bool $isDebug): iterable {
        $logged = false;
        foreach ($this->readManualRegexMetacharRows() as $manualRow) {
            if (!is_array($manualRow)) {
                continue;
            }
            $manualUrl = isset($manualRow['url']) && is_string($manualRow['url']) ? $manualRow['url'] : '';
            if (!ABJ404_Solution_RegexAutoPromote::looksLikeUnambiguousRegex($manualUrl)) {
                continue;
            }
            $glob = ABJ404_Solution_RegexAutoPromote::applyGlobFixup($manualUrl);
            $manualRow['url'] = $glob['url'];
            if (!$logged) {
                // The line is not gated on isDebug(): debugMessage() already
                // writes at once in debug mode and otherwise buffers it for the
                // next error. It records that fallback started without counting
                // or materializing the remaining candidates.
                $this->logger->debugMessage(
                    "Runtime regex fallback: trying 1 MANUAL row(s) with regex metachars; " .
                    "streaming further candidates as needed" .
                    ($isDebug ? " against URL: " . $requestedURL : '')
                );
                $logged = true;
            }
            yield $manualRow;
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RegexRuleCandidates::class);
}
