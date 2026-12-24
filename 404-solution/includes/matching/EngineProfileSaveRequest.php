<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Typed value object for the `wp_ajax_abj404_engine_profiles_save` request
 * payload (the $_POST that drives Ajax_EngineProfiles::handleSave).
 *
 * Boundary normalizer (task: type-pressure at module boundaries).
 *
 * The handler used to inline its own shape probing:
 *
 *   $id         = isset($_POST['id'])          ? absint($_POST['id'])                                    : 0;
 *   $name       = isset($_POST['name'])        ? sanitize_text_field(wp_unslash((string)$_POST['name'])) : '';
 *   $urlPattern = isset($_POST['url_pattern']) ? wp_unslash((string)$_POST['url_pattern'])               : '';
 *   $isRegex    = isset($_POST['is_regex'])    ? (int)(bool)$_POST['is_regex']                           : 0;
 *   $engines    = isset($_POST['enabled_engines']) ? wp_unslash((string)$_POST['enabled_engines'])       : '[]';
 *   $priority   = isset($_POST['priority'])    ? (int)$_POST['priority']                                 : 0;
 *   $status     = isset($_POST['status'])      ? (int)(bool)$_POST['status']                             : 1;
 *
 * Six fields, six casts, two sanitisers, all inline. The normalizer pulls
 * the contract into one place so:
 *
 *   - field rules cannot drift between the handler and any future caller
 *     (e.g. a WP-CLI command that wants to reuse the save path);
 *   - malformed-input tests live at the VO, not scattered through the
 *     handler's success path;
 *   - PHPStan sees a typed `getName(): string` etc. at the call sites,
 *     not `mixed` from $_POST.
 *
 * Schema (after normalization):
 *
 *   - id              : int >= 0     (0 means "insert new", any positive int means "update")
 *   - name            : string       (sanitize_text_field; '' when absent or non-scalar)
 *   - urlPattern      : string       (wp_unslash; raw payload, regex tested upstream)
 *   - isRegex         : int          (0 or 1; non-scalar treated as 0)
 *   - enabledEngines  : string       (JSON wire string; '[]' when absent / non-scalar)
 *   - priority        : int          (0 when absent or non-numeric)
 *   - status          : int          (0 or 1; default 1 = enabled)
 *
 * Construct via `fromRequest()`, which reads the POST fields from the nonce-verified POST source the security gate
 * returns (Forethought\WpPluginShared\Input\RequestSource), the one place request input is unslashed and sanitized.
 * The URL pattern and the engine list are read with literal(): a regex pattern keeps its `<` and every other byte.
 */
final class ABJ404_Solution_EngineProfileSaveRequest {

    /** @var int */
    private $id;

    /** @var string */
    private $name;

    /** @var string */
    private $urlPattern;

    /** @var int */
    private $isRegex;

    /** @var string */
    private $enabledEngines;

    /** @var int */
    private $priority;

    /** @var int */
    private $status;

    private function __construct(
        int $id,
        string $name,
        string $urlPattern,
        int $isRegex,
        string $enabledEngines,
        int $priority,
        int $status
    ) {
        $this->id = $id;
        $this->name = $name;
        $this->urlPattern = $urlPattern;
        $this->isRegex = $isRegex;
        $this->enabledEngines = $enabledEngines;
        $this->priority = $priority;
        $this->status = $status;
    }

    /**
     * Read the verified POST request into a typed VO through the shared request reader. Always returns a
     * VO; missing or malformed fields are filled with their documented defaults so callers can rely on
     * the typed accessors without further null checks.
     *
     * Validation of business rules (name non-empty, regex parses) is the caller's job: the VO is the
     * type boundary, not the policy boundary.
     */
    public static function fromRequest(RequestSource $post): self {
        $id             = abs($post->int('id') ?? 0);
        $name           = $post->line('name') ?? '';
        $urlPattern     = $post->literal('url_pattern') ?? '';
        $isRegex        = ($post->flag('is_regex') ?? false) ? 1 : 0;
        $engines        = $post->literal('enabled_engines') ?? '';
        $enabledEngines = $engines === '' ? '[]' : $engines;
        $priority       = $post->int('priority') ?? 0;
        $status         = ($post->flag('status') ?? true) ? 1 : 0;

        return new self($id, $name, $urlPattern, $isRegex, $enabledEngines, $priority, $status);
    }

    public function getId(): int {
        return $this->id;
    }

    public function getName(): string {
        return $this->name;
    }

    public function getUrlPattern(): string {
        return $this->urlPattern;
    }

    public function isRegex(): bool {
        return $this->isRegex === 1;
    }

    public function getIsRegexInt(): int {
        return $this->isRegex;
    }

    public function getEnabledEnginesJson(): string {
        return $this->enabledEngines;
    }

    public function getPriority(): int {
        return $this->priority;
    }

    public function getStatusInt(): int {
        return $this->status;
    }

    /**
     * True iff the required business fields are populated. The handler
     * uses this to decide whether to early-return with a 400.
     */
    public function hasRequiredFields(): bool {
        return trim($this->name) !== '' && trim($this->urlPattern) !== '';
    }

    /**
     * The exact payload shape `EngineProfileResolver::saveProfile()`
     * expects. The VO is the single source of truth for the wire format
     * between the handler and the persistence layer.
     *
     * @return array{id: int, name: string, url_pattern: string, is_regex: int, enabled_engines: string, priority: int, status: int}
     */
    public function toResolverPayload(): array {
        return array(
            'id'              => $this->id,
            'name'            => $this->name,
            'url_pattern'     => $this->urlPattern,
            'is_regex'        => $this->isRegex,
            'enabled_engines' => $this->enabledEngines,
            'priority'        => $this->priority,
            'status'          => $this->status,
        );
    }

    /**
     * Upgrade-only: 4.4.2's engine profile handler, still in memory during an update, passes $_POST after it has
     * verified its nonce; the same fields are read here through the sanitizing reader. Delete with 4.4.2 update support.
     *
     * @param array<mixed, mixed> $post Unused: the request itself is read.
     */
    public static function fromPost(array $post): self {
        check_ajax_referer('abj404_engine_profiles_nonce', 'nonce');
        return self::fromRequest(\ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput::post());
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_EngineProfileSaveRequest::class);
}
