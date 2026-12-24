<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The conditions[] payload of an Edit Redirect submission, reduced to what the
 * redirects repository accepts.
 *
 * Whitelists condition types and operators and coerces logic to AND/OR, so
 * anything the form could not have produced is dropped before it reaches the
 * database write. Pure request interpretation: it reads the request source it is given
 * and returns a value, with no database access, logging or user-facing copy.
 *
 * Reports how many were dropped for being over the maximum, separately from
 * the ones skipped for being unrecognized. The two are not the same event: an
 * unknown condition type is garbage and dropping it silently is right, while a
 * VALID rule dropped for arriving 51st changes how the redirect behaves versus
 * what the admin configured, and the only signal they would otherwise get is
 * the rows being absent next time they happen to open the screen.
 */
final class ABJ404_Solution_SubmittedRedirectConditions {

    /**
     * Cardinality cap on the conditions[] POST payload. Every accepted
     * condition becomes its own INSERT statement inside
     * RedirectConditionsRepository::saveRedirectConditions()'s replacement
     * transaction, so this bounds the SQL workload (and in-memory statement
     * array) a single edit request can generate. The admin UI's "+ Add
     * Condition" button has no client-side cap, but a redirect with dozens
     * of conditions is already an edge case -- 50 is comfortably above any
     * realistic legitimate use while still rejecting a forged or accidental
     * oversized request (e.g. 50,000 conditions).
     */
    const MAX_CONDITIONS = 50;

    /** @var array<int, array<string, mixed>> */
    private $conditions;

    /** @var int */
    private $droppedOverMaximum;

    /**
     * @param array<int, array<string, mixed>> $conditions Sanitized conditions, in submitted order.
     * @param int $droppedOverMaximum How many valid-looking conditions were cut for arriving past the cap.
     */
    private function __construct(array $conditions, int $droppedOverMaximum) {
        $this->conditions = $conditions;
        $this->droppedOverMaximum = $droppedOverMaximum;
    }

    /**
     * Sanitize the conditions[] POST payload into the shape redirectsRepo
     * accepts. Whitelists condition types and operators; coerces logic to
     * AND/OR.
     *
     * @param RequestSource $post The POST source of the request whose nonce verified.
     * @return self
     */
    public static function fromRequest(RequestSource $post): self {
        $rows = $post->members('conditions') ?? array();
        // Enforce the domain maximum before sanitizing/inserting, rather than
        // rejecting the entire edit over an oversized payload: the rest of the
        // save is the admin's real work and is valid. Rows past the cap are
        // counted but never read.
        $droppedOverMaximum = max(0, count($rows) - self::MAX_CONDITIONS);
        if ($droppedOverMaximum > 0) {
            $rows = array_slice($rows, 0, self::MAX_CONDITIONS);
        }
        $sanitizedConditions = [];
        $allowedConditionTypes = [
            'login_status', 'user_role', 'referrer',
            'user_agent', 'ip_range', 'http_header',
        ];
        $allowedOperators = [
            'equals', 'not_equals', 'contains',
            'not_contains', 'regex', 'cidr',
        ];
        foreach ($rows as $row) {
            $condType = $post->cell('conditions', $row, 'condition_type') ?? '';
            if (!in_array($condType, $allowedConditionTypes, true)) {
                continue;
            }
            $condLogic = strtoupper($post->cell('conditions', $row, 'logic') ?? '') === 'OR' ? 'OR' : 'AND';
            $condOperator = $post->cell('conditions', $row, 'operator') ?? 'equals';
            if (!in_array($condOperator, $allowedOperators, true)) {
                $condOperator = 'equals';
            }
            $condValue = $post->cell('conditions', $row, 'value') ?? '';
            $condSortOrder = absint($post->cell('conditions', $row, 'sort_order') ?? '0');

            $sanitizedConditions[] = [
                'logic'          => $condLogic,
                'condition_type' => $condType,
                'operator'       => $condOperator,
                'value'          => $condValue,
                'sort_order'     => $condSortOrder,
            ];
        }
        return new self($sanitizedConditions, $droppedOverMaximum);
    }

    /** @return array<int, array<string, mixed>> The conditions to save, in submitted order. */
    public function conditions(): array {
        return $this->conditions;
    }

    /** @return int How many valid conditions were not kept because they arrived past MAX_CONDITIONS. */
    public function droppedOverMaximum(): int {
        return $this->droppedOverMaximum;
    }

    /**
     * Upgrade-only: 4.4.2's edit handler, still in memory during an update, passes the raw conditions[] array. It has
     * verified the form's nonce by then, so the same rows are read here through the sanitizing reader. Answering with
     * no conditions would delete the redirect's saved ones. Delete with 4.4.2 update support.
     *
     * @param array<mixed, mixed> $rawConditions Unused: the request itself is read.
     */
    public static function fromRawConditions(array $rawConditions): self {
        check_admin_referer('abj404editRedirect');
        return self::fromRequest(\ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput::post());
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SubmittedRedirectConditions::class);
}
