<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: exercised through real AJAX hook dispatch in tests/OptionPersistenceTracerTest.php, tests/AjaxHookCallbackAttributionTest.php, and tests/TableRendererPreludeTracerTest.php; overlapping scopes are pinned directly in tests/HookCallbackInstrumenterOverlapTest.php
/**
 * Reversible WP_Hook callback instrumentation that preserves signatures.
 *
 * Ordinary callbacks can be replaced by a variadic wrapper. A callback with a
 * reference parameter or reference return cannot: changing that signature can
 * change caller-visible behavior. Those callbacks remain registered exactly as
 * supplied, with a value-preserving marker immediately before their WP_Hook
 * entry. Their end records are written only when the owning tracer scope
 * completes successfully. This avoids adding a post-callback filter step,
 * which could overwrite a callback's by-reference mutation.
 *
 * Registry mutation is lifecycle-traced here; callers own callback records.
 *
 * @phpstan-type CallbackIdentity array{callback: string, source: string, has_reference: bool}
 * The registration shapes are defined by the class that stores them, so a
 * change to what a registration carries cannot leave the two files disagreeing.
 *
 * @phpstan-import-type WrapperRegistration from ABJ404_Solution_HookInstrumentationRegistry
 * @phpstan-import-type MarkerRegistration from ABJ404_Solution_HookInstrumentationRegistry
 * @phpstan-import-type Registration from ABJ404_Solution_HookInstrumentationRegistry
 * @phpstan-type LifecycleToken array{operation_id: string, phase: string, component: string, hook: string, priority: int|null, callback_ordinal: int}
 * @phpstan-type InstrumentationCounts array{callbacks_wrapped: int, callbacks_marked: int, callbacks_unavailable: int, registry_status: string, registry_reason: string}
 * @template TToken
 */
final class ABJ404_Solution_HookCallbackInstrumenter {

    /** @var callable(string, string, int, CallbackIdentity, int): TToken */
    private $start;

    /** @var callable(TToken): void */
    private $end;

    /** @var array<int, TToken> */
    private $pendingTokens = array();

    /** @var ABJ404_Solution_HookInstrumentationRegistry */
    private $registry;

    /** @var ABJ404_Solution_HookRegistryInspectionLedger */
    private $inspections;

    /** @var ABJ404_Solution_HookInstrumentationLifecycleTracer */
    private $lifecycleTracer;

    /**
     * Counts completed restore() calls. A wrapper records only while the
     * generation it was built in is still current: two instrumenters can hold
     * one hook at once, and when the inner one wraps the outer one's wrapper
     * the outer restore() cannot put the original back (the entry is no longer
     * its own). The wrapper then outlives its scope inside the inner one's
     * restored "original", and must stop recording rather than journal calls
     * made by later code, shutdown callbacks included.
     *
     * @var int
     */
    private $generation = 0;

    /**
     * @param callable(string, string, int, CallbackIdentity, int): TToken $start
     * @param callable(TToken): void $end
     */
    public function __construct(
        callable $start,
        callable $end,
        ABJ404_Solution_HookInstrumentationLifecycleTracer $lifecycleTracer
    ) {
        $this->start = $start;
        $this->end = $end;
        $this->lifecycleTracer = $lifecycleTracer;
        $this->registry = new ABJ404_Solution_HookInstrumentationRegistry();
        $this->inspections = new ABJ404_Solution_HookRegistryInspectionLedger();
    }

    /**
     * Ensure every callable entry currently registered on one hook is
     * instrumented, and report what this call added.
     *
     * Idempotent for a given registry shape: an `all` observer calls this once
     * per hook FIRING, and a scope's hooks fire tens of thousands of times, so a
     * hook whose registry has not changed since its last inspection is answered
     * from ABJ404_Solution_HookRegistryInspectionLedger without a walk. The
     * counts are of what this call newly instrumented, which is why the
     * unchanged answer is zeros rather than the earlier call's totals.
     *
     * @return InstrumentationCounts registry_status is 'unchanged' when the
     *   registry was already instrumented and has not changed since.
     */
    public function instrument(string $hookName): array {
        $counts = array(
            'callbacks_wrapped' => 0,
            'callbacks_marked' => 0,
            'callbacks_unavailable' => 0,
            'registry_status' => 'ready',
            'registry_reason' => '',
        );
        if (!$this->inspections->needsInspection($hookName)) {
            $counts['registry_status'] = 'unchanged';
            return $counts;
        }
        $this->inspectRegistry($hookName, $counts);
        $this->inspections->recordInspected($hookName);
        return $counts;
    }

    /**
     * Walk one hook's live registry and instrument what is not instrumented yet.
     *
     * Registry lookup is owned here so the lifecycle start is durable before
     * the first global or hook-object access.
     *
     * @param InstrumentationCounts $counts
     */
    private function inspectRegistry(string $hookName, array &$counts): void {
        $lifecycleToken = $this->lifecycleTracer->begin('install', $hookName);
        $filters = $GLOBALS['wp_filter'] ?? null;
        if (!is_array($filters)) {
            $counts['registry_status'] = 'unavailable';
            $counts['registry_reason'] = 'hook_registry_unavailable';
            $this->lifecycleTracer->complete(
                $lifecycleToken,
                'unavailable',
                'hook_registry_unavailable'
            );
            return;
        }
        if (!array_key_exists($hookName, $filters)) {
            $counts['registry_status'] = 'absent';
            $this->lifecycleTracer->complete($lifecycleToken, 'absent', 'hook_not_registered');
            return;
        }
        $hookObject = $filters[$hookName];
        if (!$hookObject instanceof ArrayAccess || !$hookObject instanceof Traversable) {
            $counts['callbacks_unavailable']++;
            $counts['registry_status'] = 'malformed';
            $counts['registry_reason'] = 'hook_object_unavailable';
            $this->lifecycleTracer->complete(
                $lifecycleToken,
                'malformed',
                'hook_object_unavailable'
            );
            return;
        }

        /** @var ArrayAccess<array-key, mixed>&Traversable<array-key, mixed> $hookObject */
        $this->discardStaleRegistrations($hookName, $hookObject, $lifecycleToken);
        foreach ($hookObject as $priority => $entries) {
            $lifecycleToken = $this->lifecycleTracer->advance(
                $lifecycleToken,
                (int)$priority,
                0
            );
            if (!is_array($entries)) {
                $counts['callbacks_unavailable']++;
                continue;
            }
            $instrumented = $this->instrumentPriority(
                $hookName,
                $priority,
                $entries,
                $counts,
                $lifecycleToken
            );
            $lifecycleToken = $this->lifecycleTracer->advance(
                $lifecycleToken,
                (int)$priority,
                count($entries)
            );
            $hookObject[$priority] = $instrumented;
        }
        $this->lifecycleTracer->complete($lifecycleToken);
    }

    /**
     * @param ArrayAccess<mixed, mixed>&Traversable<mixed, mixed> $hookObject
     * @param LifecycleToken $lifecycleToken
     */
    private function discardStaleRegistrations(
        string $hookName,
        object $hookObject,
        array &$lifecycleToken
    ): void {
        foreach ($this->registry->forHook($hookName) as $key => $registration) {
            $lifecycleToken = $this->lifecycleTracer->advance(
                $lifecycleToken,
                (int)$registration['priority'],
                $registration['ordinal']
            );
            $entries = isset($hookObject[$registration['priority']])
                ? $hookObject[$registration['priority']]
                : null;
            if (!is_array($entries)) {
                $this->registry->forget($key);
                continue;
            }
            if (ABJ404_Solution_HookInstrumentationRegistry::isInstalled(
                $registration,
                $entries[$registration['id']] ?? null,
                $entries
            )) {
                continue;
            }
            if ($registration['mode'] === 'marker') {
                $this->removeMarker($entries, $registration);
                $hookObject[$registration['priority']] = $entries;
            }
            $this->registry->forget($key);
        }
    }

    /**
     * Restore wrappers and remove markers without overwriting foreign changes.
     */
    public function restore(bool $scopeCompleted = true): void {
        // Wrappers that cannot be taken out of the registry (see $generation)
        // become pass-throughs from this moment on.
        $this->generation++;
        foreach ($this->registry->all() as $registration) {
            $lifecycleToken = $this->lifecycleTracer->begin('restore', $registration['hook']);
            $lifecycleToken = $this->lifecycleTracer->advance(
                $lifecycleToken,
                (int)$registration['priority'],
                $registration['ordinal']
            );
            $filters = $GLOBALS['wp_filter'] ?? null;
            if (!is_array($filters)) {
                $this->lifecycleTracer->complete(
                    $lifecycleToken,
                    'unavailable',
                    'hook_registry_unavailable'
                );
                continue;
            }
            $hookObject = $filters[$registration['hook']] ?? null;
            if (!$hookObject instanceof ArrayAccess
                    || !isset($hookObject[$registration['priority']])) {
                $this->lifecycleTracer->complete(
                    $lifecycleToken,
                    'absent',
                    'hook_or_priority_absent'
                );
                continue;
            }
            $entries = $hookObject[$registration['priority']];
            if (!is_array($entries)) {
                $this->lifecycleTracer->complete(
                    $lifecycleToken,
                    'malformed',
                    'priority_entries_unavailable'
                );
                continue;
            }
            if ($registration['mode'] === 'wrapper') {
                $this->restoreWrapper($entries, $registration);
            } else {
                $this->removeMarker($entries, $registration);
            }
            $hookObject[$registration['priority']] = $entries;
            $this->lifecycleTracer->complete($lifecycleToken);
        }
        $this->registry->clear();
        $this->inspections->clear();
        $tokens = $this->pendingTokens;
        $this->pendingTokens = array();
        if ($scopeCompleted) {
            foreach ($tokens as $token) {
                call_user_func($this->end, $token);
            }
        }
    }

    /**
     * @param array-key $priority
     * @param array<array-key, mixed> $entries
     * @param InstrumentationCounts $counts
     * @param LifecycleToken $lifecycleToken
     * @return array<array-key, mixed>
     */
    private function instrumentPriority(
        string $hookName,
        $priority,
        array $entries,
        array &$counts,
        array &$lifecycleToken
    ): array {
        $result = array();
        $callbackOrdinal = 0;
        foreach ($entries as $id => $entry) {
            $callbackOrdinal++;
            $lifecycleToken = $this->lifecycleTracer->advance(
                $lifecycleToken,
                (int)$priority,
                $callbackOrdinal
            );
            $callback = is_array($entry) ? ($entry['function'] ?? null) : null;
            if ($this->registry->ownsCallback($callback)) {
                $result[$id] = $entry;
                continue;
            }
            $registration = $this->registry->get(
                ABJ404_Solution_HookInstrumentationRegistration::key($hookName, $priority, (string)$id)
            );
            if ($registration !== null
                && ABJ404_Solution_HookInstrumentationRegistry::isInstalled($registration, $entry, $entries)) {
                $result[$id] = $entry;
                continue;
            }
            if (!is_array($entry) || !is_callable($callback)) {
                $result[$id] = $entry;
                $counts['callbacks_unavailable']++;
                continue;
            }
            $observer = ABJ404_Solution_GuardedCallback::unwrap($callback);
            if (is_array($observer) && ($observer[0] ?? null) instanceof ABJ404_Solution_DiagnosticInternalHookObserver) {
                $result[$id] = $entry;
                continue;
            }
            // A WP_Hook entry is keyed 'function' and 'accepted_args'.
            $fields = array_filter($entry, 'is_string', ARRAY_FILTER_USE_KEY);
            $identity = ABJ404_Solution_HookCallbackIdentity::describe($callback);
            if ($identity['has_reference']) {
                $this->addMarkedEntry(
                    $result,
                    $entries,
                    $hookName,
                    $priority,
                    (string)$id,
                    $fields,
                    $callback,
                    $identity,
                    $callbackOrdinal
                );
                $counts['callbacks_marked']++;
                continue;
            }
            $result[$id] = $this->wrappedEntry(
                $hookName,
                $priority,
                (string)$id,
                $fields,
                $callback,
                $identity,
                $callbackOrdinal
            );
            $counts['callbacks_wrapped']++;
        }
        return $result;
    }

    /**
     * @param array-key $priority
     * @param array<string, mixed> $entry
     * @param callable $callback
     * @param CallbackIdentity $identity
     * @return array<string, mixed>
     */
    private function wrappedEntry(
        string $hook,
        $priority,
        string $id,
        array $entry,
        callable $callback,
        array $identity,
        int $ordinal
    ): array {
        $generation = $this->generation;
        $wrapper = function (...$args) use ($hook, $priority, $callback, $identity, $ordinal, $generation) {
            if ($generation !== $this->generation) {
                return call_user_func_array($callback, $args);
            }
            $actualHook = self::actualHook($hook, $args);
            $token = call_user_func($this->start, $hook, $actualHook, (int)$priority, $identity, $ordinal);
            $result = call_user_func_array($callback, $args);
            call_user_func($this->end, $token);
            return $result;
        };
        $entry['function'] = $wrapper;
        $key = ABJ404_Solution_HookInstrumentationRegistration::key($hook, $priority, $id);
        $this->registry->add($key, array(
            'mode' => 'wrapper',
            'hook' => $hook,
            'priority' => $priority,
            'ordinal' => $ordinal,
            'id' => $id,
            'original' => $callback,
            'wrapper' => $wrapper,
        ));
        return $entry;
    }

    /**
     * @param array<array-key, mixed> $result
     * @param array<array-key, mixed> $existing
     * @param array-key $priority
     * @param array<string, mixed> $entry
     * @param callable $callback
     * @param CallbackIdentity $identity
     */
    private function addMarkedEntry(
        array &$result,
        array $existing,
        string $hook,
        $priority,
        string $id,
        array $entry,
        callable $callback,
        array $identity,
        int $ordinal
    ): void {
        $generation = $this->generation;
        $before = function ($value = null, ...$args) use (
            $hook,
            $priority,
            $identity, $ordinal,
            $generation
        ) {
            if ($generation !== $this->generation) {
                return $value;
            }
            $actualHook = self::actualHook($hook, array_merge(array($value), $args));
            $token = call_user_func($this->start, $hook, $actualHook, (int)$priority, $identity, $ordinal);
            if ($token !== null) {
                $this->pendingTokens[] = $token;
            }
            return $value;
        };
        $beforeId = ABJ404_Solution_HookInstrumentationRegistration::markerId(
            'before',
            $hook,
            $priority,
            $id,
            $existing,
            $result
        );
        $result[$beforeId] = array('function' => $before, 'accepted_args' => 1);
        $result[$id] = $entry;
        $key = ABJ404_Solution_HookInstrumentationRegistration::key($hook, $priority, $id);
        $this->registry->add($key, array(
            'mode' => 'marker',
            'hook' => $hook,
            'priority' => $priority,
            'ordinal' => $ordinal,
            'id' => $id,
            'original' => $callback,
            'before_id' => $beforeId,
            'before' => $before,
        ));
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param WrapperRegistration $registration
     */
    private function restoreWrapper(array &$entries, array $registration): void {
        $entry = $entries[$registration['id']] ?? null;
        if (is_array($entry) && ($entry['function'] ?? null) === $registration['wrapper']) {
            $entry['function'] = $registration['original'];
            $entries[$registration['id']] = $entry;
        }
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param MarkerRegistration $registration
     */
    private function removeMarker(array &$entries, array $registration): void {
        $id = $registration['before_id'];
        $entry = $entries[$id] ?? null;
        if (is_array($entry) && ($entry['function'] ?? null) === $registration['before']) {
            unset($entries[$id]);
        }
    }

    /**
     * @param array<int, mixed> $args
     */
    private static function actualHook(string $registeredHook, array $args): string {
        return $registeredHook === 'all' && is_string($args[0] ?? null)
            ? $args[0]
            : $registeredHook;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_HookCallbackInstrumenter::class);
}
