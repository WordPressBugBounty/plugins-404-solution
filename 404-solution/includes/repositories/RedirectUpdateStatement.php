<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * SQL and bound values for one atomic redirect update.
 *
 * Owns placeholder alignment and explicit NULL clearing; policy admission,
 * source identity, execution and cache maintenance remain with the writer.
 * // allow-no-test-found: exercised through RestApiMutationEndToEndCharacterizationTest and RedirectWriteServiceUpdateAtomicityTest
 */
final class ABJ404_Solution_RedirectUpdateStatement {

    /** @var string */
    private $sql;

    /** @var array<int, mixed> */
    private $params;

    /** @param array<int, mixed> $params */
    private function __construct(string $sql, array $params) {
        $this->sql = $sql;
        $this->params = $params;
    }

    /**
     * @param array{sourceURL: string, table: string, changes: array<string, string|null>, canonicalUrl?: string|null,
     *   hasRegexScope?: bool, queryOrderKey?: string|null} $context
     *   canonicalUrl is the canonical form of sourceURL (the rollup join key); null or absent when the
     *   live table has no canonical_url column, so the column is only written where it exists.
     */
    public static function fromUpdate(ABJ404_Solution_RedirectUpdate $update, array $context): self {
        $sourceURL = $context['sourceURL'];
        $table = $context['table'];
        $changes = $context['changes'];
        $startTs = $update->getStartTs();
        $endTs = $update->getEndTs();
        $updateData = array(
            'url' => $sourceURL,
            'status' => $update->getStatusType(),
            'type' => absint($update->getType()),
            'final_dest' => $update->getDestination(),
            'code' => esc_attr($update->getCode()),
        );
        $updateFormats = array('%s', '%d', '%d', '%s', '%d');

        // canonical_url is derived from url: it must follow every edit of url, or the rollup join
        // (which matches log rows on canonical_url) keeps attributing the OLD url's hits to this redirect.
        if (isset($context['canonicalUrl'])) {
            $updateData['canonical_url'] = $context['canonicalUrl'];
            $updateFormats[] = '%s';
        }
        if ($context['hasRegexScope'] ?? false) {
            $updateData['regex_scope'] = ABJ404_Solution_RegexScopeKey::classify($sourceURL);
            $updateFormats[] = '%s';
        }
        if ($startTs !== null) {
            $updateData['start_ts'] = (int)$startTs;
            $updateFormats[] = '%d';
        }
        if ($endTs !== null) {
            $updateData['end_ts'] = (int)$endTs;
            $updateFormats[] = '%d';
        }

        $setFragments = array();
        $idx = 0;
        foreach ($updateData as $col => $unusedValue) {
            $format = isset($updateFormats[$idx]) ? $updateFormats[$idx] : '%s';
            $setFragments[] = '`' . $col . '` = ' . $format;
            $idx++;
        }

        // Explicit NULL clearing folded into the same SET clause as the rest
        // of the row (single merged UPDATE, not a second independent
        // statement): these carry no bound placeholder (NULL is a SQL
        // literal here, never passed through %d, which would coerce it to
        // 0), so appending them after the placeholder fragments does not
        // shift $updateParams' positional alignment. One statement means
        // there is nothing for a mid-request DB failure to leave half
        // applied.
        if ($startTs === null) {
            $setFragments[] = '`start_ts` = NULL';
        }
        if ($endTs === null) {
            $setFragments[] = '`end_ts` = NULL';
        }

        foreach ($changes as $mode) {
            if ($mode === null) {
                $setFragments[] = '`query_mode` = NULL';
            } else {
                $setFragments[] = '`query_mode` = %s';
                $updateData['query_mode'] = $mode;
            }
        }

        if (array_key_exists('queryOrderKey', $context)) {
            if ($context['queryOrderKey'] === null) {
                $setFragments[] = '`query_order_key` = NULL';
            } else {
                $setFragments[] = '`query_order_key` = UNHEX(%s)';
                $updateData['query_order_key'] = $context['queryOrderKey'];
            }
        }

        $updateSql = "UPDATE `" . $table . "` SET " . implode(', ', $setFragments) .
            " WHERE `id` = %d";
        $updateParams = array_values($updateData);
        $updateParams[] = absint($update->getId());
        return new self($updateSql, $updateParams);
    }

    public function sql(): string {
        return $this->sql;
    }

    /** @return array<int, mixed> */
    public function params(): array {
        return $this->params;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectUpdateStatement::class);
}
