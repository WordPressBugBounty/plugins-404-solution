<?php
/** Text a person typed: line breaks, `%xx` sequences and a lone `<` kept, markup made unable to run. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The read for a message a person wrote: a support request, a survey answer, a note to a seller.
 *
 * Core has no cleaner for this. `sanitize_textarea_field()` deletes every `%xx` sequence and turns the text after a
 * lone `<` into HTML entities, and `wp_strip_all_tags()` deletes everything after one. Here, in this order:
 *
 * 1. Text that is not valid in the site's charset becomes `''`, as core does.
 * 2. Control characters other than tab and line breaks are removed, so none can hide a tag from step 3.
 * 3. A complete tag is removed and the text inside it kept. An address in angle brackets (`<me@example.com>`) is not
 *    a tag.
 * 4. Every `<` still standing before a letter, `/`, `!` or `?` gets a space after it. Those are the only characters
 *    that open markup in HTML, so no `<` left in the result can, whatever steps 2 and 3 joined together. A `<` before
 *    a non-ASCII character gets one too, because a database column that cannot store the character may drop it, and so
 *    does a `<` that ends the text, because a page may print a letter right behind it.
 *
 * The promise is about the text as returned: shortening it or trimming its end can leave a `<` last again.
 *
 * No entity is ever added, so the result is plain text for an email or a JSON report. Print it through esc_html() or
 * esc_textarea() like any other text: quotes are kept, so it is not safe inside an attribute without that.
 */
final class FreeText
{
    private const CONTROLS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';
    /** `[^<>]` keeps the match linear: no attempt reads past the next `<`. */
    private const TAG = '~<(?:/?[a-z][a-z0-9-]*+(?=[\s/>])|[!?])[^<>]*+>~i';
    private const OPENER = '~<(?=[a-z/!?\x80-\xFF]|\z)~i';

    private int $source;

    /**
     * @internal Built by RequestSource, which has checked the id; the `default:` branch is the SERVER source.
     * @param int $source One of the Superglobal constants.
     */
    public function __construct(int $source)
    {
        $this->source = $source;
    }

    /** Clean text that is already unslashed, such as a field of a REST request. */
    public static function clean(string $text): string
    {
        $text = (string) preg_replace(self::CONTROLS, '', \wp_check_invalid_utf8($text));
        return (string) preg_replace(self::OPENER, '< ', trim((string) preg_replace(self::TAG, '', $text)));
    }

    /** One field of the request, or null when it is absent or not a string. */
    public function read(string $name): ?string
    {
        $clean = ['options' => [self::class, 'clean']];
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? filter_var(\wp_unslash($_GET[$name]), FILTER_CALLBACK, $clean) : null;
            case Superglobal::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? filter_var(\wp_unslash($_POST[$name]), FILTER_CALLBACK, $clean) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? filter_var(\wp_unslash($_REQUEST[$name]), FILTER_CALLBACK, $clean) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? filter_var(\wp_unslash($_COOKIE[$name]), FILTER_CALLBACK, $clean) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? filter_var(\wp_unslash($_SERVER[$name]), FILTER_CALLBACK, $clean) : null;
        }
    }
}
