<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The size limit of one logs-hits tail fold, which the fold and both of its planners share.
 *
 * A class of its own because ABJ404_Solution_LogsHitsLiveRollup may already be loaded, without the limit, in a request
 * that is running while the plugin updates.
 */
final class ABJ404_Solution_LogsHitsFoldPolicy {

    /** The most distinct URLs one fold step takes. */
    public const MAX_KEYS = 1000;
}
