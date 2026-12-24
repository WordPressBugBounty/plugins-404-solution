<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves stored "ID|TYPE" permalink references into live arrays of
 * {id, type, score, link, title, status} by querying the WordPress entity
 * (post, term, attachment, etc.) the reference points at.
 *
 * Extracted from ABJ404_Solution_Functions per design-audit-2026-06-02
 * M201 (Functions.php grab-bag split). This is a translation/lookup
 * concern, not a string/url utility.
 */
class ABJ404_Solution_PermalinkResolver {

    /** Turns ID|TYPE, SCORE into an array with id, type, score, link, and title.
     *
     * @param string $idAndType e.g. 15|POST is a page ID of 15 and a type POST.
     * @param int|float $linkScore
     * @param string $rowType if this is "image" then wp_get_attachment_image_src() is used.
     * @param array<string, mixed>|null $options in case an external URL is used.
     * @return array<string, mixed> an array with id, type, score, link, and title.
     */
    static function permalinkInfoToArray($idAndType, $linkScore, $rowType = null, $options = null) {
        if ($idAndType == null) {
            return array('score' => -999);
        }

        $meta = explode("|", $idAndType);
        $permalink = array(
            'id'     => $meta[0],
            // Handle malformed data that doesn't contain a pipe separator
            'type'   => isset($meta[1]) ? $meta[1] : '',
            'score'  => $linkScore,
            'status' => 'unknown',
            'link'   => 'dunno',
        );

        /** @var int $idInt */
        $idInt = (int)$permalink['id'];
        // Use strict comparison to avoid null/false == 0 issues with type coercion
        // Cast to int for comparison since ABJ404_TYPE_* constants are integers
        $typeInt = ABJ404_Solution_ExactInteger::readOr($permalink['type'], 0, -1);

        self::resolveByType($permalink, $typeInt, $idInt, $rowType, $options);

        if ($permalink['status'] === false) {
            $permalink['status'] = 'trash';
        }

        // Decode anything that might be encoded to support utf8 characters.
        // An external link is a stored destination, sent as the admin typed it:
        // decoding would unwrap a nested URL or turn %2B into a plus.
        $sanitizer = ABJ404_Solution_ServiceLocator::get('sanitizer');
        $linkVal = is_string($permalink['link']) ? $permalink['link']
            : (is_scalar($permalink['link']) ? (string)$permalink['link'] : '');
        $permalink['link'] = $sanitizer->normalizeUrlString(
            $linkVal, array('decode' => $typeInt !== ABJ404_TYPE_EXTERNAL));
        $titleVal = (array_key_exists('title', $permalink) && is_string($permalink['title']))
            ? $permalink['title'] : '';
        $permalink['title'] = $sanitizer->normalizeUrlString($titleVal);

        return $permalink;
    }

    /**
     * The URL an internal redirect destination (post, category or tag) points
     * at, or '' when the type is not internal or the destination no longer
     * resolves (an unpublished or deleted post, a deleted term).
     *
     * Exporters use this so an exported rule points where the live redirect
     * points. A redirect's final_dest is a wp_posts.ID for a post redirect and
     * a wp_terms.term_id for a category or tag redirect. Those id spaces
     * overlap, so the post-keyed permalink cache applies to post redirects
     * only: read for a term, it names whichever post shares the number.
     *
     * The link is returned as WordPress built it, without the decoding
     * permalinkInfoToArray() applies for display.
     *
     * @param int $type ABJ404_TYPE_* of the redirect row.
     * @param string $finalDest The row's final_dest.
     * @param string $cachedPostUrl Permalink-cache url joined for a post redirect, '' if none.
     * @return string
     */
    public static function internalDestinationUrl(int $type, string $finalDest, string $cachedPostUrl = ''): string {
        if ($type !== ABJ404_TYPE_POST && $type !== ABJ404_TYPE_CAT && $type !== ABJ404_TYPE_TAG) {
            return '';
        }
        $idInt = ABJ404_Solution_ExactInteger::read($finalDest, 1);
        if ($idInt === null) {
            return '';
        }
        if ($type === ABJ404_TYPE_POST) {
            // A cached URL is not evidence that the destination is still live.
            // Match getPermalinkFromURLSamePage.sql before trusting either URL source.
            if (!in_array(get_post_status($idInt), array('publish', 'published'), true)) {
                return '';
            }
            if ($cachedPostUrl !== '') {
                return $cachedPostUrl;
            }
        }
        $permalink = array('id' => $finalDest, 'type' => (string)$type, 'score' => 0,
            'status' => 'unknown', 'link' => '');
        self::resolveByType($permalink, $type, $idInt, null, null);
        // fillTag / fillCategory mark a term that no longer exists as 'trash'.
        if ($type !== ABJ404_TYPE_POST && $permalink['status'] !== 'published') {
            return '';
        }
        return is_string($permalink['link']) ? $permalink['link'] : '';
    }

    /**
     * Fill link/title/status on $permalink for the recognized $typeInt.
     *
     * @param array<string, mixed> $permalink (by-ref) mutated with link/title/status
     * @param int $typeInt one of the ABJ404_TYPE_* integer constants, or -1 for unrecognized
     * @param int $idInt
     * @param string|null $rowType
     * @param array<string, mixed>|null $options
     * @return void
     */
    private static function resolveByType(array &$permalink, $typeInt, $idInt, $rowType, $options) {
        if ($typeInt === ABJ404_TYPE_POST) {
            self::fillPost($permalink, $idInt, $rowType);
        } else if ($typeInt === ABJ404_TYPE_TAG) {
            self::fillTag($permalink, $idInt);
        } else if ($typeInt === ABJ404_TYPE_CAT) {
            self::fillCategory($permalink, $idInt);
        } else if ($typeInt === ABJ404_TYPE_HOME) {
            // Ask for the home page's real URL, path included, and pin exactly
            // one trailing delimiter on whatever comes back.
            //
            // Callers append the 404ing request's own comment-page/query part
            // to this link (PluginLogicPageOrdering::buildFinalRedirectDestination),
            // so the link has to name the home page on its own. get_home_url()
            // with no path usually returns the site root WITHOUT a trailing
            // slash ("https://site.com", "https://site.com/blog"), and that
            // append then produces a URL whose path is not the home page:
            // "https://site.com/blog?page=1" asks the server for a file named
            // "blog", which bounces straight back to "/blog/?page=1" and 404s
            // again (support report 282).
            //
            // The '/' path argument is not enough on its own. WordPress never
            // normalizes the `home` option (sanitize_option('home') only runs
            // sanitize_url()), and the `home_url` filter runs last, so
            // WP_HOME, a multisite mapping, or a multilingual plugin can hand
            // back a URL that already ends in a slash. get_home_url(null, '/')
            // would then return "https://site.com//", whose path is likewise
            // not the home page. rtrim + '/' is idempotent, so the delimiter
            // is pinned regardless of what the option or the filter returns.
            $homeUrl = get_home_url(null, '/');
            $permalink['link'] = rtrim(is_string($homeUrl) ? $homeUrl : '', '/') . '/';
            $permalink['title'] = get_bloginfo('name');
            $permalink['status'] = 'published';
        } else if ($typeInt === ABJ404_TYPE_EXTERNAL) {
            self::fillExternal($permalink, $options);
        } else if ($typeInt === ABJ404_TYPE_404_DISPLAYED) {
            $permalink['link'] = '404';
            $permalink['status'] = 'published';
        } else {
            // A corrupt/unrecognized redirect row (e.g. empty or garbage type
            // from a damaged DB record) is a tolerable data condition: the
            // resolver simply can't resolve it, so the row is left in its
            // unresolvable 'unknown'/'dunno' state for the caller to skip.
            // Per Defensive Coding Philosophy #8, bad-data the plugin can
            // function past is logged at WARNING level -- not errorMessage(),
            // which fires a production telemetry report / admin error notice.
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
            $logger->warn("Unrecognized permalink type: " .
                wp_kses_post((string)json_encode($permalink)));
        }
    }

    /**
     * @param array<string, mixed> $permalink (by-ref)
     * @param int $idInt
     * @param string|null $rowType
     * @return void
     */
    private static function fillPost(array &$permalink, $idInt, $rowType) {
        if ($rowType == 'image') {
            $imageURL = wp_get_attachment_image_src($idInt, "attached-image");
            $permalink['link'] = is_array($imageURL) ? $imageURL[0] : '';
        } else {
            $permalink['link'] = get_permalink($idInt);
        }
        $permalink['title'] = get_the_title($idInt);
        $permalink['status'] = get_post_status($idInt);
    }

    /**
     * @param array<string, mixed> $permalink (by-ref)
     * @param int $idInt
     * @return void
     */
    private static function fillTag(array &$permalink, $idInt) {
        $permalink['link'] = get_tag_link($idInt);
        $tag = get_term($idInt);
        if (is_object($tag) && !is_wp_error($tag)) {
            $permalink['title'] = $tag->name;
        } else {
            $permalink['title'] = $permalink['link'];
        }
        $permalink['status'] = ($permalink['title'] == null || $permalink['title'] == '') ? 'trash' : 'published';
    }

    /**
     * Uses get_term_link() instead of get_category_link() to support
     * custom taxonomies like WooCommerce product_cat.
     *
     * @param array<string, mixed> $permalink (by-ref)
     * @param int $idInt
     * @return void
     */
    private static function fillCategory(array &$permalink, $idInt) {
        $catTerm = get_term($idInt);
        if (is_object($catTerm) && !is_wp_error($catTerm)) {
            $termLink = get_term_link($catTerm);
            $permalink['link'] = is_wp_error($termLink) ? get_category_link($idInt) : $termLink;
            $permalink['title'] = $catTerm->name;
        } else {
            $permalink['link'] = get_category_link($idInt);
            $permalink['title'] = $permalink['link'];
        }
        $permalink['status'] = ($permalink['title'] == null || $permalink['title'] == '') ? 'trash' : 'published';
    }

    /**
     * @param array<string, mixed> $permalink (by-ref)
     * @param array<string, mixed>|null $options
     * @return void
     */
    private static function fillExternal(array &$permalink, $options) {
        $permalink['link'] = $permalink['id'];
        if ($permalink['link'] == ABJ404_TYPE_EXTERNAL) {
            if ($options == null) {
                $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions();
            }
            $urlDestination = (array_key_exists('dest404pageURL', $options) &&
                isset($options['dest404pageURL']) ? $options['dest404pageURL'] :
                'External URL not found in options ABJ404 Solution Error');
            $permalink['link'] = $urlDestination;
        }
        $permalink['status'] = 'published';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PermalinkResolver::class);
}
