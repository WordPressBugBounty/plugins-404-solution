<?php
/** Validate and normalize the plugin's declarative uninstall inventory. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\LocksSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class UninstallSection
{
    private const NAMES = ['names' => [], 'prefixes' => [], 'exclude' => []];
    private const RESERVED_CATEGORIES = ['always', 'all', 'any'];
    private const SECTIONS = [
        'tables' => self::NAMES + ['categoryOf' => []],
        'options' => self::NAMES + ['categoryOf' => [], 'last' => []],
        'transients' => self::NAMES,
        'network' => self::NAMES + ['last' => []],
    ];

    /** The slug of the runtime configuration this inventory belongs to. */
    public string $slug;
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
    /** The plugin's locks section, so a standalone uninstall can build the plugin's lock object without booting the runtime. */
    public ?LocksSection $locks;

    /** Parse the inventory and other job sections without running their callbacks. */
    public function __construct(RuntimeConfig $runtime, ?CronSection $cron = null)
    {
        $config = $runtime->section('uninstall');
        if ($config === null) {
            throw InventoryRules::invalid('uninstall', 'Supply the uninstall inventory.');
        }
        InventoryRules::keys($config, array_merge(array_keys(self::SECTIONS),
            ['identity', 'categories', 'choice', 'cron', 'posts', 'userMeta', 'files', 'historicalLogName', 'steps']), 'uninstall');
        $this->slug = $runtime->slug();
        $this->identity = InventoryRules::identity($config['identity'] ?? null);
        $this->categories = self::categories($config['categories'] ?? null);
        $choice = $config['choice'] ?? null;
        if (!is_callable($choice)) {
            throw InventoryRules::invalid('uninstall.choice', 'Supply a callable that reads the site choice.');
        }
        $this->choice = $choice;
        $this->tablePrefix = $runtime->tablePrefixMode();
        foreach (self::SECTIONS as $key => $defaults) {
            if ($key === 'options') {
                $defaults['category'] = $this->defaultCategory();
            }
            $this->{$key} = $this->names(InventoryRules::section($config, $key, $defaults), $key);
        }
        $this->cron = InventoryRules::nameList(InventoryRules::optional($config, 'cron', []), 'uninstall.cron');
        $this->posts = $this->posts($config);
        $this->userMeta = $this->categorizedList($config, 'userMeta', 'keys');
        $this->files = $this->files($config);
        $this->historicalLogName = $config['historicalLogName'] ?? null;
        if ($this->historicalLogName !== null && !is_callable($this->historicalLogName)) {
            throw InventoryRules::invalid('uninstall.historicalLogName', 'Supply a callable that recognizes an owned log basename.');
        }
        $this->steps = InventoryRules::steps($config);
        $jobs = new JobInventory(
            $runtime, $cron ?? CronSection::fromRuntime($runtime), $this->cron, $this->tables, array_key_exists('prefixes', $config['tables'] ?? [])
        );
        $this->database = $jobs->database;
        $this->log = $jobs->log;
        $locks = $runtime->section('locks');
        $this->locks = $locks === null ? null : new LocksSection($locks);
        $this->packageOptions = $jobs->packageOptions;
        $this->volatileOptions = $jobs->volatileOptions;
        $this->cron = $jobs->cron;
        $this->transients['names'] = array_merge($this->transients['names'], $jobs->transientNames);
    }

    /** Require the same identities the pre-autoload registry check used. */
    public function checkIdentity(): void
    {
        if (!OtherCopies::matches($this->identity)) {
            throw InventoryRules::invalid('uninstall.identity', 'Match the main files, text domains and mode checked by OtherCopies::besides.');
        }
    }

    /** Return the default category for an item without a mapping. */
    public function defaultCategory(): string
    {
        return count($this->categories) === 1 ? (string) array_key_first($this->categories) : 'all';
    }

    /** @param mixed $value */
    private static function categories($value): array
    {
        if (!is_array($value) || $value === []) {
            throw InventoryRules::invalid('uninstall.categories', 'Supply category IDs and boolean erase defaults.');
        }
        foreach ($value as $category => $erase) {
            if (!is_string($category) || !InventoryRules::validName($category) || !is_bool($erase)
                || in_array($category, self::RESERVED_CATEGORIES, true)) {
                throw InventoryRules::invalid('uninstall.categories', 'Use category IDs other than always, all and any, with boolean defaults.');
            }
        }
        return $value;
    }

    private function names(array $section, string $key): array
    {
        $path = 'uninstall.' . $key;
        $pattern = $key === 'tables' ? '~\A[A-Za-z0-9_]+\z~' : null;
        $section['names'] = InventoryRules::nameList($section['names'], $path . '.names', $pattern);
        $section['prefixes'] = $key === 'tables'
            ? InventoryRules::nameList($section['prefixes'], $path . '.prefixes', InventoryRules::SWEEP_PREFIX_PATTERN)
            : InventoryRules::namespacePrefixes($section['prefixes'], $path . '.prefixes');
        $section['exclude'] = InventoryRules::nameList($section['exclude'], $path . '.exclude');
        if ($key === 'options') {
            $section['category'] = $this->category($section['category'], $path . '.category');
        }
        if (array_key_exists('last', $section)) {
            $section['last'] = InventoryRules::nameList($section['last'], $path . '.last');
        }
        if (array_key_exists('categoryOf', $section)) {
            if (!is_array($section['categoryOf'])) {
                throw InventoryRules::invalid(\esc_html($path . '.categoryOf'), 'Supply a map of names to categories.');
            }
            foreach ($section['categoryOf'] as $name => $category) {
                if (!is_string($name) || !InventoryRules::validName($name, $pattern)) {
                    throw InventoryRules::invalid(\esc_html($path . '.categoryOf'), 'Use valid stored names as map keys.');
                }
                $this->category($category, $path . '.categoryOf');
            }
        }
        return $section;
    }

    private function categorizedList(array $config, string $key, string $list, array $defaults = []): array
    {
        $section = InventoryRules::section($config, $key, [$list => [], 'category' => $this->defaultCategory()] + $defaults);
        $section[$list] = InventoryRules::nameList($section[$list], "uninstall.$key.$list");
        $section['category'] = $this->category($section['category'], "uninstall.$key.category");
        return $section;
    }

    private function posts(array $config): array
    {
        $section = $this->categorizedList($config, 'posts', 'types', ['meta' => []]);
        if (!is_array($section['meta'])) {
            throw InventoryRules::invalid('uninstall.posts.meta', 'Supply a map of nonempty meta keys to string values.');
        }
        foreach ($section['meta'] as $key => $value) {
            if (!InventoryRules::validName($key) || !is_string($value)) {
                throw InventoryRules::invalid('uninstall.posts.meta', 'Use nonempty meta keys and exact string values.');
            }
        }
        return $section;
    }

    private function files(array $config): ?array
    {
        if (!array_key_exists('files', $config)) {
            return null;
        }
        $section = InventoryRules::section($config, 'files', [
            'root' => null, 'list' => null, 'prepare' => null, 'category' => $this->defaultCategory(),
        ]);
        if ($section['prepare'] !== null) {
            if (!is_callable($section['prepare']) || $section['root'] !== null || $section['list'] !== null) {
                throw InventoryRules::invalid('uninstall.files.prepare', 'Supply a preparation callable in place of root and list.');
            }
        } elseif (!InventoryRules::validName($section['root'], '~\A[A-Za-z0-9][A-Za-z0-9_.-]*\z~')) {
            throw InventoryRules::invalid('uninstall.files.root', 'Supply one owned folder name within uploads.');
        }
        if ($section['list'] !== null && !is_callable($section['list'])) {
            throw InventoryRules::invalid('uninstall.files.list', 'Supply a callable returning relative file paths, or omit it.');
        }
        $section['category'] = $this->category($section['category'], 'uninstall.files.category');
        return $section;
    }

    /** @param mixed $value */
    private function category($value, string $path): string
    {
        if (!is_string($value) || (!array_key_exists($value, $this->categories) && !in_array($value, self::RESERVED_CATEGORIES, true))) {
            throw InventoryRules::invalid(\esc_html($path), 'Use a declared category, always, all or any.');
        }
        return $value;
    }
}
