<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Validates and persists one canonical redirect-import row.
 */
class ABJ404_Solution_ImportRedirectRowProcessor {

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepository;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepository
     */
    function __construct($redirectsRepository, $contentRepository, ABJ404_Solution_Logging $logger) {
        $this->redirectsRepository = $redirectsRepository;
        $this->contentRepository = $contentRepository;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param array{dryRun?: bool, overwriteExisting?: bool}|bool $options The bool form is 4.4.2's
     *     importRow($dataArray, $dryRun, $overwriteExisting), still in memory during an update.
     * @param bool $releasedOverwrite 4.4.2's third argument; ignored with an options array.
     * @return array<int, string>
     */
    function importRow($dataArray, $options, bool $releasedOverwrite = false): array {
        if (is_bool($options)) {
            $options = array('dryRun' => $options, 'overwriteExisting' => $releasedOverwrite);
        }
        return $this->importRowOutcome($dataArray, $options)['issues'];
    }

    /**
     * Validate and (unless this is a dry run) persist one row, and report what the row did to the redirect table.
     *
     * Overwrite reporting uses the same normalized source as the write.
     *
     * @param array<string, mixed> $dataArray
     * @param array{dryRun?: bool, overwriteExisting?: bool} $options
     * @return array{issues: array<int, string>, replacesExisting: bool} The row's issues (empty when it is valid or
     *         was saved), and whether it replaces an existing redirect rather than creating one.
     */
    function importRowOutcome($dataArray, array $options): array {
        $fromURL = isset($dataArray['from_url']) && is_string($dataArray['from_url']) ? $dataArray['from_url'] : '';
        if ($fromURL === 'from_url' || $fromURL === 'request') {
            return $this->rowOutcome(array(), false);
        }

        $explicitRegex = $this->isExplicitRegexRow($dataArray);
        $source = $this->resolveSourceAndStatus($fromURL, $explicitRegex);
        $fromURL = $source['from_url'];
        $status = $source['status'];
        $final_dest = isset($dataArray['to_url']) && is_string($dataArray['to_url']) ? $dataArray['to_url'] : '';

        $regexIssues = $this->regexValidationIssues($dataArray, $fromURL, $explicitRegex);
        if (count($regexIssues) > 0) {
            return $this->rowOutcome($regexIssues, false);
        }

        try {
            $queryMode = ABJ404_Solution_QueryStringHelper::importQueryMode($dataArray);
        } catch (InvalidArgumentException $e) {
            $this->logger->warn($e->getMessage());
            return $this->rowOutcome(array($e->getMessage()), false);
        }
        if (!$explicitRegex) {
            $fromURL = ABJ404_Solution_ServiceLocator::get('query_string_helper')->redirectSourceKey($fromURL, $queryMode);
        }

        $dryRun = ($options['dryRun'] ?? true) !== false;
        $fields = array(
            'fromURL' => $fromURL,
            'status' => (string)$status,
            'type' => (string)ABJ404_TYPE_EXTERNAL,
            'finalDest' => $final_dest,
            'code' => $this->redirectCode($dataArray),
            'disabled' => 0,
            'engine' => $this->redirectEngine($dataArray),
            'query_mode' => $queryMode,
        );
        $id = $this->tryInsertDefaultExternal($dataArray, $fields, $dryRun);
        if ($id !== null) {
            return $this->rowOutcome($this->insertIssues($fromURL, $id), false);
        }

        $existingId = $this->existingRedirectId($fromURL);
        $overwriteExisting = ($options['overwriteExisting'] ?? false) === true;
        $duplicateIssues = $this->duplicateIssues($existingId, $overwriteExisting, $fromURL);
        if (count($duplicateIssues) > 0) {
            return $this->rowOutcome($duplicateIssues, false);
        }

        $destination = $this->resolveDestination($final_dest, $dataArray['type'] ?? null);
        if (count($destination['issues']) > 0) {
            return $this->rowOutcome($destination['issues'], false);
        }

        // Checked before the preview returns, so the preview names the row the real import would refuse.
        $storageRefusal = $this->storageRefusal($dataArray, $destination);
        if ($storageRefusal !== '') {
            $this->logger->warn($storageRefusal . ' URL: ' . $fromURL);
            return $this->rowOutcome(array($storageRefusal . ' ' . $fromURL), false);
        }

        $replacesExisting = $existingId !== 0 && $overwriteExisting;
        if ($dryRun) {
            return $this->rowOutcome(array(), $replacesExisting);
        }

        if ($replacesExisting) {
            return $this->rowOutcome($this->overwriteRedirect(ABJ404_Solution_RedirectUpdate::fromArray(array(
                'id' => $existingId,
                'type' => $destination['type'],
                'fromUrl' => $fromURL,
                'destination' => (string)$destination['final_dest'],
                'code' => $this->redirectCode($dataArray),
                'statusType' => (string)$status,
                'query_mode' => $queryMode,
            ))), true);
        }

        $fields['type'] = (string)$destination['type'];
        $fields['finalDest'] = (string)$destination['final_dest'];
        return $this->rowOutcome($this->insertRedirect(ABJ404_Solution_RedirectSpec::fromArray($fields)), false);
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param array{status: string, finalDest: string, query_mode: string|null} $fields The row's named RedirectSpec fields.
     */
    private function tryInsertDefaultExternal(array $dataArray, array $fields, bool $dryRun): ?int {
        if ($dryRun || $fields['status'] !== (string)ABJ404_STATUS_MANUAL || $fields['query_mode'] !== null
            || strpos($fields['finalDest'], 'http') === false
            || !method_exists($this->redirectsRepository, 'trySetupNewImportRedirect')
            || $this->storageRefusal($dataArray, array('type' => ABJ404_TYPE_EXTERNAL, 'final_dest' => $fields['finalDest'])) !== '') {
            return null;
        }
        return $this->redirectsRepository->trySetupNewImportRedirect(ABJ404_Solution_RedirectSpec::fromArray($fields));
    }

    /** @param array<string, mixed> $dataArray */
    private function redirectEngine(array $dataArray): string {
        $engine = $dataArray['engine'] ?? null;
        return is_string($engine) && $engine !== '' ? $engine : 'import';
    }

    /**
     * @param array<int, string> $issues
     * @param bool $replacesExisting
     * @return array{issues: array<int, string>, replacesExisting: bool}
     */
    private function rowOutcome(array $issues, bool $replacesExisting): array {
        return array('issues' => $issues, 'replacesExisting' => $replacesExisting);
    }

    /**
     * @param string $fromURL
     * @param bool $explicitRegex
     * @return array{from_url: string, status: int}
     */
    private function resolveSourceAndStatus(string $fromURL, bool $explicitRegex): array {
        $status = $explicitRegex ? ABJ404_STATUS_REGEX : ABJ404_STATUS_MANUAL;
        if (!$explicitRegex &&
                ABJ404_Solution_RegexAutoPromote::looksLikeUnambiguousRegex($fromURL)) {
            $status = ABJ404_STATUS_REGEX;
            $glob = ABJ404_Solution_RegexAutoPromote::applyGlobFixup($fromURL);
            $fromURL = $glob['url'];
        }
        return array('from_url' => $fromURL, 'status' => (int)$status);
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param string $fromURL
     * @param bool $explicitRegex
     * @return array<int, string>
     */
    private function regexValidationIssues(array $dataArray, string $fromURL, bool $explicitRegex): array {
        if (!$explicitRegex) {
            return array();
        }
        $patternError = $this->validateRegexPattern($fromURL);
        if ($patternError === '') {
            return array();
        }

        $lineNumber = $this->intFromArray($dataArray, '__line_number');
        $msg = $lineNumber > 0
            ? sprintf(
                /* translators: %d: CSV line number. First %s: pattern. Second %s: validation error. */
                __('Invalid regex pattern at line %d: %s (%s)', '404-solution'), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- Keep the message key used by shipped translations.
                $lineNumber, $fromURL, $patternError
            )
            : sprintf(
                /* translators: First %s: pattern. Second %s: validation error. */
                __('Invalid regex pattern: %s (%s)', '404-solution'), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- Keep the message key used by shipped translations.
                $fromURL, $patternError
            );
        $this->logger->warn($msg);
        return array($msg);
    }

    /**
     * The id of the redirect rule this URL already has, or 0 when it has none. A URL that is only a recorded request
     * (a captured, ignored or later 404) has no redirect yet: the import turns it into one exactly as the Add
     * Redirect form does, so it is neither a duplicate to skip nor an existing redirect to overwrite.
     *
     * @param string $fromURL The source as the redirect table keys it.
     * @return int
     */
    private function existingRedirectId(string $fromURL): int {
        $existing = $this->redirectsRepository->getExistingRedirectForURL($fromURL);
        if (!is_array($existing) || !isset($existing['id']) || !is_numeric($existing['id'])) {
            return 0;
        }
        if (ABJ404_Solution_EvidenceRedirectStatus::is($existing['status'] ?? null)) {
            return 0;
        }
        return (int)$existing['id'];
    }

    /**
     * @param int $existingId
     * @param bool $overwriteExisting
     * @param string $fromURL
     * @return array<int, string>
     */
    private function duplicateIssues(int $existingId, bool $overwriteExisting, string $fromURL): array {
        if ($existingId === 0 || $overwriteExisting) {
            return array();
        }
        $msg = __('Ignored importing redirect because a redirect with the same from URL already exists. URL:', '404-solution') . ' ' . $fromURL;
        $this->logger->warn($msg);
        return array($msg);
    }

    /**
     * @param string $finalDest
     * @param mixed $nativeType Native CSV destination label, absent for legacy URL-only imports.
     * @return array{type: int, final_dest: string|int, issues: array<int, string>}
     */
    private function resolveDestination(string $finalDest, $nativeType): array {
        $nativeType = is_string($nativeType) ? strtolower(trim($nativeType)) : '';
        $internalTypes = array(
            'page/post' => $this->typeConstant('ABJ404_TYPE_POST', 1),
            'category' => $this->typeConstant('ABJ404_TYPE_CAT', 2),
            'tag' => $this->typeConstant('ABJ404_TYPE_TAG', 3),
        );
        // Native exports retain an unavailable destination's ID. Its type is
        // part of that identity: post/term 5 must never become Homepage.
        $storedId = ABJ404_Solution_ExactInteger::read($finalDest, 1);
        if (isset($internalTypes[$nativeType]) && $storedId !== null) {
            return array('type' => $internalTypes[$nativeType], 'final_dest' => (string)$storedId, 'issues' => array());
        }
        if ($finalDest === '' && !isset($internalTypes[$nativeType])) {
            return array('type' => ABJ404_TYPE_404_DISPLAYED, 'final_dest' => ABJ404_TYPE_404_DISPLAYED, 'issues' => array());
        }
        if ($finalDest === '5' && ($nativeType === '' || $nativeType === 'homepage')) {
            return array('type' => ABJ404_TYPE_HOME, 'final_dest' => ABJ404_TYPE_HOME, 'issues' => array());
        }
        if (strpos($finalDest, 'http') !== false) {
            return array('type' => ABJ404_TYPE_EXTERNAL, 'final_dest' => $finalDest, 'issues' => array());
        }
        if (strpos($finalDest, '/') !== 0) {
            $msg = __('Unrecognized destination type while importing file. Destination:', '404-solution') . ' ' . $finalDest;
            $this->logger->warn($msg);
            return array('type' => ABJ404_TYPE_EXTERNAL, 'final_dest' => $finalDest, 'issues' => array($msg));
        }

        return $this->resolveSlugDestination($finalDest);
    }

    /**
     * @param string $finalDest
     * @return array{type: int, final_dest: string|int, issues: array<int, string>}
     */
    private function resolveSlugDestination(string $finalDest): array {
        $slug = trim($finalDest, '/');
        $postsFromSlugRows = $this->contentRepository->getPublishedPagesAndPostsIDs(array('slug' => $slug));
        $postsFromCategoryRows = $this->contentRepository->getPublishedCategories(null, $slug);
        $postsFromTagRows = $this->contentRepository->getPublishedTags($slug);

        /** @var object{id?: int|string, term_id?: int|string}|null $postFromSlug */
        $postFromSlug = isset($postsFromSlugRows[0]) ? $postsFromSlugRows[0] : null;
        /** @var object{term_id?: int|string}|null $postFromCategory */
        $postFromCategory = isset($postsFromCategoryRows[0]) ? $postsFromCategoryRows[0] : null;
        /** @var object{term_id?: int|string}|null $postFromTag */
        $postFromTag = isset($postsFromTagRows[0]) ? $postsFromTagRows[0] : null;

        if ($postFromSlug && isset($postFromSlug->id)) {
            return array('type' => $this->typeConstant('ABJ404_TYPE_POST', 1),
                'final_dest' => (string)$postFromSlug->id, 'issues' => array());
        }
        if ($postFromCategory && isset($postFromCategory->term_id)) {
            return array('type' => $this->typeConstant('ABJ404_TYPE_CAT', 2),
                'final_dest' => (string)$postFromCategory->term_id, 'issues' => array());
        }
        if ($postFromTag && isset($postFromTag->term_id)) {
            return array('type' => $this->typeConstant('ABJ404_TYPE_TAG', 3),
                'final_dest' => (string)$postFromTag->term_id, 'issues' => array());
        }

        $this->logger->warn(__("Couldn't find post from slug. slug:", '404-solution') . ' ' . $slug);
        return array('type' => ABJ404_TYPE_EXTERNAL, 'final_dest' => $finalDest, 'issues' => array());
    }

    /**
     * Overwrite the existing redirect with the imported row.
     *
     * @param ABJ404_Solution_RedirectUpdate $update
     * @return array<int, string> Empty on success, else the one row-save failure issue.
     */
    private function overwriteRedirect(ABJ404_Solution_RedirectUpdate $update): array {
        try {
            $err = $this->redirectsRepository->updateRedirect($update);
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            return $this->rowSaveFailure($update->getFromUrl(), $e->getMessage());
        }
        if (is_scalar($err) && (string)$err !== '') {
            return $this->rowSaveFailure($update->getFromUrl(), (string)$err);
        }
        return array();
    }

    /**
     * Insert the imported row as a new redirect.
     *
     * @param ABJ404_Solution_RedirectSpec $spec
     * @return array<int, string> Empty on success, else the one row-save failure issue.
     */
    private function insertRedirect(ABJ404_Solution_RedirectSpec $spec): array {
        try {
            $id = $this->redirectsRepository->setupRedirect($spec);
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            return $this->rowSaveFailure($spec->getFromURL(), $e->getMessage());
        }
        return $this->insertIssues($spec->getFromURL(), (int)$id);
    }

    /** @return list<string> */
    private function insertIssues(string $fromURL, int $id): array {
        if ($id > 0) { return array(); }
        $error = method_exists($this->redirectsRepository, 'getLastWriteError')
            ? (string)$this->redirectsRepository->getLastWriteError() : '';
        return $this->rowSaveFailure($fromURL, $error === '' ? 'insert_returned_no_id' : $error);
    }

    /**
     * The per-row issue for a row the repository did not save, logged as a
     * warning and returned so the import summary counts the row as invalid.
     *
     * @param string $fromURL
     * @param string $repositoryResult The repository's error code for the failed write.
     * @return list<string>
     */
    private function rowSaveFailure(string $fromURL, string $repositoryResult): array {
        /* translators: %1$s: source URL. %2$s: repository error code. */
        $msg = sprintf(__('Redirect not imported: the database did not save it. URL: %1$s (repository result: %2$s)', '404-solution'), $fromURL, $repositoryResult);
        $this->logger->warn($msg);
        return array($msg);
    }

    /**
     * @param array<string, mixed> $dataArray
     * @return string
     */
    private function redirectCode(array $dataArray): string {
        $rawCode = $this->rawCode($dataArray);
        return $rawCode === '' ? '301' : (string)ABJ404_Solution_RedirectCodePolicy::read($rawCode);
    }

    /**
     * The two rules the shared write gate holds every writer to, asked here too so a preview names the row the
     * real import would refuse: the destination must be an http or https address or a site path (KD-588), and the
     * code must be one the front end can serve (KD-479). The refusal never echoes the destination.
     *
     * @param array<string, mixed> $dataArray
     * @param array{type: int, final_dest: string|int} $destination
     * @return string Why the row cannot be stored, or empty when it can.
     */
    private function storageRefusal(array $dataArray, array $destination): string {
        $schemeRefusal = ABJ404_Solution_RedirectDestinationScheme::storageRefusal($destination['type'], (string)$destination['final_dest']);
        if ($schemeRefusal !== '') { return $schemeRefusal; }
        $rawCode = $this->rawCode($dataArray);
        return $rawCode === '' ? '' : ABJ404_Solution_RedirectCodePolicy::refusal($rawCode);
    }

    /**
     * @param array<string, mixed> $dataArray
     * @return string The row's code cell, trimmed; empty when the file has no code column or the cell is blank.
     */
    private function rawCode(array $dataArray): string {
        $rawCode = $dataArray['code'] ?? null;
        return is_int($rawCode) || is_string($rawCode) ? trim((string)$rawCode) : '';
    }

    /**
     * @param array<string, mixed> $dataArray
     * @param string $key
     * @return int
     */
    private function intFromArray(array $dataArray, string $key): int {
        $value = $dataArray[$key] ?? 0;
        return ABJ404_Solution_ExactInteger::readOr($value, 0, 0);
    }

    /**
     * @param string $name
     * @param int $default
     * @return int
     */
    private function typeConstant(string $name, int $default): int {
        $value = defined($name) ? constant($name) : $default;
        return ABJ404_Solution_ExactInteger::readOr($value, PHP_INT_MIN, $default);
    }

    /**
     * @param string $fromUrl
     * @return string
     */
    private function validateRegexPattern(string $fromUrl): string {
        if ($fromUrl === '') {
            return __('pattern is empty', '404-solution');
        }

        $prepared = str_replace('/', '\/', $fromUrl);
        $delimA = '{';
        $delimB = '}';
        if (strpos($prepared, '}') !== false) {
            $candidates = array('`', '^', '|', '~', '!', ';', ':', ',', '@', "'", '/');
            $picked = null;
            foreach ($candidates as $c) {
                if (strpos($prepared, $c) === false) {
                    $picked = $c;
                    break;
                }
            }
            if ($picked === null) {
                return __('cannot find a safe delimiter character', '404-solution');
            }
            $delimA = $delimB = $picked;
        }

        $compiled = $delimA . $prepared . $delimB;
        $result = @preg_match($compiled, '');
        if ($result === false) {
            $errMsg = function_exists('preg_last_error_msg')
                ? preg_last_error_msg()
                : 'preg_match compilation failed';
            return $errMsg;
        }
        return '';
    }

    /**
     * @param array<string, mixed> $dataArray
     * @return bool
     */
    private function isExplicitRegexRow(array $dataArray): bool {
        if (isset($dataArray['status']) && is_scalar($dataArray['status'])) {
            $raw = strtolower(trim((string)$dataArray['status']));
            if ($raw === 'regex') {
                return true;
            }
            if (ABJ404_Solution_ExactInteger::readOr($raw, PHP_INT_MIN, -1)
                    === (int)ABJ404_STATUS_REGEX) {
                return true;
            }
        }
        if (isset($dataArray['regex']) && is_scalar($dataArray['regex'])) {
            $raw = strtolower(trim((string)$dataArray['regex']));
            if ($raw === '1' || $raw === 'true' || $raw === 'yes') {
                return true;
            }
        }
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ImportRedirectRowProcessor::class);
}
