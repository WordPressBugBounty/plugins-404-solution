<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thrown by the response service of a forecast when the visit it is walking would have ended there.
 *
 * A visit ends the request after it sends a redirect, a 410 or the 404 page (the process stops). A forecast
 * must not stop the request that asked it, so the leaf that would have ended the visit records its answer
 * and throws this instead; {@see ABJ_404_Solution_RedirectForecast} catches it around the walk and reads the
 * answer from the trace and the response service. It carries no data of its own.
 */
// allow-no-test-found: data-less exception class (no behavior); thrown by ABJ_404_Solution_ForecastNotFoundResponse and caught by ABJ_404_Solution_RedirectForecast, exercised in RedirectForecastAnswersLikeAVisitDeliveryTest.
class ABJ_404_Solution_ForecastRequestEnded extends RuntimeException {
}
