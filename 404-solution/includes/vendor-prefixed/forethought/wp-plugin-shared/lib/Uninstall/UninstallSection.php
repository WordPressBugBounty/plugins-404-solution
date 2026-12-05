<?php
/** Validate and normalize the plugin's declarative uninstall inventory. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\SendingSection;

/** @internal */
final class UninstallSection
{
    private const NAMES = ['names' => [], 'prefixes' => [], 'exclude' => []];
    private const SWEEP_PREFIX_PATTERN = '~\A[A-Za-z0-9_]{5,}_\z~';
    private const RESERVED_CATEGORIES = ['always', 'all', 'any'];
    private const SECTIONS = [
        'tables' => self::NAMES + ['categoryOf' => []],
        'options' => self::NAMES + ['categoryOf' => [], 'last' => []],
        'transients' => self::NAMES,
        'network' => self::NAMES + ['last' => []],
    ];

    public array $identity;
    /** @var array<string, bool> */
    public array $categories;
    /** @var callable(SiteContext): ?array */
    public $choice;
    public string $tablePrefix;
    public array $tables;
    public array $options;
    public array $transients;
    public array $network;
    public array $cron;
    public array $posts;
    public array $userMeta;
    public ?array $files;
    /** @var (callable(string): bool)|null */
    public $historicalLogName;
    public array $steps;
    public array $packageOptions = [];
    public array $volatileOptions = [];
    public ?DatabaseSection $database;
    public ?LogSection $log;

    /** Parse the inventory and other job sections without running their callbacks. */
    public function __construct(RuntimeConfig $runtime, ?CronSection $cron = null)
    {
        $config = $runtime->section('uninstall');
        if ($config === null) {
            throw self::invalid('uninstall', 'Supply the uninstall inventory.');
        }
        self::keys($config, array_merge(array_keys(self::SECTIONS),
            ['identity', 'categories', 'choice', 'cron', 'posts', 'userMeta', 'files', 'historicalLogName', 'steps']), 'uninstall');
        $this->identity = self::identity($config['identity'] ?? null);
        $this->categories = self::categories($config['categories'] ?? null);
        $choice = $config['choice'] ?? null;
        if (!is_callable($choice)) {
            throw self::invalid('uninstall.choice', 'Supply a callable that reads the site choice.');
        }
        $this->choice = $choice;
        $this->tablePrefix = $runtime->tablePrefixMode();
        foreach (self::SECTIONS as $key => $defaults) {
            if ($key === 'options') {
                $defaults['category'] = $this->defaultCategory();
            }
            $this->{$key} = $this->names(self::section($config, $key, $defaults), $key);
        }
        $this->cron = self::nameList(self::optional($config, 'cron', []), 'uninstall.cron');
        $this->posts = $this->posts($config);
        $this->userMeta = $this->categorizedList($config, 'userMeta', 'keys');
        $this->files = $this->files($config);
        $this->historicalLogName = $config['historicalLogName'] ?? null;
        if ($this->historicalLogName !== null && !is_callable($this->historicalLogName)) {
            throw self::invalid('uninstall.historicalLogName', 'Supply a callable that recognizes an owned log basename.');
        }
        $this->steps = self::steps($config);
        $this->derive($runtime, array_key_exists('prefixes', $config['tables'] ?? []));
        $this->deriveCron($cron ?? CronSection::fromRuntime($runtime), $runtime->section('sending')['cronHook'] ?? null);
    }

    /** Require the same identities the pre-autoload registry check used. */
    public function checkIdentity(): void
    {
        if (!OtherCopies::matches($this->identity)) {
            throw self::invalid('uninstall.identity', 'Match the main files, text domains and mode checked by OtherCopies::besides.');
        }
    }

    /** Return the default category for an item without a mapping. */
    public function defaultCategory(): string
    {
        return count($this->categories) === 1 ? (string) array_key_first($this->categories) : 'all';
    }

    /** @param mixed $value */
    private static function identity($value): array
    {
        if (!is_array($value)) {
            throw self::invalid('uninstall.identity', 'Supply the current and retired plugin identities.');
        }
        self::keys($value, ['mainFiles', 'textDomains', 'match'], 'uninstall.identity');
        foreach (['mainFiles' => '~\A[A-Za-z0-9_.-]+\.php\z~', 'textDomains' => '~\A[A-Za-z0-9_-]+\z~'] as $key => $pattern) {
            $names = self::nameList($value[$key] ?? null, 'uninstall.identity.' . $key, $pattern);
            if ($names === []) {
                throw self::invalid(\esc_html('uninstall.identity.' . $key), 'Supply at least one identity.');
            }
            $value[$key] = $names;
        }
        $value += ['match' => 'both'];
        if (!in_array($value['match'], ['both', 'either'], true)) {
            throw self::invalid('uninstall.identity.match', 'Use both or either.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function categories($value): array
    {
        if (!is_array($value) || $value === []) {
            throw self::invalid('uninstall.categories', 'Supply category IDs and boolean erase defaults.');
        }
        foreach ($value as $category => $erase) {
            if (!is_string($category) || !self::validName($category) || !is_bool($erase)
                || in_array($category, self::RESERVED_CATEGORIES, true)) {
                throw self::invalid('uninstall.categories', 'Use category IDs other than always, all and any, with boolean defaults.');
            }
        }
        return $value;
    }

    private function names(array $section, string $key): array
    {
        $path = 'uninstall.' . $key;
        $pattern = $key === 'tables' ? '~\A[A-Za-z0-9_]+\z~' : null;
        $section['names'] = self::nameList($section['names'], $path . '.names', $pattern);
        $section['prefixes'] = $key === 'tables'
            ? self::nameList($section['prefixes'], $path . '.prefixes', self::SWEEP_PREFIX_PATTERN)
            : self::namespacePrefixes($section['prefixes'], $path . '.prefixes');
        $section['exclude'] = self::nameList($section['exclude'], $path . '.exclude');
        if ($key === 'options') {
            $section['category'] = $this->category($section['category'], $path . '.category');
        }
        if (array_key_exists('last', $section)) {
            $section['last'] = self::nameList($section['last'], $path . '.last');
        }
        if (array_key_exists('categoryOf', $section)) {
            if (!is_array($section['categoryOf'])) {
                throw self::invalid(\esc_html($path . '.categoryOf'), 'Supply a map of names to categories.');
            }
            foreach ($section['categoryOf'] as $name => $category) {
                if (!is_string($name) || !self::validName($name, $pattern)) {
                    throw self::invalid(\esc_html($path . '.categoryOf'), 'Use valid stored names as map keys.');
                }
                $this->category($category, $path . '.categoryOf');
            }
        }
        return $section;
    }

    /** @param mixed $value @return list<string> */
    private static function namespacePrefixes($value, string $path): array
    {
        $prefixes = self::nameList($value, $path);
        $roots = [];
        foreach ($prefixes as $prefix) {
            if (self::validName($prefix, self::SWEEP_PREFIX_PATTERN)) {
                $roots[$prefix] = substr($prefix, 0, -1);
            }
        }
        foreach ($prefixes as $prefix) {
            if (isset($roots[$prefix])) {
                continue;
            }
            if (self::validName($prefix, '~\A[A-Za-z0-9]+\z~')) {
                foreach ($roots as $root) {
                    if (strlen($prefix) > strlen($root) && strpos($prefix, $root) === 0) {
                        continue 2;
                    }
                }
            }
            throw self::invalid(\esc_html($path), 'Use a prefix ending in an underscore or an alphanumeric stem extending a declared root.');
        }
        return $prefixes;
    }

    private function categorizedList(array $config, string $key, string $list, array $defaults = []): array
    {
        $section = self::section($config, $key, [$list => [], 'category' => $this->defaultCategory()] + $defaults);
        $section[$list] = self::nameList($section[$list], "uninstall.$key.$list");
        $section['category'] = $this->category($section['category'], "uninstall.$key.category");
        return $section;
    }

    private function posts(array $config): array
    {
        $section = $this->categorizedList($config, 'posts', 'types', ['meta' => []]);
        if (!is_array($section['meta'])) {
            throw self::invalid('uninstall.posts.meta', 'Supply a map of nonempty meta keys to string values.');
        }
        foreach ($section['meta'] as $key => $value) {
            if (!self::validName($key) || !is_string($value)) {
                throw self::invalid('uninstall.posts.meta', 'Use nonempty meta keys and exact string values.');
            }
        }
        return $section;
    }

    private function files(array $config): ?array
    {
        if (!array_key_exists('files', $config)) {
            return null;
        }
        $section = self::section($config, 'files', [
            'root' => null, 'list' => null, 'prepare' => null, 'category' => $this->defaultCategory(),
        ]);
        if ($section['prepare'] !== null) {
            if (!is_callable($section['prepare']) || $section['root'] !== null || $section['list'] !== null) {
                throw self::invalid('uninstall.files.prepare', 'Supply a preparation callable in place of root and list.');
            }
        } elseif (!self::validName($section['root'], '~\A[A-Za-z0-9][A-Za-z0-9_.-]*\z~')) {
            throw self::invalid('uninstall.files.root', 'Supply one owned folder name within uploads.');
        }
        if ($section['list'] !== null && !is_callable($section['list'])) {
            throw self::invalid('uninstall.files.list', 'Supply a callable returning relative file paths, or omit it.');
        }
        $section['category'] = $this->category($section['category'], 'uninstall.files.category');
        return $section;
    }

    private static function steps(array $config): array
    {
        $section = self::section($config, 'steps', ['beforeSite' => [], 'network' => []]);
        foreach ($section as $name => $steps) {
            if (!is_array($steps) || array_values($steps) !== $steps) {
                throw self::invalid(\esc_html('uninstall.steps.' . $name), 'Supply a list of callables.');
            }
            foreach ($steps as $step) {
                if (!is_callable($step)) {
                    throw self::invalid(\esc_html('uninstall.steps.' . $name), 'Supply a list of callables.');
                }
            }
        }
        return $section;
    }

    private function derive(RuntimeConfig $runtime, bool $hasTablePrefixes): void
    {
        $database = $runtime->section('database');
        $this->database = $database === null ? null : new DatabaseSection($database, $runtime->tablePrefixMode());
        if ($this->database !== null && $hasTablePrefixes) {
            $owned = array_unique($this->database->ownedTables);
            $uninstall = $this->tables['prefixes'];
            sort($owned, SORT_STRING);
            sort($uninstall, SORT_STRING);
            if ($owned !== $uninstall) {
                throw new ConfigError('CONFIG_CONFLICT', 'uninstall.tables.prefixes', 'Uninstall and database table ownership differ.',
                    'Use the same prefix set in uninstall.tables.prefixes and database.ownedTables.');
            }
        }
        $log = $runtime->section('log');
        $this->log = $log === null ? null : LogSection::fromArray($log);
        $fallback = $this->log === null ? null : $this->log->fallbackOption();
        if ($fallback !== null) {
            $this->packageOptions[] = $fallback['name'];
        }
        $sending = $runtime->section('sending');
        if ($sending !== null) {
            $parsed = SendingSection::fromArray($sending);
            $this->packageOptions = array_merge($this->packageOptions, $parsed->optionNames());
            $this->cron = array_values(array_unique(array_merge($this->cron, [$parsed->cronHook])));
        }
    }

    private function deriveCron(?CronSection $cron, ?string $sendingHook): void
    {
        if ($cron === null) {
            return;
        }
        $hooks = array_column($cron->events, 'hook');
        if ($sendingHook !== null) {
            $hooks[] = $sendingHook;
        }
        $this->cron = array_values(array_unique(array_merge($this->cron, $hooks)));
        $this->transients['prefixes'][] = $cron->cooldownPrefix;
        $this->transients['names'] = array_merge($this->transients['names'], array_map([$cron, 'cooldownName'], $hooks));
        $this->volatileOptions = [$cron->stallOption, $cron->leasePrefix . $cron->leasePass, $cron->leasePrefix . $cron->leaseRearm];
    }

    /** @param mixed $value */
    private function category($value, string $path): string
    {
        if (!is_string($value) || (!array_key_exists($value, $this->categories) && !in_array($value, self::RESERVED_CATEGORIES, true))) {
            throw self::invalid(\esc_html($path), 'Use a declared category, always, all or any.');
        }
        return $value;
    }

    private static function section(array $config, string $name, array $defaults): array
    {
        $value = self::optional($config, $name, []);
        if (!is_array($value)) {
            throw self::invalid(\esc_html('uninstall.' . $name), 'Supply a configuration array.');
        }
        self::keys($value, array_keys($defaults), 'uninstall.' . $name);
        return $value + $defaults;
    }

    private static function keys(array $config, array $allowed, string $path): void
    {
        if (array_diff_key($config, array_fill_keys($allowed, true)) !== []) {
            throw self::invalid(\esc_html($path), 'Remove unrecognized configuration keys.');
        }
    }

    /** @param mixed $default @return mixed */
    private static function optional(array $config, string $key, $default)
    {
        return array_key_exists($key, $config) ? $config[$key] : $default;
    }

    /** @param mixed $value @return list<string> */
    private static function nameList($value, string $path, ?string $pattern = null): array
    {
        if (!is_array($value) || array_values($value) !== $value) {
            throw self::invalid(\esc_html($path), 'Supply a list of names.');
        }
        foreach ($value as $name) {
            if (!self::validName($name, $pattern)) {
                throw self::invalid(\esc_html($path), 'Use valid nonempty names. Sweep prefixes need at least six characters and a trailing underscore.');
            }
        }
        return array_values(array_unique($value));
    }

    /** @param mixed $value */
    private static function validName($value, ?string $pattern = null): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value && strpos($value, "\0") === false
            && ($pattern === null || preg_match($pattern, $value) === 1);
    }

    private static function invalid(string $path, string $hint): ConfigError
    {
        return new ConfigError('UNINSTALL_CONFIG_INVALID', \esc_html($path), 'Uninstall configuration is invalid.', \esc_html($hint));
    }
}
