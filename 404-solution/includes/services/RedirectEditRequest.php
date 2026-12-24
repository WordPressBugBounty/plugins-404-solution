<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * What the Edit Redirect screen was asked to do.
 *
 * Reads the incoming request and answers two questions the edit screen needs
 * before it can render anything: which redirect ids were named, and which list
 * page the admin arrived from. Pure request interpretation -- no HTML, no
 * user-facing copy, no database access, and no logging -- so the answers can be
 * asserted directly instead of by scraping rendered markup, and so a getter
 * here never writes anything (enforced by scripts/lint/lint-hidden-write-getters).
 *
 * The two questions live together because they are read from the same request
 * in the same breath and every consumer needs both: the edit form needs the
 * ids to load and the source page for its "back" link and hidden inputs, and
 * the missing-row notice needs the ids to name and the same source page to
 * send the admin back to.
 *
 * This is also the single answer to "which subpage is a real one". The write
 * side used to keep its own tab list in EditRedirectHandler while this class
 * validated only by excluding the edit tab, so the same question had two
 * answers that could drift apart -- and the weaker of the two fed a link the
 * admin clicks.
 */
class ABJ404_Solution_RedirectEditRequest {

    /**
     * Every subpage the edit screen can legitimately have been opened from,
     * and the only values getSourcePage() will return.
     *
     * Deliberately NOT including 'abj404_edit': the edit screen must not offer
     * to send the admin back to the screen they are already on.
     *
     * @var array<int, string>
     */
    const LIST_SUBPAGES = array('abj404_redirects', 'abj404_captured', 'abj404_logs',
            'abj404_stats', 'abj404_tools', 'abj404_options');

    /** Where the edit screen returns to when the request names nothing usable. */
    const DEFAULT_SUBPAGE = 'abj404_redirects';

    /** Request named a single redirect through the GET id parameter. */
    const SOURCE_GET_ID = 'get_id';

    /** Request named a single redirect through the POST id parameter. */
    const SOURCE_POST_ID = 'post_id';

    /** Request named a set of redirects through the idnum parameter. */
    const SOURCE_IDNUM = 'idnum';

    /**
     * Most redirects one request may name at once.
     *
     * The set arrives as a repeatable form field, so its size is chosen by the
     * client, and every consumer scales with it: one `IN (...)` lookup over the
     * whole set, then a hidden input and a rendered table row per id. Without a
     * ceiling the request decides how much work the server does.
     *
     * Set well above any real bulk selection -- the admin tables page in the
     * dozens, and the REST list endpoint caps a page at 100 -- so an admin who
     * selects everything on a very large page is unaffected, and only a set no
     * screen produces is bounded.
     */
    const MAX_SELECTED_IDS = 2000;

    /**
     * The nonce actions that vouch for a POST naming redirects: the edit form's own link nonce, and the
     * list tables' bulk form nonce (the "Edit Redirects" bulk action posts the checked ids).
     *
     * @var array<int, string>
     */
    const POST_NONCE_ACTIONS = array('abj404editRedirect', 'abj404_bulkProcess');

    /** @var ABJ404_Solution_Functions */
    private $f;

    /**
     * @param ABJ404_Solution_Functions $f Provides regexMatch.
     */
    public function __construct($f) {
        $this->f = $f;
    }

    /**
     * Which list page the edit screen was opened from.
     *
     * Falls back to the Redirects list when the request names nothing usable,
     * which includes the edit screen itself -- so a reload of the edit URL
     * cannot make the screen offer to send the admin back to itself.
     *
     * Returns a member of LIST_SUBPAGES or nothing at all: the answer is a
     * subpage key, so a value that is not one is not an answer to narrow later.
     * Returning the raw sanitized string made this a half-parse, and the raw
     * string went straight into the back link as
     * '?page=...&subpage=' . esc_attr($sourcePage) -- esc_attr escapes HTML,
     * not URL components, so an '&' rode through and appended parameters of
     * the caller's choosing to a link the admin is invited to click.
     *
     * @return string One of self::LIST_SUBPAGES.
     */
    public function getSourcePage(): string {
        $sourcePage = $this->sanitizedScalar('source_page');
        if ($sourcePage === '') {
            $sourcePage = $this->sanitizedScalar('subpage');
        }
        return self::isListSubpage($sourcePage) ? $sourcePage : self::DEFAULT_SUBPAGE;
    }

    /**
     * Whether a value names a real plugin list page.
     *
     * Public so the write side resolves the same question through the same
     * list rather than keeping a second copy of it.
     *
     * @param mixed $subpage
     */
    public static function isListSubpage($subpage): bool {
        return is_string($subpage) && in_array($subpage, self::LIST_SUBPAGES, true);
    }

    /**
     * Which redirect ids the request named.
     *
     * Returns null when the request named no usable redirect at all: no id
     * parameter, or an idnum parameter that sanitizes down to nothing (empty
     * array, all zeros, non-numeric). Callers treat null as "nothing was
     * selected", which is a different message from "these ids have no row" --
     * the latter would print an empty id list.
     *
     * Otherwise one of four mutually exclusive states, which is why the answer
     * is an object and not a bag of keys: single, bulk, refused-as-too-many, or
     * refused-as-expired-link (a POST that named redirects but whose nonce did not
     * verify, so it was not read). See ABJ404_Solution_RequestedRedirectIds.
     */
    public function getRequestedIds(): ?ABJ404_Solution_RequestedRedirectIds {
        $query = RequestInput::query();
        $getId = $query->line('id');
        if ($getId !== null && $this->f->regexMatch('^[0-9]+$', $getId)) {
            return ABJ404_Solution_RequestedRedirectIds::single(
                self::SOURCE_GET_ID, absint($getId));
        }

        // The POST source is taken only for a request whose nonce verified, so an unverified POST names
        // nothing. The query string needs no nonce: this screen only displays what the ids name.
        $judged = $this->judgePost();
        $post = $judged['verified'];
        $postId = $post !== null ? $post->line('id') : null;
        if ($postId !== null && $this->f->regexMatch('^[0-9]+$', $postId)) {
            return ABJ404_Solution_RequestedRedirectIds::single(
                self::SOURCE_POST_ID, absint($postId));
        }

        $rawIds = $this->namedIdnum($query);
        if ($rawIds === null && $post !== null) {
            $rawIds = $this->namedIdnum($post);
        }
        if ($rawIds === null) {
            // Nothing usable from the query string or a verified POST. A POST that failed its nonce is not
            // "nothing selected": it named redirects the admin chose, and the link they used has expired.
            $expiredSource = $judged['expiredSource'];
            return $expiredSource !== null
                ? ABJ404_Solution_RequestedRedirectIds::refusedAsExpiredLink($expiredSource)
                : null;
        }

        $requestedCount = count($rawIds);
        // Refused before any id is used: the ceiling bounds the work one request can cause. The reader
        // has already cleaned the list in one linear pass, which PHP's max_input_vars bounds the same
        // way it bounds parsing the request.
        if ($requestedCount > self::MAX_SELECTED_IDS) {
            return ABJ404_Solution_RequestedRedirectIds::refusedAsTooMany(
                self::SOURCE_IDNUM, $requestedCount);
        }
        $ids = array_values(array_filter(array_map(
                function (string $v): int { return absint($v); },
                $rawIds), function (int $v): bool { return $v > 0; }));
        // bulk() answers null for a set that sanitized down to nothing, which
        // is the same "no usable id" this method returns for a missing
        // parameter -- one definition of empty rather than two.
        return ABJ404_Solution_RequestedRedirectIds::bulk(
            self::SOURCE_IDNUM, $ids, $requestedCount);
    }

    /**
     * Judge the current POST by its nonce, in the one function that takes the POST source: the nonce check and
     * the source it makes readable stay side by side.
     *
     * `verified` is the POST source when the nonce verifies for one of the edit screen's actions, and goes to a
     * caller only then. When it does not verify, `expiredSource` says only whether the POST NAMED redirects
     * (which request field it carries, as the SOURCE_* label): the fields are asked about by presence and
     * nothing else, so no value is unslashed or sanitized, because no request value is read before its nonce
     * verifies. The field names are fixed by the edit form and the list tables' bulk form.
     *
     * @return array{verified: ?RequestSource, expiredSource: ?string}
     */
    private function judgePost(): array {
        $post = RequestInput::post();
        $nonce = $post->line('_wpnonce') ?? RequestInput::query()->line('_wpnonce') ?? '';
        foreach (self::POST_NONCE_ACTIONS as $nonceAction) {
            if (wp_verify_nonce($nonce, $nonceAction)) {
                return array('verified' => $post, 'expiredSource' => null);
            }
        }
        if ($post->has('id')) {
            return array('verified' => null, 'expiredSource' => self::SOURCE_POST_ID);
        }
        if ($post->has('idnum')) {
            return array('verified' => null, 'expiredSource' => self::SOURCE_IDNUM);
        }
        return array('verified' => null, 'expiredSource' => null);
    }

    /**
     * The ids a source names through `idnum`: a repeated field, or a single value as a one-id set.
     * Null when the source names none.
     *
     * @return array<int, string>|null
     */
    private function namedIdnum(RequestSource $source): ?array {
        $list = $source->lines('idnum');
        if ($list !== null) {
            return $list;
        }
        $single = $source->line('idnum');
        return $single !== null ? array($single) : null;
    }

    /**
     * One sanitized query string value (or a verified POST value) as a string.
     *
     * Reads through the shared request reader directly rather than through
     * View_Shared's wrapper: this class answers a question about the request,
     * so it must not depend on the presentation layer to do so.
     *
     * @param string $name
     * @return string '' when absent.
     */
    private function sanitizedScalar(string $name): string {
        $fromQuery = RequestInput::query()->line($name);
        if ($fromQuery !== null) {
            return $fromQuery;
        }
        $post = $this->judgePost()['verified'];
        return $post !== null ? ($post->line($name) ?? '') : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectEditRequest::class);
}
