<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

class ABJ404_Solution_SlugChangeHandler {

    /** Engine-label prefix for a redirect created when a published post is trashed. */
    const EVENT_POST_TRASHED = 'post trashed';

    /** Engine-label prefix for a redirect created just before a published post is deleted. */
    const EVENT_POST_DELETED = 'post deleted';

    /** @var self|null */
    private static $instance = null;

    /** @var mixed */
    private $contentRepository;

    /** @var mixed */
    private $redirectsRepository;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RemovedPostParentResolver|null */
    private $parentResolver = null;

    /** @var ABJ404_Solution_PostChangeRedirectDelivery|null Injected by runtime composition. */
    private $redirectDelivery;

    /**
     * Saves (by ABJ404_Solution_PostRef::saveKey()) and removals (by post ID)
     * already processed within the current request. WordPress fires save_post
     * multiple times per save; this prevents duplicate redirects.
     * @var array<int|string, bool>
     */
    private static $processedPosts = [];

    /**
     * Test seam: clear the per-request processed-post guard set without
     * private-field reflection. Resets to the empty-array default (not null)
     * so production loops over the property stay valid (M105 singleton-reset).
     *
     * @return void
     */
    public static function resetForTests() {
        self::$processedPosts = [];
    }

    /**
     * @param ABJ404_Solution_ContentRepository|null $contentRepository Content repository
     * @param ABJ404_Solution_RedirectsRepository|null $redirectsRepository Redirects repository
     * @param ABJ404_Solution_Logging|null $logging Logging service
     * @param ABJ404_Solution_PostChangeRedirectDelivery|null $redirectDelivery Runtime transaction-aware delivery.
     */
    public function __construct($contentRepository = null, $redirectsRepository = null, $logging = null, $redirectDelivery = null) {
        $this->contentRepository = $contentRepository;
        $this->redirectsRepository = $redirectsRepository;
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->redirectDelivery = $redirectDelivery;
    }

    /** @return mixed */
    private function getContentRepository() {
        return $this->contentRepository !== null ? $this->contentRepository : ABJ404_Solution_ServiceLocator::get('content_repository');
    }

    /** @return mixed */
    private function getRedirectsRepository() {
        return $this->redirectsRepository !== null ? $this->redirectsRepository : ABJ404_Solution_ServiceLocator::get('redirects_repository');
    }

    /** @return ABJ404_Solution_RemovedPostParentResolver */
    private function getParentResolver() {
        if ($this->parentResolver === null) {
            $this->parentResolver = new ABJ404_Solution_RemovedPostParentResolver();
        }
        return $this->parentResolver;
    }

    /**
     * @param int $postId
     * @return string|null
     */
    private function getPermalinkFromCache(int $postId): ?string {
        $repository = $this->getContentRepository();
        if (!is_object($repository) || !method_exists($repository, 'getPermalinkFromCache')) {
            return null;
        }
        $permalink = call_user_func(array($repository, 'getPermalinkFromCache'), $postId);
        return is_scalar($permalink) ? (string)$permalink : null;
    }

    /**
     * @param ABJ404_Solution_RedirectSpec $spec Built from named source/destination fields.
     * @param int|string $processedKey Request guard key for this save or removal.
     * @return 'stored'|'queued'|'refused'
     */
    private function setupRedirect(ABJ404_Solution_RedirectSpec $spec, $processedKey): string {
        $delivery = 'refused';
        try {
            if ($this->redirectDelivery !== null) {
                $delivery = $this->redirectDelivery->deliver($spec);
                return $delivery;
            }
            $repository = $this->getRedirectsRepository();
            if (!is_object($repository) || !method_exists($repository, 'setupRedirect')) {
                return $delivery;
            }
            $id = call_user_func(array($repository, 'setupRedirect'), $spec);
            $delivery = ABJ404_Solution_ExactInteger::read($id, 1) !== null ? 'stored' : 'refused';
            return $delivery;
        } finally {
            // A queued intent belongs to the caller's transaction. If it rolls
            // back and retries in this request, a request-local guard must not
            // suppress re-enqueue. The durable natural key deduplicates repeated
            // hooks while that same transaction remains active.
            if ($delivery !== 'stored') {
                unset(self::$processedPosts[$processedKey]);
            }
        }
    }

    /**
     * @param array<string, mixed> $options Plugin options.
     * @return string The site's configured redirect code, 301 when unset.
     */
    private function defaultRedirectCode(array $options): string {
        return (isset($options['default_redirect']) && is_scalar($options['default_redirect']))
            ? (string)$options['default_redirect'] : '301';
    }

    /**
     * Get singleton instance
     * @return ABJ404_Solution_SlugChangeHandler
     */
    public static function getInstance() {
        if (self::$instance == null) {
            self::$instance = ABJ404_Solution_ServiceLocator::get('slug_change_handler');
        }
        return self::$instance;
    }

    /**
     * Initialize the handler and register WordPress hooks
     * @return void
     */
    static function init() {
        $me = ABJ404_Solution_ServiceLocator::get('slug_change_handler');
        ABJ404_Solution_GuardedHooks::addAction('save_post', array($me, 'save_postHandler'), 10, 3);
        ABJ404_Solution_GuardedHooks::addAction('transition_post_status', array($me, 'postStatusTransitionHandler'), 10, 3);
        ABJ404_Solution_GuardedHooks::addAction('before_delete_post', array($me, 'beforeDeletePostHandler'), 10, 2);
        if ($me->redirectDelivery !== null) {
            $me->redirectDelivery->register();
        }
    }

    /** We'll just make sure the permalink gets updated in case it's changed.
     * @param int $post_id The post ID.
     * @param \WP_Post $post The post object.
     * @param bool $update Whether this is an existing post being updated or not.
     * @return void
     */
    function save_postHandler($post_id, $post, $update) {
        try {
            // Prevent duplicate processing within same request.
            // WordPress fires save_post multiple times per save operation;
            // the guard must live directly in the registered hook callback
            // (not delegated to a private *Impl() method) so a static audit
            // of the registered handler can verify it holds without having
            // to follow call graphs. See HookLifecycleAuditTest (Pattern 11).
            // Keyed by the save, not the post: a second rename of the post
            // in this request must still leave a redirect from its slug.
            $saveKey = ABJ404_Solution_PostRef::saveKey($post_id, $post);
            if (isset(self::$processedPosts[$saveKey])) {
                $this->logger->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                    ": Already processed this save of post ID " . $post_id . " in this request (skipped).");
                return;
            }

            $this->save_postHandlerImpl($post_id, $post, $update);
        } catch (\Throwable $e) {
            // save_post fires on every post save site-wide (admin, REST,
            // import, other plugins' programmatic wp_insert_post() calls).
            // A transient failure resolving this plugin's services (the
            // VRMU incident: a class momentarily missing during a plugin
            // self-update racing a live request) must not crash the
            // save/request that triggered it.
            $this->logHandlerFailure('save_postHandler', $e);
        }
    }

    /**
     * @param int $post_id
     * @param \WP_Post $post
     * @param bool $update
     * @return void
     */
    private function save_postHandlerImpl($post_id, $post, $update): void {
        $abj404logging = $this->logger;

        // Request-level dedup is enforced by the caller, save_postHandler(),
        // before this method is ever invoked (the self::$processedPosts[$saveKey]
        // guard). Not re-checked here since this method is private and has
        // exactly one call site.

        // Defensive: WordPress hook may pass unexpected types at runtime.
        if (!is_object($post) || !property_exists($post, 'post_name')) {
            $abj404logging->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                ": Invalid post object or missing post_name property for post ID " . $post_id . ".");
            return;
        }

        if (!$update) {
            $abj404logging->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                ": Non-update skipped for post ID " . $post_id . ".");
            return;
        }

        // Automatic slug redirects follow the global setting.
        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions();
        $shouldCreate = @$options['auto_slugs'] == '1';

        if (!$shouldCreate) {
            $abj404logging->debugMessage(__CLASS__ . "/" . __FUNCTION__ . ": Auto slug redirects off " .
                "(skipped) (post ID " . $post_id . ").");
            return;
        }

        // Use post_status from $post object instead of database query
        /** @var string|false $postStatus */
        $postStatus = property_exists($post, 'post_status') ? $post->post_status : get_post_status($post_id);
        if (!in_array($postStatus, array('publish', 'published'))) {
            $abj404logging->debugMessage(__CLASS__ . "/" . __FUNCTION__ . ": Post status: " .
                $postStatus . " (skipped) (post ID " . $post_id . ").");
            return;
        }

        // get the old slug
        $oldURL = $this->getPermalinkFromCache($post_id);

        if ($oldURL === null || $oldURL === "") {
            $abj404logging->debugMessage("Couldn't find old slug for updated page. ID " .
                $post_id . ", old URL: " . $oldURL . ", post name: " . $post->post_name .
                ", update: " . $update);
            return;
        }

        $newURL = get_permalink($post);

        // Defensive: get_permalink may return WP_Error via filters in some environments.
        if (is_wp_error($newURL)) {
            $abj404logging->debugMessage("Could not get permalink for post (WP_Error). ID: " .
                $post_id . ", error: " . $newURL->get_error_message());
            return;
        }

        if ($newURL === false || $newURL === '') {
            $abj404logging->debugMessage("Could not get permalink for post (invalid return). ID: " .
                $post_id);
            return;
        }

        // Safely parse the old URL
        $oldURLParsed = parse_url($oldURL);
        if ($oldURLParsed === false) {
            $abj404logging->debugMessage("Could not parse old URL (malformed). ID: " .
                $post_id . ", URL: " . $oldURL);
            return;
        }

        if (!isset($oldURLParsed['path']) || $oldURLParsed['path'] === '') {
            $abj404logging->debugMessage("Old URL has no path component. ID: " .
                $post_id . ", URL: " . $oldURL);
            return;
        }

        $oldSlug = $oldURLParsed['path'];

        if ($oldURL == $newURL) {
            $abj404logging->debugMessage("Save post listener: Old and new URL are the same. (Ignored) " .
                "ID: " . $post_id . ", old URL: " . $oldURL . ", old slug: " . $oldSlug .
                ", new slug: " . $post->post_name . ", update: " . $update);

                return;
        }

        // Prepare the immutable spec before claiming the request guard. A
        // preparation failure must leave a later hook free to retry.
        $spec = ABJ404_Solution_RedirectSpec::fromArray(array(
            'fromURL' => $oldSlug,
            'status' => (string)ABJ404_STATUS_AUTO,
            'type' => (string)ABJ404_TYPE_POST,
            'finalDest' => (string)$post_id,
            'code' => $this->defaultRedirectCode($options),
            'disabled' => 0,
            'engine' => 'slug change',
        ));

        // Mark this save processed before creating redirect to prevent duplicates
        self::$processedPosts[ABJ404_Solution_PostRef::saveKey($post_id, $post)] = true;

        // create a redirect from the old to the new.
        $delivery = $this->setupRedirect($spec, ABJ404_Solution_PostRef::saveKey($post_id, $post));
        if ($delivery !== 'refused') {
            $abj404logging->infoMessage(($delivery === 'queued' ? 'Queued' : 'Added')
                . " automatic redirect after slug change from " . $oldURL . ' to ' . $newURL
                . " for post ID " . $post_id);
        }
    }

    /**
     * Fires when a published post is moved to trash.
     * Creates a redirect from the old permalink to the post's closest parent
     * (see ABJ404_Solution_RemovedPostParentResolver).
     *
     * @param string $new_status New post status.
     * @param string $old_status Old post status.
     * @param \WP_Post $post Post object.
     * @return void
     */
    function postStatusTransitionHandler($new_status, $old_status, $post) {
        try {
            $this->postStatusTransitionHandlerImpl($new_status, $old_status, $post);
        } catch (\Throwable $e) {
            // Same reasoning as save_postHandler(): this fires on every
            // post status change site-wide and must not crash the request
            // that triggered it.
            $this->logHandlerFailure('postStatusTransitionHandler', $e);
        }
    }

    /**
     * @param string $new_status
     * @param string $old_status
     * @param \WP_Post $post
     * @return void
     */
    private function postStatusTransitionHandlerImpl($new_status, $old_status, $post): void {
        // Only care about published posts being trashed.
        if ($old_status !== 'publish' || $new_status !== 'trash') {
            return;
        }

        if (!is_object($post) || !property_exists($post, 'ID')) {
            return;
        }

        $this->redirectRemovedPostToParent($post, (int)$post->ID, self::EVENT_POST_TRASHED);
    }

    /**
     * Fires just before a published post is permanently deleted, while its
     * terms and parent are still attached. Creates a redirect from the old
     * permalink to the post's closest parent.
     *
     * @param int $post_id Post ID.
     * @param \WP_Post $post Post object.
     * @return void
     */
    function beforeDeletePostHandler($post_id, $post) {
        try {
            $this->beforeDeletePostHandlerImpl($post_id, $post);
        } catch (\Throwable $e) {
            // Same reasoning as save_postHandler(): this fires on every
            // post deletion site-wide and must not crash the request that
            // triggered it.
            $this->logHandlerFailure('beforeDeletePostHandler', $e);
        }
    }

    /**
     * Record a failure one of this class's three registered hook callbacks
     * absorbed, at the severity the CAUSE deserves.
     *
     * The three callbacks are entry points for every post save, status change
     * and deletion on the site, so they also absorb the seconds-long window in
     * which WordPress is replacing this plugin's own files (production report
     * 266: `Class "ABJ404_Solution_TableReadinessGate" not found`, raised from
     * save_post during a wp-cron run that had booted 4.3.2 while 4.3.3 landed
     * on disk). Reporting that as an error emails the maintainer about a
     * hosting event that fixes itself on the next request; a genuine failure
     * in the redirect-creation path still reports as an error.
     *
     * @param string $callback Name of the hook callback that caught it.
     * @param \Throwable $e
     * @return void
     */
    private function logHandlerFailure($callback, \Throwable $e) {
        $message = $callback . ' failed: ' . get_class($e) . ': ' . $e->getMessage();
        if (function_exists('abj404_logCallbackFailure')) {
            abj404_logCallbackFailure($this->logger, $message, $e);
            return;
        }
        $this->logger->errorMessage($message, $e instanceof \Exception ? $e : null);
    }

    /**
     * @param int $post_id
     * @param \WP_Post $post
     * @return void
     */
    private function beforeDeletePostHandlerImpl($post_id, $post): void {
        if (!is_object($post) || !property_exists($post, 'post_status')) {
            return;
        }

        // Only published posts (not already-trashed posts being force-deleted).
        $postStatus = (string)$post->post_status;
        if (!in_array($postStatus, array('publish', 'published'), true)) {
            return;
        }

        $this->redirectRemovedPostToParent($post, (int)$post_id, self::EVENT_POST_DELETED);
    }

    /**
     * Redirect a trashed or deleted post's old path to its closest parent
     * (category, ancestor page, post type archive), falling back to the
     * homepage only when none exists. The engine column records the event
     * and the rule that picked the target, e.g. "post trashed: parent category".
     *
     * Owns every step the trash and delete hooks share once each has decided
     * the post qualifies: the auto_trash_redirect option, the per-request
     * dedup, and deriving the redirect source from the cached permalink. The
     * source path and the log URL are derived here rather than passed in, so
     * no caller can hand them over in the wrong order.
     *
     * @param object $post The post being removed; its terms and parent must still be attached.
     * @param int $postId
     * @param string $event self::EVENT_POST_TRASHED or self::EVENT_POST_DELETED.
     * @return void
     */
    private function redirectRemovedPostToParent($post, int $postId, string $event): void {
        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions();
        if (!isset($options['auto_trash_redirect']) || $options['auto_trash_redirect'] != '1') {
            return;
        }

        // Prevent duplicate processing within same request
        if (isset(self::$processedPosts[$postId])) {
            return;
        }

        $oldURL = $this->getPermalinkFromCache($postId);
        if ($oldURL === null || $oldURL === '') {
            return;
        }

        $oldURLParsed = parse_url($oldURL);
        if ($oldURLParsed === false || !isset($oldURLParsed['path']) || $oldURLParsed['path'] === '') {
            return;
        }

        self::$processedPosts[$postId] = true;

        try {
            $target = $this->getParentResolver()->resolve($post);
            $spec = ABJ404_Solution_RedirectSpec::fromArray(array(
                'fromURL' => $oldURLParsed['path'],
                'status' => (string)ABJ404_STATUS_AUTO,
                'type' => (string)$target['type'],
                'finalDest' => (string)$target['dest'],
                'code' => $this->defaultRedirectCode($options),
                'disabled' => 0,
                'engine' => $event . ': ' . $target['reason'],
            ));
        } catch (\Throwable $failure) {
            // setupRedirect owns cleanup only after delivery begins. Keep
            // target/spec preparation failures retryable in this request too.
            unset(self::$processedPosts[$postId]);
            throw $failure;
        }

        $delivery = $this->setupRedirect($spec, $postId);

        if ($delivery !== 'refused') {
            $this->logger->infoMessage(($delivery === 'queued' ? 'Queued' : 'Added')
                . " automatic redirect to " . $target['reason'] . " (" . $target['dest']
                . ") after " . $event . ". ID: " . $postId . ", old URL: " . $oldURL);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SlugChangeHandler::class);
}
