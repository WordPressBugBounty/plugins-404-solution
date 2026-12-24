<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/GscConfig.php';

/**
 * What one Search Console fetch has covered so far: the pinned URL list and
 * date window, the rows received, and the URL to ask next. A fetch that stops
 * early is resumed from the saved checkpoint.
 *
 * A URL whose query keeps failing is set aside after QUERY_ATTEMPT_LIMIT
 * attempts, so it cannot keep the URLs behind it from ever being asked.
 *
 * @phpstan-type Row array{url:string,clicks:int,impressions:int,position:float}
 */
final class ABJ404_Solution_GscFetchProgress {

    /** Most URLs one fetch asks about. */
    private const URL_CAP = 500;

    private const QUERY_ATTEMPT_LIMIT = 3;

    /** @var string */
    private $scope;

    /** @var list<string> */
    private $urls;

    /** @var string */
    private $startDate;

    /** @var string */
    private $endDate;

    /** @var int */
    private $createdAt;

    /** @var list<Row> */
    private $rows = array();

    /** @var int Position in $urls of the URL to ask next. */
    private $offset = 0;

    /** @var int Failed queries so far for the URL at $offset. */
    private $failedAttempts = 0;

    /** @var int URLs before $offset that were set aside unanswered. */
    private $skipped = 0;

    /** @param list<string> $urls */
    private function __construct(string $scope, array $urls, string $startDate, string $endDate, int $createdAt) {
        $this->scope = $scope;
        $this->urls = $urls;
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->createdAt = $createdAt;
    }

    /**
     * @param string $scope Identifies the property and window length this fetch is for.
     * @param string[] $urls
     */
    public static function begin(string $scope, array $urls, string $startDate, string $endDate, int $now): self {
        return new self($scope, array_values(array_slice($urls, 0, self::URL_CAP)), $startDate, $endDate, $now);
    }

    /**
     * The saved fetch for this scope, or null when there is none that can be trusted.
     * The URL list and date range are pinned so incoming hits cannot restart each slice.
     */
    public static function resume(string $scope): ?self {
        $raw = get_transient(ABJ404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
        if (!is_array($raw) || ($raw['version'] ?? null) !== 1 || ($raw['scope'] ?? null) !== $scope
            || !is_string($raw['start_date'] ?? null) || !is_string($raw['end_date'] ?? null)) { return null; }
        $urls = self::readUrls($raw['urls'] ?? null);
        $offset = ABJ404_Solution_ExactInteger::read($raw['offset'] ?? null, 0);
        $createdAt = ABJ404_Solution_ExactInteger::read($raw['created_at'] ?? null, 0);
        $rows = self::readRows($raw['rows'] ?? null);
        if ($urls === null || $rows === null || $offset === null || $createdAt === null || $offset > count($urls)) { return null; }

        $progress = new self($scope, $urls, $raw['start_date'], $raw['end_date'], $createdAt);
        $progress->rows = $rows;
        $progress->offset = $offset;
        // Absent from checkpoints saved by earlier versions.
        $progress->failedAttempts = self::readCounter($raw, 'failed_attempts');
        $progress->skipped = self::readCounter($raw, 'skipped');
        return $progress;
    }

    /** How far the saved fetch has got; 0 when none is saved. */
    public static function savedOffset(): int {
        $raw = get_transient(ABJ404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
        return is_array($raw) ? self::readCounter($raw, 'offset') : 0;
    }

    public static function discard(): void {
        delete_transient(ABJ404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
    }

    /** @return bool Whether the checkpoint was stored. */
    public function save(int $now): bool {
        return ABJ404_Solution_TransientStore::store(ABJ404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT, array(
            'version' => 1, 'type' => 'gsc_fetch', 'scope' => $this->scope, 'deleted_at' => null,
            'created_at' => $this->createdAt, 'updated_at' => $now,
            'urls' => $this->urls, 'rows' => $this->rows, 'offset' => $this->offset,
            'start_date' => $this->startDate, 'end_date' => $this->endDate,
            'failed_attempts' => $this->failedAttempts, 'skipped' => $this->skipped,
        ), ABJ404_Solution_GscConfig::TRANSIENT_TTL);
    }

    public function startDate(): string {
        return $this->startDate;
    }

    public function endDate(): string {
        return $this->endDate;
    }

    /** The URL to ask about next, or null when every URL has been dealt with. */
    public function nextUrl(): ?string {
        return $this->urls[$this->offset] ?? null;
    }

    /** @param list<Row> $rows What Search Console answered for nextUrl(). */
    public function recordAnswer(array $rows): void {
        foreach ($rows as $row) {
            $this->rows[] = $row;
        }
        $this->offset++;
        $this->failedAttempts = 0;
    }

    /**
     * Count a failed query for nextUrl().
     *
     * @return bool True when that URL was set aside and the fetch moved past it; false when it is to be asked again.
     */
    public function recordFailure(): bool {
        $this->failedAttempts++;
        if ($this->failedAttempts < self::QUERY_ATTEMPT_LIMIT) {
            return false;
        }
        $this->offset++;
        $this->skipped++;
        $this->failedAttempts = 0;
        return true;
    }

    /** Whether every URL dealt with was set aside, which points at the service or the account rather than a URL. */
    public function nothingAnswered(): bool {
        return $this->skipped > 0 && $this->skipped >= $this->offset;
    }

    /** @return list<Row> */
    public function rows(): array {
        return $this->rows;
    }

    /** @param array<mixed, mixed> $raw */
    private static function readCounter(array $raw, string $key): int {
        return ABJ404_Solution_ExactInteger::readOr($raw[$key] ?? null, 0, 0);
    }

    /**
     * @param mixed $raw
     * @return list<string>|null
     */
    private static function readUrls($raw): ?array {
        if (!is_array($raw) || count($raw) > self::URL_CAP) { return null; }
        $urls = array();
        foreach ($raw as $url) {
            if (!is_string($url)) { return null; }
            $urls[] = $url;
        }
        return $urls;
    }

    /**
     * @param mixed $raw
     * @return list<Row>|null
     */
    private static function readRows($raw): ?array {
        if (!is_array($raw)) { return null; }
        $rows = array();
        foreach ($raw as $row) {
            if (!is_array($row) || !is_string($row['url'] ?? null)
                || !is_int($row['clicks'] ?? null) || !is_int($row['impressions'] ?? null)
                || (!is_float($row['position'] ?? null) && !is_int($row['position'] ?? null))) { return null; }
            $rows[] = array('url' => $row['url'], 'clicks' => $row['clicks'],
                'impressions' => $row['impressions'], 'position' => (float)$row['position']);
        }
        return $rows;
    }
}
