<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The kinds of content the 404 page's suggestions look at, as the identity a cached or published candidate list is
 * checked against (the automatic redirect matches under its own scope).
 *
 * It is a class of its own, not a method on SuggestionDisplayOptions or SpellingMatchScope, because both shipped
 * before this question had an answer here: a request that began on 4.4.3 keeps that release's copy of either in memory
 * after an update and would be asked for a method it does not declare. This class is always the new one. Delete with
 * 4.4.3 update support.
 */
final class ABJ404_Solution_SuggestionPageScope {

    /** The scope the 404 page's suggestions are matched under for these settings. */
    public static function of(ABJ404_Solution_SuggestionDisplayOptions $options): ABJ404_Solution_SpellingMatchScope {
        return ABJ404_Solution_SpellingMatchScope::fromFlags($options->getSuggestCatsString(), $options->getSuggestTagsString());
    }
}
