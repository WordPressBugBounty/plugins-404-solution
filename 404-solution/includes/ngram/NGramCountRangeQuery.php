<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Immutable value object describing one database-side n-gram candidate
 * window: the ngram_count range, how many rows one read returns, and an
 * optional single entity type.
 *
 * Replaces the positional ($minNgramCount, $maxNgramCount, $limit, $type)
 * parameters of
 * {@see ABJ404_Solution_NGramCacheRepository::readWindowChunk()}. Three of
 * those were interchangeable ints, so a call that swapped min and max (or
 * limit and a bound) ran without error and returned the wrong window.
 *
 * {@see self::fromArray()} is the only factory. Field semantics:
 *   - minCount: inclusive lower bound on ngram_count (int, required).
 *   - maxCount: inclusive upper bound on ngram_count (int, required).
 *   - limit:    maximum rows one read returns (int, default CACHE_LOAD_LIMIT).
 *   - type:     entity type restriction such as 'post' or 'category'
 *               (string|null, default null, meaning all types).
 */
final class ABJ404_Solution_NGramCountRangeQuery {

    /** @var int */
    private $minCount;
    /** @var int */
    private $maxCount;
    /** @var int */
    private $limit;
    /** @var string|null */
    private $type;

    private function __construct(int $minCount, int $maxCount, int $limit, ?string $type) {
        $this->minCount = $minCount;
        $this->maxCount = $maxCount;
        $this->limit = $limit;
        $this->type = $type;
    }

    /**
     * Build a range query from named fields (the only factory).
     *
     * Required keys: minCount, maxCount (int). Optional keys: limit (int),
     * type (string|null). A missing required key or a
     * value of any other type throws InvalidArgumentException rather than
     * being coerced, so a transposed or garbage argument fails at the call.
     *
     * @param array<string, mixed> $fields
     * @return self
     */
    public static function fromArray(array $fields): self {
        $type = null;
        if (array_key_exists('type', $fields) && $fields['type'] !== null) {
            if (!is_string($fields['type'])) {
                throw new InvalidArgumentException('NGramCountRangeQuery field must be string or null: type');
            }
            $type = $fields['type'];
        }
        return new self(
            self::intField($fields, 'minCount'),
            self::intField($fields, 'maxCount'),
            array_key_exists('limit', $fields)
                ? self::intField($fields, 'limit')
                : ABJ404_Solution_NGramCacheRepository::CACHE_LOAD_LIMIT,
            $type
        );
    }

    /** @param array<string, mixed> $fields */
    private static function intField(array $fields, string $name): int {
        if (!array_key_exists($name, $fields)) {
            throw new InvalidArgumentException('NGramCountRangeQuery is missing required field: ' . esc_html($name));
        }
        if (!is_int($fields[$name])) {
            throw new InvalidArgumentException('NGramCountRangeQuery field must be int: ' . esc_html($name));
        }
        return $fields[$name];
    }

    public function minCount(): int {
        return $this->minCount;
    }

    public function maxCount(): int {
        return $this->maxCount;
    }

    public function limit(): int {
        return $this->limit;
    }

    public function type(): ?string {
        return $this->type;
    }

    /** Upgrade-only: 4.4.2's repository, still in memory during an update, orders its query by this. */
    public function orderTarget(): int {
        return (int)(($this->minCount + $this->maxCount) / 2);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCountRangeQuery::class);
}
