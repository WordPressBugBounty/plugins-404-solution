<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Which redirects one Edit Redirect request named, as one of four states.
 *
 * The states are mutually exclusive and were previously carried as five
 * independent array keys -- a nullable single id, a list, a source string, a
 * `truncated` flag and a count -- which made incoherent combinations
 * expressible: a single id AND a populated list, a bulk answer labelled with a
 * single-id source, a refusal that still carried ids to edit. Nothing built
 * those combinations, but nothing stopped the next edit from doing so either,
 * and a consumer branching on the wrong key would act on the wrong redirects.
 *
 * Four named constructors and a private one, so the only reachable shapes are:
 *
 *   - SINGLE:  exactly one id, from the GET or POST `id` parameter.
 *   - BULK:    one or more ids from `idnum`, within the plugin's ceiling.
 *   - REFUSED: the request named more than the ceiling, so it names NO ids at
 *              all. Deliberately not "the first N of them": editing a subset
 *              of what the admin selected, with no way to see which was
 *              dropped, is worse than refusing (see
 *              ABJ404_Solution_RedirectEditRequest::MAX_SELECTED_IDS).
 *   - EXPIRED: a POST named redirects but its nonce did not verify (a page left open past the nonce
 *              lifetime), so it was not read and names NO ids. Deliberately not "nothing was selected":
 *              the admin did select redirects, and the screen tells them the link expired.
 *
 * `requestedCount` survives on every state that read the request, including REFUSED, because the
 * refusal has to name the real number back to the admin. EXPIRED reads nothing, so its count is 0.
 */
final class ABJ404_Solution_RequestedRedirectIds {

    /** Exactly one redirect, named through the GET or POST `id` parameter. */
    const KIND_SINGLE = 'single';

    /** A set named through `idnum`, within the plugin's ceiling. */
    const KIND_BULK = 'bulk';

    /** More than the ceiling, so no ids at all. */
    const KIND_REFUSED_TOO_MANY = 'refused_too_many';

    /** A POST named redirects but its nonce did not verify, so it was not read and names no ids. */
    const KIND_REFUSED_EXPIRED_LINK = 'refused_expired_link';

    /**
     * @var string Which of the four states this is.
     *
     * Explicit rather than inferred from the id count. A bulk selection of one
     * (`idnum[]=5`) and a single-id request both hold one id, and they render
     * differently -- deducing the state from count() would route the former
     * into the single-record form.
     */
    private $kind;

    /** @var string One of ABJ404_Solution_RedirectEditRequest's SOURCE_* values. */
    private $source;

    /** @var array<int, int> The ids to act on. Always empty when refused. */
    private $ids;

    /** @var int How many the request named, before any ceiling was applied. */
    private $requestedCount;

    /**
     * Keyed, because `kind` and `source` are both strings: positionally they
     * transpose into a type-correct call that labels a bulk request as a
     * single one, which is the exact confusion this type exists to end. PHP 7.4
     * is the floor here, so named arguments are not available.
     *
     * @param array{kind: string, source: string, ids: array<int, int>, requested_count: int} $state
     */
    private function __construct(array $state) {
        $this->kind = $state['kind'];
        $this->source = $state['source'];
        $this->ids = $state['ids'];
        $this->requestedCount = $state['requested_count'];
    }

    /** One redirect, named through the GET or POST `id` parameter. */
    public static function single(string $source, int $id): self {
        return new self(array('kind' => self::KIND_SINGLE, 'source' => $source,
            'ids' => array($id), 'requested_count' => 1));
    }

    /**
     * A bulk selection within the ceiling, or null when it names no ids.
     *
     * @param array<int, int> $ids A set that sanitizes to nothing yields null
     *   rather than an empty bulk request.
     * @param int $requestedCount How many the request NAMED, which can exceed
     *   count($ids) when some entries sanitized away to nothing.
     */
    public static function bulk(string $source, array $ids, int $requestedCount): ?self {
        // An empty set is not a bulk request with nothing in it; it is "the
        // request named no usable id", which callers already represent as null.
        // Deciding that here rather than at the call site is what keeps a
        // KIND_BULK holding zero ids unrepresentable instead of merely
        // undocumented.
        if ($ids === array()) {
            return null;
        }
        return new self(array('kind' => self::KIND_BULK, 'source' => $source,
            'ids' => array_values($ids), 'requested_count' => $requestedCount));
    }

    /** A selection larger than the plugin will carry. Names no ids on purpose. */
    public static function refusedAsTooMany(string $source, int $requestedCount): self {
        return new self(array('kind' => self::KIND_REFUSED_TOO_MANY, 'source' => $source,
            'ids' => array(), 'requested_count' => $requestedCount));
    }

    /**
     * A POST that named redirects through `source` but whose nonce did not verify.
     *
     * Only the PRESENCE of the field was noticed: WordPress.org's rule is that no request value is read
     * before its nonce verifies, so there are no ids and no count. The screen says the link expired and
     * sends the admin back, as WordPress's own expired-link page does for a failed check_admin_referer().
     *
     * @param string $source Which of ABJ404_Solution_RedirectEditRequest's POST sources was present.
     */
    public static function refusedAsExpiredLink(string $source): self {
        return new self(array('kind' => self::KIND_REFUSED_EXPIRED_LINK, 'source' => $source,
            'ids' => array(), 'requested_count' => 0));
    }

    /** Which request parameter the answer came from. */
    public function source(): string {
        return $this->source;
    }

    /** Whether this names exactly one redirect through the `id` parameter. */
    public function isSingle(): bool {
        return $this->kind === self::KIND_SINGLE;
    }

    /** The single id, or null when this is not a single-id request. */
    public function singleId(): ?int {
        return $this->isSingle() ? $this->ids[0] : null;
    }

    /**
     * Every id to act on. Empty when the request was refused, which is why
     * callers must check wasRefusedAsTooMany() and wasRefusedAsExpiredLink() first: an empty
     * list here means "nothing to edit", and the reason matters to the admin.
     *
     * @return array<int, int>
     */
    public function ids(): array {
        return $this->ids;
    }

    /** How many redirects the request named, before the ceiling was applied; 0 when it was not read. */
    public function requestedCount(): int {
        return $this->requestedCount;
    }

    /** Whether the request named more redirects than one screen may carry. */
    public function wasRefusedAsTooMany(): bool {
        return $this->kind === self::KIND_REFUSED_TOO_MANY;
    }

    /** Whether the request was a POST naming redirects whose nonce did not verify, so it was not read. */
    public function wasRefusedAsExpiredLink(): bool {
        return $this->kind === self::KIND_REFUSED_EXPIRED_LINK;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestedRedirectIds::class);
}
