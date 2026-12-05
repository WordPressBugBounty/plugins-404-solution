<?php
/** Apply the uninstall order and keep decisions in the switched site. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use Closure;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Recovery;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\TransientState;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class SiteEraser
{
    private UninstallSection $config;
    private UninstallStore $store;
    private OwnedFiles $files;

    public function __construct(UninstallSection $config, UninstallStore $store)
    {
        $this->config = $config;
        $this->store = $store;
        $this->files = new OwnedFiles();
    }

    /** Clear volatile inventory and derived package state before reading the choice. */
    public function clearVolatile(): void
    {
        foreach ($this->config->cron as $hook) {
            $this->store->deleteCron($hook);
        }
        $transients = $this->store->transientNames($this->config->transients);
        $database = $this->config->database;
        if ($database !== null) {
            $tables = $this->store->tables($this->store->sitePrefix(), [
                'names' => [], 'prefixes' => $database->ownedTables, 'exclude' => $this->config->tables['exclude'],
            ]);
            $transients = array_merge($transients, TransientState::uninstallNames($database->stateKey, array_values($tables)));
            $repairPrefix = $database->stateKey . Recovery::REPAIR_PREFIX;
            $oldRepairs = $this->store->transientNames(['names' => [], 'prefixes' => [$repairPrefix], 'exclude' => []]);
            foreach ($oldRepairs as $name) {
                if (preg_match('~\A[a-f0-9]{64}\z~', substr($name, strlen($repairPrefix))) === 1) {
                    $transients[] = $name;
                }
            }
        }
        $this->store->deleteTransients(array_values(array_unique($transients)));
        $this->store->deleteOptions($this->config->volatileOptions);
    }

    /** An outside-service error is reported without blocking local cleanup. */
    public function prepare(SiteContext $site, UninstallReport $report): array
    {
        $this->clearVolatile();
        foreach ($this->config->steps['beforeSite'] as $index => $callback) {
            try {
                $callback(clone $site);
            } catch (Throwable $cause) {
                $report->recordFailure(Uninstall::failure('UNINSTALL_STEP_FAILED', "site.$site->siteId.beforeSite.$index", $cause));
            }
        }
        try {
            $choice = ($this->config->choice)(clone $site) ?? $this->config->categories;
            if (!is_array($choice) || array_diff_key($choice, $this->config->categories) !== []
                || array_diff_key($this->config->categories, $choice) !== []
                || count(array_filter($choice, 'is_bool')) !== count($choice)) {
                throw Uninstall::failure('UNINSTALL_CHOICE_INVALID', "site.$site->siteId.choice");
            }
            return ['categories' => $choice, 'failure' => null];
        } catch (Throwable $cause) {
            $failure = Uninstall::failure('UNINSTALL_CHOICE_INVALID', "site.$site->siteId.choice", $cause);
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
        $optionNames = $this->store->options($optionInventory);
        $last = $optionInventory['last'];
        $options = $this->select(
            array_diff($optionNames, $last), $optionInventory['categoryOf'], $optionInventory['category'], $choice, $kept
        );
        $tables = $this->store->tables($this->store->sitePrefix(), $this->config->tables);
        $suffixes = $this->select(
            array_keys($tables), $this->config->tables['categoryOf'], $this->config->defaultCategory(), $choice, $kept
        );
        $posts = $this->eligible($this->store->posts($this->config->posts), $this->config->posts['category'], $choice, $kept);
        $metaCategory = $this->config->userMeta['category'];
        $meta = $this->eligible($this->store->userMeta($this->config->userMeta['keys']), $metaCategory, $choice, $kept);
        $uploads = $this->uploads($site, $choice, $kept);
        $log = $this->config->log === null ? null : $this->files->log($this->config->log, $this->config->historicalLogName);

        // A log folder can live inside the uploads root. Remove it before the upload action finishes that root.
        $this->files->erase($log);
        if ($uploads !== null) {
            $uploads();
        }
        $this->store->deletePosts($posts, $this->config->posts);
        if ($sharedMetaAllowed) {
            $this->store->deleteUserMeta($meta);
        }
        $this->store->deleteTables(array_intersect_key($tables, array_fill_keys($suffixes, true)));
        $this->store->deleteOptions($options);
        if ($kept === [] && ($sharedMetaAllowed || $meta === [])) {
            $retryKeysKept = [];
            $retryKeys = $this->select(
                array_intersect($last, $optionNames), $optionInventory['categoryOf'], $optionInventory['category'], $choice, $retryKeysKept
            );
            $this->store->deleteOptions($retryKeys);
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
                $failure = Uninstall::failure('UNINSTALL_STEP_FAILED', "network.$site->networkId.step.$index", $cause);
                throw $failure;
            }
        }
        $networkId = $site->networkId === 0 ? null : $site->networkId;
        $inventory = $this->config->network;
        $options = $this->store->options($inventory, $networkId);
        $this->store->deleteOptions(array_diff($options, $inventory['last']), $networkId);
        $this->store->deleteOptions(array_intersect($inventory['last'], $options), $networkId);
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
            $plan = $this->store->call('files.preflight', fn (): ?array => $this->files->uploads($config, $site));
            $action = $plan === null ? null : fn () => $this->files->erase($plan);
        } else {
            $prepared = $this->checkedFileStep('files.prepare', static fn () => $prepare(clone $site));
            if ($prepared !== null && !($prepared instanceof Closure)) {
                throw Uninstall::failure('UNINSTALL_FILE_REFUSED', 'files.prepare');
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
            return $this->store->call($key, $step);
        } catch (Throwable $cause) {
            $failure = Uninstall::failure('UNINSTALL_FILE_REFUSED', $key, $cause);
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
