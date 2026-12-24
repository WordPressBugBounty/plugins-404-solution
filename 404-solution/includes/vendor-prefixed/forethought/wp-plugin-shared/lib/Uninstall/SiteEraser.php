<?php
/** Apply the uninstall order and keep decisions in the switched site. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use Closure;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use Throwable;

/** @internal */
final class SiteEraser
{
    private UninstallSection $config;
    private Runner $runner;
    private StoredOptions $options;
    private OwnedTables $tables;
    private OwnedRecords $records;
    private VolatileState $volatile;
    private OwnedFiles $files;
    private Locks $locks;

    public function __construct(
        UninstallSection $config,
        Runner $runner,
        StoredOptions $options,
        OwnedTables $tables,
        OwnedRecords $records,
        VolatileState $volatile,
        Locks $locks
    ) {
        $this->config = $config;
        $this->runner = $runner;
        $this->options = $options;
        $this->tables = $tables;
        $this->records = $records;
        $this->volatile = $volatile;
        $this->locks = $locks;
        $this->files = new OwnedFiles();
    }

    /** An outside-service error is reported without blocking local cleanup. */
    public function prepare(SiteContext $site, UninstallReport $report): array
    {
        if (!$this->volatile->clear("site.$site->siteId", [$report, 'recordFailure'])) {
            return ['categories' => array_fill_keys(array_keys($this->config->categories), false), 'failure' => 'UNINSTALL_DELETE_FAILED'];
        }
        foreach ($this->config->steps['beforeSite'] as $index => $callback) {
            try {
                // The second argument is the plugin's own locks. A step that declares only the site ignores it.
                $callback(clone $site, $this->locks);
            } catch (Throwable $cause) {
                $report->recordFailure(UninstallFailure::of('UNINSTALL_STEP_FAILED', "site.$site->siteId.beforeSite.$index", $cause));
            }
        }
        try {
            $choice = ($this->config->choice)(clone $site) ?? $this->config->categories;
            if (!is_array($choice) || array_diff_key($choice, $this->config->categories) !== []
                || array_diff_key($this->config->categories, $choice) !== []
                || count(array_filter($choice, 'is_bool')) !== count($choice)) {
                throw UninstallFailure::of('UNINSTALL_CHOICE_INVALID', "site.$site->siteId.choice");
            }
            return ['categories' => $choice, 'failure' => null];
        } catch (Throwable $cause) {
            $failure = UninstallFailure::of('UNINSTALL_CHOICE_INVALID', "site.$site->siteId.choice", $cause);
            $report->recordFailure($failure);
            return ['categories' => array_fill_keys(array_keys($this->config->categories), false), 'failure' => $failure->getCode()];
        }
    }

    /** Whether this site's decision permits removing the install-wide user meta inventory. */
    public function permitsUserMeta(array $decision): bool
    {
        return $this->mayErase($this->config->userMeta['category'], $decision['categories']);
    }

    /** Preflight durable data, erase allowed items in order and finish with retry keys. */
    public function erase(SiteContext $site, array $decision, bool $sharedMetaAllowed): array
    {
        $choice = $decision['categories'];
        if ($decision['failure'] !== null) {
            return ['erased' => [], 'kept' => array_keys($choice), 'failure' => $decision['failure']];
        }
        $kept = [];
        $optionInventory = $this->config->options;
        $optionInventory['names'] = array_merge($optionInventory['names'], $this->config->packageOptions);
        $optionInventory['categoryOf'] = array_fill_keys($this->config->packageOptions, 'always') + $optionInventory['categoryOf'];
        $optionNames = $this->options->options($optionInventory);
        $last = $optionInventory['last'];
        $options = $this->select(
            array_diff($optionNames, $last), $optionInventory['categoryOf'], $optionInventory['category'], $choice, $kept
        );
        $tables = $this->tables->tables($this->tables->sitePrefix(), $this->config->tables);
        $suffixes = $this->select(
            array_keys($tables), $this->config->tables['categoryOf'], $this->config->defaultCategory(), $choice, $kept
        );
        $posts = $this->eligible($this->records->posts($this->config->posts), $this->config->posts['category'], $choice, $kept);
        $metaCategory = $this->config->userMeta['category'];
        $meta = $this->eligible($this->records->userMeta($this->config->userMeta['keys']), $metaCategory, $choice, $kept);
        $uploads = $this->uploads($site, $choice, $kept);
        $log = $this->config->log === null ? null : $this->files->log($this->config->log, $this->config->historicalLogName);

        // A log folder can live inside the uploads root. Remove it before the upload action finishes that root.
        $this->files->erase($log);
        if ($uploads !== null) {
            $uploads();
        }
        $this->records->deletePosts($posts, $this->config->posts);
        if ($sharedMetaAllowed) {
            $this->records->deleteUserMeta($meta);
        }
        $this->tables->deleteTables(array_intersect_key($tables, array_fill_keys($suffixes, true)));
        $this->options->deleteOptions($options);
        if ($kept === [] && ($sharedMetaAllowed || $meta === [])) {
            $retryKeysKept = [];
            $retryKeys = $this->select(
                array_intersect($last, $optionNames), $optionInventory['categoryOf'], $optionInventory['category'], $choice, $retryKeysKept
            );
            $this->options->deleteOptions($retryKeys);
        }
        return [
            'erased' => array_keys(array_filter($choice)),
            'kept' => array_keys($kept),
            'failure' => null,
        ];
    }

    /** Run network callbacks and erase only the explicit network inventory. */
    public function network(SiteContext $site): void
    {
        foreach ($this->config->steps['network'] as $index => $callback) {
            try {
                $callback(clone $site);
            } catch (Throwable $cause) {
                $failure = UninstallFailure::of('UNINSTALL_STEP_FAILED', "network.$site->networkId.step.$index", $cause);
                throw $failure;
            }
        }
        $networkId = $site->networkId === 0 ? null : $site->networkId;
        $inventory = $this->config->network;
        $options = $this->options->options($inventory, $networkId);
        $this->options->deleteOptions(array_diff($options, $inventory['last']), $networkId);
        $this->options->deleteOptions(array_intersect($inventory['last'], $options), $networkId);
    }

    /** Return the authorized upload action, counting read-only inventory on a valid keep. */
    private function uploads(SiteContext $site, array $choice, array &$kept): ?Closure
    {
        $config = $this->config->files;
        if ($config === null) {
            return null;
        }
        $prepare = $config['prepare'];
        if ($prepare === null) {
            $plan = $this->runner->call('files.preflight', fn (): ?array => $this->files->uploads($config, $site));
            $action = $plan === null ? null : fn () => $this->files->erase($plan);
        } else {
            $prepared = $this->checkedFileStep('files.prepare', static fn () => $prepare(clone $site));
            if ($prepared !== null && !($prepared instanceof Closure)) {
                throw UninstallFailure::of('UNINSTALL_FILE_REFUSED', 'files.prepare');
            }
            $action = $prepared === null ? null : fn () => $this->checkedFileStep('files.apply', $prepared);
        }
        $eligible = $this->eligible($action === null ? [] : [$action], $config['category'], $choice, $kept);
        return $eligible[0] ?? null;
    }

    /** @return mixed */
    private function checkedFileStep(string $key, callable $step)
    {
        try {
            return $this->runner->call($key, $step);
        } catch (Throwable $cause) {
            $failure = UninstallFailure::of('UNINSTALL_FILE_REFUSED', $key, $cause);
            throw $failure;
        }
    }

    private function select(array $names, array $categories, string $defaultCategory, array $choice, array &$kept): array
    {
        $eligible = [];
        foreach ($names as $name) {
            $category = $categories[$name] ?? $defaultCategory;
            if ($this->mayErase($category, $choice)) {
                $eligible[] = $name;
            } else {
                $this->keep($category, $choice, $kept);
            }
        }
        return $eligible;
    }

    private function eligible(array $items, string $category, array $choice, array &$kept): array
    {
        if ($items === [] || $this->mayErase($category, $choice)) {
            return $items;
        }
        $this->keep($category, $choice, $kept);
        return [];
    }

    private function mayErase(string $category, array $choice): bool
    {
        if ($category === 'any') {
            return in_array(true, $choice, true);
        }
        return $category === 'always' || ($category === 'all' ? !in_array(false, $choice, true) : $choice[$category]);
    }

    private function keep(string $category, array $choice, array &$kept): void
    {
        if ($category === 'all' || $category === 'any') {
            $kept += array_filter($choice, static fn (bool $erase): bool => !$erase);
        } else {
            $kept[$category] = true;
        }
    }
}
