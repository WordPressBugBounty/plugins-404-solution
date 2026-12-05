<?php
/** System clock and WordPress 5.0 timezone boundary. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use DateTimeImmutable;
use DateTimeZone;

/** Format dates using the site's timezone_string or gmt_offset option. */
final class SystemClock implements Clock
{
    /** Return current epoch seconds from PHP. */
    public function now(): int
    {
        return time();
    }

    /** Match WordPress's timezone option precedence and offset rendering. */
    public function timezoneString(): string
    {
        $namedZone = \get_option('timezone_string');
        if ($namedZone) {
            return (string) $namedZone;
        }
        $offset = (float) \get_option('gmt_offset');
        $hours = (int) $offset;
        $minutes = (int) abs(($offset - $hours) * 60);
        return sprintf('%s%02d:%02d', $offset < 0 ? '-' : '+', abs($hours), $minutes);
    }

    /** Apply the site timezone without changing PHP's process timezone. */
    public function format(int $ts, string $format): string
    {
        $instant = new DateTimeImmutable('@' . $ts);
        return $instant->setTimezone(new DateTimeZone($this->timezoneString()))->format($format);
    }
}
