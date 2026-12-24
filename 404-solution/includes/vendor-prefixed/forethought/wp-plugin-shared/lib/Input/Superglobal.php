<?php
/** The five request superglobals a reader can name, by id. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The ids of `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE` and `$_SERVER`.
 *
 * RequestSource re-exports them as its own constants, which is the public name; the readers it builds
 * (ArrayFieldReader, JsonFieldReader, AsSentReader) take the id from here, so none of them refers back to
 * RequestSource.
 *
 * @internal Use RequestInput::query() and its siblings.
 */
final class Superglobal
{
    /** `$_GET` */
    public const QUERY = 1;
    /** `$_POST` */
    public const POST = 2;
    /** `$_REQUEST` (WordPress: GET merged with POST, POST wins) */
    public const REQUEST = 3;
    /** `$_COOKIE` */
    public const COOKIE = 4;
    /** `$_SERVER` */
    public const SERVER = 5;

    /** Whether the id names one of the five superglobals. */
    public static function isKnown(int $source): bool
    {
        return $source >= self::QUERY && $source <= self::SERVER;
    }
}
