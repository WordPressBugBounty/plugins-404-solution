<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../database/OptionRowCompareAndSwap.php';
require_once __DIR__ . '/SiteResourceLock.php';
require_once __DIR__ . '/../services/OptionCacheInvalidator.php';
require_once __DIR__ . '/Dest404PageFence.php';
require_once __DIR__ . '/NativeOptionSql.php';
require_once __DIR__ . '/SettingsWriteTarget.php';
require_once __DIR__ . '/SettingsValueAdmission.php';

/**
 * Performs the one settings-row write which must retain WordPress's native
 * option hooks while also making the row/lock/state check part of the SQL.
 *
 * This is deliberately specific to abj404_settings. OptionRowCompareAndSwap
 * remains the right primitive for bookkeeping rows, but replacing
 * update_option() for the settings row would silently remove native filters,
 * actions and cache semantics.
 */
final class ABJ404_Solution_SettingsOptionWriter {

    public const OPTION_NAME = 'abj404_settings';

    /** @var array<string,self> One active settings writer per site/request. */
    private static $activeWriters = array();

    private const PENDING = 'pending';
    private const ENTERED = 'entered';
    private const FILTERED = 'filtered';
    private const ADDING = 'adding';
    private const GUARDED = 'guarded';
    private const REFUSED = 'refused';

    /** @var string Native option-write phase; refusal is terminal for this write. */
    private $phase = self::PENDING;
    /** @var mixed */
    private $finalValue = null;
    /** @var array{status:string,value:string} */
    private $expected = array('status' => 'failed', 'value' => '');
    /** @var ABJ404_Solution_SiteResourceLock|null */
    private $lock;
    /** @var string */
    private $expectedLiteral = '';
    /** @var string */
    private $optionLiteral = '';
    /** @var string */
    private $activeKey = '';
    /** @var ABJ404_Solution_SettingsWriteTarget The site and connection captured when write() began. */
    private $target;
    /** @var string Stable code for why the last write() refused; empty when it did not. */
    private $refusal = '';
    /** @var string Which guard moved this write to REFUSED; read only in that phase. */
    private $guardRefusal = '';

    public function __construct() {
        $this->target = ABJ404_Solution_SettingsWriteTarget::unbound();
    }

    /**
     * @return array{status: 'found'|'absent'|'failed', value:string}
     */
    public static function readSnapshot(): array {
        $result = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::OPTION_NAME);
        if (!isset($result['status']) || !is_string($result['status'])) {
            return array('status' => 'failed', 'value' => '');
        }
        if ($result['status'] === 'found' && isset($result['value']) && is_string($result['value'])) {
            return array('status' => 'found', 'value' => $result['value']);
        }
        if ($result['status'] === 'absent') {
            return array('status' => 'absent', 'value' => '');
        }
        return array('status' => 'failed', 'value' => '');
    }

    /**
     * Why the last write() refused, as a stable code a log line can carry. A
     * refusal by the native guard also names the branch that refused, after
     * the colon: 'native-guard-refused-statement:update-shape'.
     *
     * @return string Empty when the last write() was confirmed (or none ran).
     */
    public function refusalReason(): string {
        return $this->refusal;
    }

    /**
     * Write the prepared settings value if the supplied raw snapshot and lock
     * still authorize it. The return value is false for every uncertain path;
     * refusalReason() names which one.
     *
     * @param array<string,mixed> $options
     * @param array{status:string,value:string} $expected
     */
    public function write(array $options, array $expected, ABJ404_Solution_SiteResourceLock $lock): bool {
        $this->refusal = '';
        $this->target = ABJ404_Solution_SettingsWriteTarget::capture();
        $this->activeKey = self::activeKey();
        if (isset(self::$activeWriters[$this->activeKey])) {
            self::$activeWriters[$this->activeKey]->abort('nested-writer');
            self::$activeWriters[$this->activeKey]->invalidateTargetCache();
            return $this->refuse('concurrent-writer');
        }
        self::$activeWriters[$this->activeKey] = $this;
        $this->phase = self::PENDING;
        $this->finalValue = null;
        $this->expected = array(
            'status' => isset($expected['status']) && is_string($expected['status'])
                ? $expected['status'] : 'failed',
            'value' => isset($expected['value']) && is_string($expected['value'])
                ? $expected['value'] : '',
        );
        $this->lock = $lock;

        try {
            $preflight = $this->preflightRefusal($lock);
            if ($preflight !== '') {
                return $this->refuse($preflight);
            }
            $targetWpdb = $this->target->wpdb();
            if ($targetWpdb === null) {
                return $this->refuse('no-database-handle');
            }

            $this->optionLiteral = ABJ404_Solution_NativeOptionSql::literal($targetWpdb, self::OPTION_NAME);
            $this->expectedLiteral = ABJ404_Solution_NativeOptionSql::literal($targetWpdb, $this->expected['value']);
            if ($this->optionLiteral === '' || ($this->expected['status'] === 'found' && $this->expectedLiteral === '')) {
                return $this->refuse('value-not-quotable');
            }

            $this->installFilters();
            try {
                // The direct raw read above is authoritative. Clearing the WP
                // option cache makes native update_option() obtain that same old
                // value before its filters run.
                ABJ404_Solution_OptionCacheInvalidator::site(self::OPTION_NAME);
                $result = update_option(self::OPTION_NAME, $options, false);
                // WordPress returns false for a failed/zero-row native query.
                // For true, the query filter witness below proves that this
                // writer actually guarded the intended native statement; a
                // post-hook query must not be mistaken for rows_affected.
                $this->refusal = $this->unconfirmedReason($result);
                $confirmed = $this->refusal === '';
            } catch (Throwable $e) {
                $this->abort('write-threw');
                abj404_logPhpFallback('settings-option-write',
                    'Native settings write aborted: ' . $e->getMessage());
                throw $e;
            } finally {
                $this->removeFilters();
            }
        } finally {
            if (isset(self::$activeWriters[$this->activeKey])
                && self::$activeWriters[$this->activeKey] === $this) {
                unset(self::$activeWriters[$this->activeKey]);
            }
        }

        if (!$confirmed) {
            $this->invalidateTargetCache();
            return false;
        }
        return true;
    }

    /**
     * @param string $code
     * @return bool Always false, so a refusal site reads `return $this->refuse(...)`.
     */
    private function refuse(string $code): bool {
        $this->refusal = $code;
        return false;
    }

    /**
     * The first reason the write may not start, in the order the checks run.
     *
     * @return string Empty when the write may proceed.
     */
    private function preflightRefusal(ABJ404_Solution_SiteResourceLock $lock): string {
        if (!$this->target->isCurrent()) {
            return 'target-changed';
        }
        if (ABJ404_Solution_SettingsWriteTarget::safeTable($this->target->optionsTable()) === '') {
            return 'options-table-unsafe';
        }
        if (!$lock->isForCurrentSite()) {
            return 'lock-for-other-site';
        }
        if (!$lock->isOwned()) {
            return 'lock-not-owned';
        }
        if (!$this->expectedIsUsable()) {
            return 'expected-snapshot-unusable';
        }
        if (!$this->expectedIsCurrent()) {
            return 'row-changed-since-read';
        }
        return '';
    }

    /** @return bool */
    private function expectedIsCurrent(): bool {
        $current = self::readSnapshot();
        return $current['status'] === $this->expected['status']
            && $current['value'] === $this->expected['value'];
    }

    private function expectedIsUsable(): bool {
        if ($this->expected['status'] === 'absent') {
            return $this->expected['value'] === '';
        }
        return $this->expected['status'] === 'found';
    }

    /**
     * Why the native write is not confirmed, or empty when it is.
     *
     * @param mixed $result update_option()'s return value.
     * @return string
     */
    private function unconfirmedReason($result): string {
        $lock = $this->lock;
        if ($this->phase === self::REFUSED) {
            return 'native-guard-refused-statement:' . $this->guardRefusal;
        }
        if (!in_array($this->phase, array(self::FILTERED, self::GUARDED), true)) {
            return 'native-write-not-reached';
        }
        if ($lock === null || !$this->target->isCurrent() || !$lock->isForCurrentSite() || !$lock->isOwned()) {
            return 'lock-or-target-lost-during-write';
        }
        $current = self::readSnapshot();
        if ($current['status'] !== 'found') {
            return 'row-missing-after-write';
        }
        $serialized = serialize($this->finalValue);
        if ($current['value'] !== $serialized) {
            return 'row-differs-after-write';
        }
        if ($result === true) {
            // update_option()/add_option() only return true after their native
            // query succeeds. The query witness proves our guard wrapped that
            // exact statement; do not inspect the mutable global row counter,
            // which native post-write hooks may overwrite.
            return $this->phase === self::GUARDED ? '' : 'guard-did-not-wrap-statement';
        }
        if ($result === false) {
            // The only accepted false is WordPress's genuine no-op: the
            // expected existing bytes already equal the final bytes.
            $isNoOp = $this->expected['status'] === 'found'
                && $this->expected['value'] === $serialized
                && $current['value'] === $this->expected['value'];
            return $isNoOp ? '' : 'guarded-update-matched-no-row';
        }
        return 'update-option-returned-non-bool';
    }

    /**
     * Mark the active writer so its outer native call fails closed. The first
     * cause is the one reported: whatever the guard sees afterwards is a
     * consequence of it.
     *
     * @param string $cause Stable code; never a settings value.
     */
    public function abort(string $cause = 'aborted'): void {
        if ($this->phase !== self::REFUSED) {
            $this->guardRefusal = $cause;
        }
        $this->phase = self::REFUSED;
    }

    private static function activeKey(): string {
        global $wpdb;
        $wpdbId = is_object($wpdb) ? spl_object_id($wpdb) : 0;
        return (string)$wpdbId . ':' . self::OPTION_NAME;
    }

    private function installFilters(): void {
        ABJ404_Solution_GuardedHooks::addSettingsWriteFences(
            array($this, 'enterOptionWrite'), array($this, 'captureGenericFinalOptionValue'),
            array($this, 'guardNativeQuery'), array($this, 'observeNativeAdd'));
    }

    private function removeFilters(): void {
        remove_filter(ABJ404_Solution_GuardedHooks::SETTINGS_WRITE_HOOK,
            array($this, 'enterOptionWrite'), -PHP_INT_MAX);
        remove_filter('pre_update_option', array($this, 'captureGenericFinalOptionValue'), PHP_INT_MAX);
        remove_filter('query', array($this, 'guardNativeQuery'), PHP_INT_MAX);
        remove_action('add_option', array($this, 'observeNativeAdd'), -PHP_INT_MAX);
    }

    /**
     * @param mixed $value
     * @param mixed $oldValue
     * @param mixed $option
     * @return mixed
     */
    public function enterOptionWrite($value, $oldValue, $option) {
        if ($this->phase === self::PENDING) {
            $this->phase = self::ENTERED;
            return $value;
        }
        $this->abort('reentrant-option-write');
        throw new RuntimeException('Re-entrant settings option update refused.');
    }

    /**
     * @param mixed $value
     * @param mixed $option
     * @param mixed $oldValue
     * @return mixed
     */
    public function captureGenericFinalOptionValue($value, $option, $oldValue) {
        if ($option === self::OPTION_NAME && $this->phase === self::ENTERED) {
            $this->finalValue = $value;
            $this->phase = self::FILTERED;
        }
        return $value;
    }

    /**
     * Native add_option() exposes this action after sanitization and before
     * its INSERT. It is the real re-entry boundary (there is no
     * pre_add_option_{name} filter in supported WordPress).
     *
     * @param mixed $option
     * @param mixed $value
     */
    public function observeNativeAdd($option, $value): void {
        if ($option !== self::OPTION_NAME) {
            return;
        }
        if ($this->phase === self::FILTERED && $this->expected['status'] === 'absent') {
            $this->finalValue = $value;
            $this->phase = self::ADDING;
            return;
        }
        $this->abort('reentrant-option-add');
        throw new RuntimeException('Re-entrant settings option add refused.');
    }

    /**
     * @param mixed $query
     * @return mixed
     */
    public function guardNativeQuery($query) {
        if (!is_string($query)) {
            return $query;
        }
        // Read-only SQL must remain transparent even while a native callback
        // temporarily visits another site. Only mutation statements can cross
        // this writer's authorization boundary.
        if (!preg_match('/^\s*(UPDATE|INSERT)\b/i', $query)) {
            return $query;
        }
        if (!$this->target->isCurrent()) {
            global $wpdb;
            $currentTable = is_object($wpdb) && isset($wpdb->options)
                ? ABJ404_Solution_SettingsWriteTarget::safeTable((string) $wpdb->options) : '';
            $targetTable = ABJ404_Solution_SettingsWriteTarget::safeTable($this->target->optionsTable());
            $bareTable = '';
            if ($currentTable !== '' && ABJ404_Solution_NativeOptionSql::usesTable($query, trim($currentTable, '`'))) {
                $bareTable = trim($currentTable, '`');
            } elseif ($targetTable !== '' && ABJ404_Solution_NativeOptionSql::usesTable($query, trim($targetTable, '`'))) {
                $bareTable = trim($targetTable, '`');
            }
            if ($bareTable !== ''
                && (new ABJ404_Solution_NativeOptionSql($bareTable, $this->optionLiteral))
                    ->writesOption(ABJ404_Solution_SqlTraceComment::withoutTrailingPlainComment($query))) {
                return $this->refuseStatement('other-site-statement');
            }
            return $query;
        }
        $table = ABJ404_Solution_SettingsWriteTarget::safeTable($this->target->optionsTable());
        if ($table === '' || !preg_match('/^\\s*(UPDATE|INSERT)\\b/i', $query)) {
            return $query;
        }
        $bareTable = trim($table, '`');
        if (!ABJ404_Solution_NativeOptionSql::usesTable($query, $bareTable)) {
            return $query;
        }
        $sql = new ABJ404_Solution_NativeOptionSql($bareTable, $this->optionLiteral);
        $statement = ABJ404_Solution_SqlTraceComment::withoutTrailingPlainComment($query);

        if (ABJ404_Solution_NativeOptionSql::isUpdate($statement)) {
            $targetWpdb = $this->target->wpdb();
            if ($targetWpdb === null) {
                return $this->refuseStatement('no-database-handle');
            }
            $guarded = $this->guardNativeUpdate($statement, $targetWpdb, $sql);
        } else {
            $guarded = $this->guardNativeInsert($statement, $sql);
        }

        // The guard returns its input unchanged for a different option.
        return $guarded === $statement ? $query : $guarded;
    }

    /** @param object $wpdb */
    private function guardNativeUpdate(string $query, $wpdb, ABJ404_Solution_NativeOptionSql $sql): string {
        if (!$sql->updatesOption($query)) {
            return $query;
        }
        if ($this->phase !== self::FILTERED) {
            return $this->refuseStatement('update-out-of-sequence');
        }
        $unauthorized = $this->finalValueRefusal();
        if ($unauthorized !== '') {
            return $this->refuseStatement($unauthorized);
        }
        $valueLiteral = ABJ404_Solution_NativeOptionSql::literal($wpdb, serialize($this->finalValue));
        if ($valueLiteral === '') {
            return $this->refuseStatement('value-not-quotable');
        }
        if (!$sql->isExactUpdate($query, $valueLiteral)) {
            return $this->refuseStatement('update-shape');
        }
        $lock = $this->lock;
        if ($lock === null) {
            return $this->refuseStatement('lock-missing');
        }
        $predicate = ABJ404_Solution_StoredValueMatch::equals('option_value', $this->expectedLiteral)
            . ' AND ' . $lock->ownershipPredicate()
            . $this->destinationFence()->fencePredicate($this->finalValue, $this->expected);
        $this->phase = self::GUARDED;
        return ABJ404_Solution_NativeOptionSql::withWherePredicate($query, $predicate);
    }

    private function guardNativeInsert(string $query, ABJ404_Solution_NativeOptionSql $sql): string {
        $wpdb = $this->target->wpdb();
        $valueLiteral = $wpdb !== null
            ? ABJ404_Solution_NativeOptionSql::literal($wpdb, serialize($this->finalValue)) : '';
        $targetInsert = $sql->isExactInsert($query, $valueLiteral);
        $ownInsert = $targetInsert || $sql->insertsOption($query);
        if (!$ownInsert) {
            return $query;
        }
        if (!$targetInsert) {
            // This is an abj404_settings INSERT, but not the exact native
            // shape we know how to guard. Refuse it without touching foreign
            // options-table SQL or manufacturing an invalid INSERT predicate.
            return $this->refuseStatement($valueLiteral === '' ? 'value-not-quotable' : 'insert-shape');
        }
        if ($this->expected['status'] !== 'absent' || $this->phase !== self::ADDING
            || !ABJ404_Solution_NativeOptionSql::isInsert($query)) {
            return $this->refuseStatement('insert-out-of-sequence');
        }
        $unauthorized = $this->finalValueRefusal();
        if ($unauthorized !== '') {
            return $this->refuseStatement($unauthorized);
        }
        // INSERT ... SELECT preserves native add_option hooks/cache behavior,
        // but makes creation contingent on the same named-lock ownership.
        $rewritten = $sql->insertContingentOn($query, $valueLiteral,
            $this->lock === null ? '1 = 0' : $this->lock->ownershipPredicate(),
            $this->destinationFence()->fencePredicate($this->finalValue, $this->expected));
        if ($rewritten === null) {
            return $this->refuseStatement('insert-rewrite');
        }
        $this->phase = self::GUARDED;
        return $rewritten;
    }

    /** Abort this write and return a statement that touches nothing. */
    private function refuseStatement(string $cause): string {
        $this->abort($cause);
        return 'SELECT 1 FROM DUAL WHERE 0';
    }

    private function destinationFence(): ABJ404_Solution_Dest404PageFence {
        return new ABJ404_Solution_Dest404PageFence($this->target);
    }

    /** Why the filtered value may not be written, or empty when it may. */
    private function finalValueRefusal(): string {
        return ABJ404_Solution_SettingsValueAdmission::refusal(
            $this->finalValue, $this->expected, $this->destinationFence());
    }

    private function invalidateTargetCache(): void {
        if ($this->target->isCurrent()) {
            ABJ404_Solution_OptionCacheInvalidator::site(self::OPTION_NAME);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsOptionWriter::class);
}
