<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reads and updates permalink-cache content keyword payloads.
 */
class ABJ404_Solution_ContentKeywordsRepository {

    /**
     * Hard upper bound on rows returned per batch. Caller-supplied limits
     * above this are clamped; this is the safety backstop that keeps a
     * misconfigured caller from issuing an effectively unbounded query
     * over wp_posts on large sites.
     */
    const MAX_LIMIT = 5000;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;
    /** @var ABJ404_Solution_Functions */
    private $functions;
    /** @var ABJ404_Solution_Logging */
    private $logger;
    private bool $lastOperationSucceeded = true;

    public function lastKeywordOperationSucceeded(): bool { return $this->lastOperationSucceeded; }

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_Logging $logging
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        $functions,
        $logging
    ) {
        $this->dbCore = $dbCore;
        $this->functions = $functions;
        $this->logger = $logging;
    }

    /**
     * @param int $limit
     * @return array<int, object>
     */
    public function getPostsNeedingContentKeywords(int $limit = 500): array {
        $clampedLimit = min(self::MAX_LIMIT, max(1, absint($limit)));

        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPostsNeedingContentKeywords.sql");
        $query = $this->functions->str_replace('{limit-results}', (string) $clampedLimit, $query);

        $result = $this->dbCore->queryAndGetResults($query, array(
            'result_type' => OBJECT,
            'log_errors' => false,
        ));

        $this->lastOperationSucceeded = ($result['query_succeeded'] ?? null) === true
            && empty($result['last_error']) && empty($result['timed_out']) && is_array($result['rows'] ?? null);
        $lastError = isset($result['last_error']) && is_string($result['last_error']) ? $result['last_error'] : '';
        if ($lastError !== '') {
            if (stripos($lastError, 'unknown column') !== false) {
                $this->logger->warn("content_keywords column not yet available (DB migration pending): " . $lastError);
            } else if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($lastError)) {
                $this->logger->errorMessage("Error fetching posts for content keywords: " . $lastError);
            }
            return array();
        }

        $rawRows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        $rows = array();
        foreach ($rawRows as $row) {
            if (!is_object($row) || ABJ404_Solution_ExactInteger::read($row->id ?? null, 1) === null
                || !isset($row->post_content) || !is_string($row->post_content)) {
                $this->lastOperationSucceeded = false;
                continue;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @param array<int, string> $idToKeywords @return void */
    public function bulkUpdateContentKeywords(array $idToKeywords): void {
        if (empty($idToKeywords)) {
            return;
        }

        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_permalink_cache}');

        $whenClauses = array();
        $params = array();
        $ids = array();
        foreach ($idToKeywords as $id => $keywords) {
            $intId = (int) $id;
            $whenClauses[] = 'WHEN %d THEN %s';
            $params[] = $intId;
            $params[] = $keywords;
            $ids[] = $intId;
        }

        $idPlaceholders = implode(',', array_fill(0, count($ids), '%d'));

        $sql = "UPDATE `{$table}` SET content_keywords = CASE id\n        "
            . implode("\n        ", $whenClauses)
            . "\n        END\n        WHERE id IN ({$idPlaceholders})";

        $allParams = array_merge($params, $ids);

        $result = $this->dbCore->queryAndGetResults($sql, array('query_params' => $allParams));

        $this->lastOperationSucceeded = ($result['query_succeeded'] ?? null) === true
            && empty($result['last_error']) && empty($result['timed_out']);
        $lastErrorRaw = $result['last_error'] ?? '';
        $lastError = is_string($lastErrorRaw) ? $lastErrorRaw : '';
        if ($lastError !== '' && stripos($lastError, 'unknown column') !== false) {
            $this->logger->warn("content_keywords column not yet available (DB migration pending): " . $lastError);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ContentKeywordsRepository::class);
}
