<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Which kinds of content a spelling match looked at besides posts and pages: categories, tags, both or neither.
 *
 * The same requested URL is matched under different scopes on different paths: the automatic redirect uses
 * the "auto" category and tag settings, the 404 page's suggestions use the "suggest" settings, and the admin
 * screen asks for both. A candidate list is only an answer for the scope it was computed under, so every
 * place that stores, remembers or publishes one carries its scope and only hands it to a reader asking for
 * the same scope. This class is the one place that turns the legacy '0'/'1' flags into that identity.
 */
final class ABJ404_Solution_SpellingMatchScope {

    /** @var bool */
    private $includeCategories;

    /** @var bool */
    private $includeTags;

    private function __construct(bool $includeCategories, bool $includeTags) {
        $this->includeCategories = $includeCategories;
        $this->includeTags = $includeTags;
    }

    /**
     * The scope for the legacy category and tag flags stored in the settings row. Only the string '1' (or the
     * integer 1 or true that casts to it) switches a kind on, which is how every site that stores these flags
     * has always read them.
     *
     * @param mixed $includeCats
     * @param mixed $includeTags
     */
    public static function fromFlags($includeCats, $includeTags): self {
        return new self(self::isOn($includeCats), self::isOn($includeTags));
    }

    public function includesCategories(): bool {
        return $this->includeCategories;
    }

    public function includesTags(): bool {
        return $this->includeTags;
    }

    /**
     * The stored form of this scope, for example "c1t0" for categories on and tags off. It is the value of the
     * spelling cache's match_scope column and the tag a request-scope copy carries, so it is part of the
     * persisted format: changing how it is built orphans every stored row.
     */
    public function key(): string {
        return 'c' . ($this->includeCategories ? '1' : '0') . 't' . ($this->includeTags ? '1' : '0');
    }

    public function equals(self $other): bool {
        return $this->key() === $other->key();
    }

    /** @param mixed $flag */
    private static function isOn($flag): bool {
        if (is_string($flag)) {
            return $flag === '1';
        }
        return is_int($flag) ? $flag === 1 : $flag === true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellingMatchScope::class);
}
