<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A full query with its top-level parameters in name order. Each group keeps
 * its original fields and their sequence, including repeats and array fields.
 * Both spellings use the same server-side byte projections as literal lookup.
 *
 * @phpstan-type QueryTuple array{string, list<string>}
 * @phpstan-type QueryIdentity array{exact: QueryTuple, folded: QueryTuple, key: string}
 */
final class ABJ404_Solution_RedirectQueryIdentity {

    public static function isEligible(int $status, ?string $mode): bool {
        return $status === ABJ404_STATUS_MANUAL && ($mode === null || $mode === 'exact');
    }

    /** A URL without distinct groups needs no additional lookup. */
    public static function hasMultipleGroups(string $url): bool {
        $query = explode('?', $url, 2)[1] ?? '';
        $fields = explode('&', $query);
        $first = self::groupName($fields[0]);
        foreach ($fields as $field) {
            if (self::groupName($field) !== $first) {
                return true;
            }
        }
        return false;
    }

    /** @return QueryIdentity|null */
    public static function fromProjections(string $exactUrl, string $foldedUrl): ?array {
        $exact = explode('?', $exactUrl, 2);
        $folded = explode('?', $foldedUrl, 2);
        if (!isset($exact[1], $folded[1])) {
            return null;
        }

        $groups = array();
        $foldedFields = explode('&', $folded[1]);
        foreach (explode('&', $exact[1]) as $position => $field) {
            $foldedField = $foldedFields[$position];
            $name = self::groupName($field);
            // Prefix the name so PHP preserves it as a string array key.
            $group = ':' . $name;
            if (!isset($groups[$group])) {
                $groups[$group] = array('name' => $name, 'foldedName' => self::groupName($foldedField),
                    'exactFields' => array(), 'foldedFields' => array());
            }
            $groups[$group]['exactFields'][] = $field;
            $groups[$group]['foldedFields'][] = $foldedField;
        }
        if (count($groups) < 2) {
            return null;
        }

        // The exact name breaks ties such as A and a before their whole fields
        // are folded. Exchanging their values then changes the folded tuple.
        usort($groups, static function (array $left, array $right): int {
            return strcmp($left['foldedName'], $right['foldedName']) ?: strcmp($left['name'], $right['name']);
        });
        $exactGroups = array();
        $foldedGroups = array();
        foreach ($groups as $group) {
            $exactGroups[] = implode('&', $group['exactFields']);
            $foldedGroups[] = implode('&', $group['foldedFields']);
        }
        $foldedTuple = array($folded[0], $foldedGroups);
        return array('exact' => array($exact[0], $exactGroups), 'folded' => $foldedTuple,
            'key' => hash('sha256', serialize($foldedTuple)));
    }

    private static function groupName(string $field): string {
        $name = explode('=', $field, 2)[0];
        if (preg_match('/(?:\[|%5b).*(?:\]|%5d)$/isD', $name, $suffix, PREG_OFFSET_CAPTURE) === 1) {
            return substr($name, 0, $suffix[0][1]);
        }
        return $name;
    }
}
