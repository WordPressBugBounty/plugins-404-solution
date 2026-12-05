<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thrown by the one listener a forecast puts on WordPress's `status_header` filter while core settles the status
 * of the address it is asked about.
 *
 * Core's `handle_404()` marks the main query a 404 (or leaves it not one) and only then sends the status line
 * and the no-cache headers. A forecast wants the verdict and must not send either to the request that asked,
 * which is a REST call or a WP-CLI command. Throwing here leaves the verdict on the query with nothing sent;
 * {@see ABJ_404_Solution_WordPressMainQuery} catches it and puts every hook back as it was. It carries no data.
 */
// allow-no-test-found: data-less exception class (no behavior); thrown and caught by ABJ_404_Solution_WordPressMainQuery, exercised in WordPressMainQueryTest.
class ABJ_404_Solution_ForecastStatusLineHeld extends RuntimeException {
}
