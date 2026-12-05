<?php
/** Report preparation or configuration failed with a payload-free diagnostic. */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_FeedbackReportError extends UnexpectedValueException {

    /** Action that can resolve the failure. */
    public string $hint;

    /** Preserve the stable code and cause without including report contents. */
    public function __construct(string $code, string $detail, string $hint, ?Throwable $cause = null) {
        parent::__construct($detail, 0, $cause);
        $this->code = $code;
        $this->hint = $hint;
    }
}
