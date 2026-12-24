<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whether a stored status marks a recorded request (a captured, ignored or later URL) rather than a redirect rule.
 * Such a row is evidence of a 404, not a redirect: no visitor is sent anywhere by it, and giving the URL a
 * destination promotes the row in place. Every place that asks "does this URL already have a redirect?" asks this.
 *
 * It is a class of its own, not a method on RedirectWriteAdmissionPolicy, because that policy shipped before 4.4.3
 * added the question: a request that began on 4.4.2 keeps that release's policy in memory after an update and would be
 * asked for a method it does not declare. This class is always the new one. Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_EvidenceRedirectStatus {

    /**
     * @param mixed $status A status as stored (an int, or the numeric string a database row carries).
     */
    public static function is($status): bool {
        return in_array(ABJ404_Solution_ExactInteger::readOr($status, 0, 0),
            array(ABJ404_STATUS_CAPTURED, ABJ404_STATUS_IGNORED, ABJ404_STATUS_LATER), true);
    }
}
