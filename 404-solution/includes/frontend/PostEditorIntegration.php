<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Post Editor Integration for 404 Solution
 *
 * Adds the post and term exclusion controls to the WordPress editors, and gives the REST API what the block editor
 * reads about the plugin (the exclusion field and the suggestions block's inserter text).
 */
class ABJ404_Solution_PostEditorIntegration {

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it. Mirrors the setInstance()
     * contract on DataAccess / PluginLogic (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    /**
     * Track post IDs already processed by saveExclusionMeta within the current request.
     * WordPress fires save_post multiple times per save; this prevents redundant
     * update_post_meta writes (Pattern 11).
     * @var array<int, bool>
     */
    private static $processedExclusionPosts = [];

    /**
     * Clear the per-request save-post dedup map. The map is naturally empty at
     * the start of every real WordPress request; this seam lets tests restore
     * that fresh-per-request state between cases (each test is a fresh
     * "request") without reaching into the private static via reflection.
     *
     * @return void
     */
    public static function resetProcessedExclusionPostsForTests() {
        self::$processedExclusionPosts = [];
    }

    /** @return self */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Initialize all editor integrations
     */
    /** @return void */
    public static function init() {
        $me = self::getInstance();

        // Classic Editor meta box
        ABJ404_Solution_GuardedHooks::addAction('add_meta_boxes', array($me, 'addMetaBox'));
        ABJ404_Solution_GuardedHooks::addAction('save_post', array($me, 'saveExclusionMeta'));

        // Gutenberg sidebar panel
        ABJ404_Solution_GuardedHooks::addAction('enqueue_block_editor_assets', array($me, 'enqueueGutenbergScript'));

        // Term meta for exclusion on category/tag edit screens
        ABJ404_Solution_GuardedHooks::addAction('init', array($me, 'registerTermMeta'));
    }

    // ==================== Classic Editor Meta Box ====================

    /**
     * Add the exclusion meta box to the Classic Editor only (not Gutenberg).
     * Gutenberg has its own exclusion integration via gutenberg-redirect.js.
     */
    /** @return void */
    public function addMetaBox() {
        $post_types = get_post_types(array('public' => true), 'names');

        foreach ($post_types as $post_type) {
            add_meta_box(
                'abj404_redirect_meta_box',
                __('404 Solution', '404-solution'),
                ABJ404_Solution_GuardedHooks::renderer(array($this, 'renderMetaBox'), 'meta box'),
                $post_type,
                'side',
                'default',
                array(
                    // Prevent this meta box from appearing in Gutenberg, which
                    // has its own exclusion control.
                    '__block_editor_compatible_meta_box' => false,
                    '__back_compat_meta_box' => true
                )
            );
        }
    }

    /**
     * Render the Classic Editor meta box content
     */
    /**
     * @param \WP_Post $post
     * @return void
     */
    public function renderMetaBox($post) {
        // Only show for published posts (new posts have no old URL to redirect from)
        if ($post->post_status !== 'publish') {
            ABJ404_Solution_TemplateOutput::emit($this->renderTemplate('postEditorUnavailableDescription.html', array(
                '{message}' => esc_html__('Exclusion options are available after the post is published.', '404-solution'),
            )));
            return;
        }

        $excludeMeta = get_post_meta($post->ID, '_abj404_exclude', true);

        wp_nonce_field('abj404_meta_box', 'abj404_meta_box_nonce');
        ABJ404_Solution_TemplateOutput::emit($this->renderTemplate('postEditorMetaBox.html', array(
            '{exclude_checked}'     => $excludeMeta === '1' ? 'checked="checked"' : '',
            '{exclude_label}'       => esc_html__('Exclude from 404 redirect suggestions', '404-solution'),
            '{exclude_description}' => esc_html__('When checked, this post will not be suggested as a redirect target for 404 errors.', '404-solution'),
        )));
    }

    // ==================== Gutenberg Integration ====================

    /**
     * Register post meta for Gutenberg REST API access
     */
    /** @return void */
    public static function registerPostMeta(): void {
        ABJ404_Solution_WordPressRequestHooks::registerExclusionMeta();
    }

    /**
     * Sanitize the exclusion meta value: only '1' is truthy, everything else becomes ''.
     *
     * @param mixed $value
     * @return string
     */
    public static function sanitizeExclusionMeta($value) {
        return ABJ404_Solution_WordPressRequestHooks::sanitizeExclusion($value);
    }

    /**
     * Enqueue Gutenberg sidebar script
     */
    /** @return void */
    public function enqueueGutenbergScript() {
        // Only load on post edit screens.
        // get_current_screen() lives in wp-admin/includes/screen.php; guard adjacent
        // because this hook may fire from contexts where wp-admin includes aren't loaded.
        if (!function_exists('get_current_screen')) {
            return;
        }
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post') {
            return;
        }

        // See the ABJ404_URL rationale in the asset enqueues elsewhere (i961).
        wp_enqueue_script(
            'abj404-gutenberg-redirect',
            ABJ404_URL . 'includes/js/gutenberg-redirect.js',
            array('wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n'),
            ABJ404_VERSION,
            true
        );

        // Pass the exclusion translations to JavaScript.
        wp_localize_script('abj404-gutenberg-redirect', 'abj404GutenbergRedirect', array(
            'i18n' => array(
                'excludeLabel' => __('Exclude from 404 redirect suggestions', '404-solution'),
                'excludeHelp' => __('When checked, this post will not be suggested as a redirect target for 404 errors.', '404-solution'),
            )
        ));
    }

    // ==================== Post Exclusion Save ====================

    /**
     * Save _abj404_exclude post meta on post save.
     *
     * @param int $post_id
     * @return void
     */
    public function saveExclusionMeta($post_id) {
        // Prevent duplicate processing within same request (WordPress fires save_post 2-4 times per save).
        if (isset(self::$processedExclusionPosts[$post_id])) {
            return;
        }
        $post = RequestInput::post();
        $nonce = $post->line('abj404_meta_box_nonce');
        if ($nonce === null) {
            return;
        }
        if (!wp_verify_nonce($nonce, 'abj404_meta_box')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $value = $post->line('abj404_exclude') === '1' ? '1' : '';
        update_post_meta($post_id, '_abj404_exclude', $value);
        self::$processedExclusionPosts[$post_id] = true;
    }

    // ==================== Term Meta Integration ====================

    /**
     * Register term meta and hook edit/save for all public taxonomies.
     *
     * @return void
     */
    public function registerTermMeta() {
        foreach (get_taxonomies(array('public' => true), 'names') as $taxonomy) {
            register_term_meta($taxonomy, '_abj404_exclude', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'default' => '',
                'sanitize_callback' => array(__CLASS__, 'sanitizeExclusionMeta'),
            ));
        }
        ABJ404_Solution_GuardedHooks::addAction('edited_term', array($this, 'savePublicTermExclusionMeta'), 10, 3);
        ABJ404_Solution_GuardedHooks::addAction('created_term', array($this, 'savePublicTermExclusionMeta'), 10, 3);
        ABJ404_Solution_GuardedHooks::addAction('load-term.php', array($this, 'watchTermEditFields'), 10, 0);
    }

    public function watchTermEditFields(): void {
        ABJ404_Solution_GuardedHooks::addAction('all', array($this, 'renderAtTermEditFields'));
    }

    /**
     * WordPress fires the taxonomy-specific hook inside the edit form. An `all` callback sees its original arguments.
     * @param mixed $term
     */
    public function renderAtTermEditFields(string $hookName, $term = null): void {
        if (!($term instanceof WP_Term) || $hookName !== $term->taxonomy . '_edit_form_fields'
                || !in_array($term->taxonomy, get_taxonomies(array('public' => true), 'names'), true)) {
            return;
        }
        $this->renderTermExclusionField($term, $term->taxonomy);
    }

    public function savePublicTermExclusionMeta(int $termId, int $termTaxonomyId, string $taxonomy): void {
        if (in_array($taxonomy, get_taxonomies(array('public' => true), 'names'), true)) {
            $this->saveTermExclusionMeta($termId);
        }
    }

    /**
     * Render the exclusion checkbox on the term edit form.
     *
     * @param \WP_Term $term
     * @param string $taxonomy
     * @return void
     */
    public function renderTermExclusionField($term, $taxonomy = '') {
        $value = get_term_meta($term->term_id, '_abj404_exclude', true);
        $checked = ($value === '1') ? 'checked="checked"' : '';
        wp_nonce_field('abj404_term_exclude', 'abj404_term_exclude_nonce');
        ABJ404_Solution_TemplateOutput::emit($this->renderTemplate('postEditorTermExclusionField.html', array(
            '{heading}'     => esc_html__('404 Solution', '404-solution'),
            '{checked}'     => $checked,
            '{label}'       => esc_html__('Exclude from 404 redirect suggestions', '404-solution'),
            '{description}' => esc_html__('When checked, this term will not be suggested as a redirect target for 404 errors.', '404-solution'),
        )));
    }

    /**
     * Save term exclusion meta on term create/edit.
     *
     * @param int $term_id
     * @return void
     */
    public function saveTermExclusionMeta($term_id) {
        $post = RequestInput::post();
        $nonce = $post->line('abj404_term_exclude_nonce');
        if ($nonce === null) {
            return;
        }
        if (!wp_verify_nonce($nonce, 'abj404_term_exclude')) {
            return;
        }

        $value = $post->line('abj404_exclude') === '1' ? '1' : '';
        update_term_meta($term_id, '_abj404_exclude', $value);
    }

    /**
     * The decision release 4.4.2's SlugChangeHandler (two arguments) and AutoRedirectSnapshotService (a third, the
     * one-shot override flag) asked this class for. Both are registered at boot in every request, and a request that
     * is not is_admin() (REST, WP-CLI, cron, XML-RPC) had not loaded 4.4.2's own copy of this class, so a post saved
     * by such a request after the plugin files were swapped autoloads this one and calls a method it no longer had:
     * "Call to undefined method", caught by the hook wrappers, and the save lost its automatic slug redirect and its
     * descendant snapshot. The per-post override is gone, so the answer is the one SlugChangeHandler and
     * AutoRedirectSnapshotService give themselves: the global auto_slugs setting. Nothing in the current code calls
     * this. Delete with 4.4.2 update support.
     *
     * @param int|string $post_id The post being saved (unused: there is no per-post decision any more).
     * @param array<string, mixed> $options Plugin options.
     * @param bool $releasedConsumeOverride 4.4.2's one-shot override flag (unused for the same reason).
     * @return bool Whether to create the automatic slug redirect.
     */
    public static function shouldCreateRedirect($post_id, $options, $releasedConsumeOverride = true) {
        return isset($options['auto_slugs']) && $options['auto_slugs'] == '1';
    }

    /**
     * @param string $templateName
     * @param array<string, string> $replacements
     * @return string
     */
    private function renderTemplate(string $templateName, array $replacements): string {
        $template = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/' . $templateName,
            false
        );
        // One pass (KD-596): a value is never re-scanned for the other tokens.
        return strtr($template, $replacements);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PostEditorIntegration::class);
}
