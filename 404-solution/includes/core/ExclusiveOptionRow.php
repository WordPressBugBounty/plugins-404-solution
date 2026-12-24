<?php
if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/DatabaseMetadataLockWaitGuard.php';
require_once __DIR__ . '/OptionsTableLocator.php';

/**
 * Exclusive occupancy of a single WordPress options row: at most one request
 * can hold a given option name, and the DATABASE decides which one.
 *
 * Every mutual-exclusion mechanism in this plugin that lives in the options
 * table goes through here, because the obvious ways to write one are both
 * wrong on a site with no persistent object cache (which is the default):
 *
 *   - Reading the row with get_option() and then writing it. WordPress serves
 *     get_option() from the object cache and update_option() primes that cache
 *     with the value it just wrote, so each racing request reads back its OWN
 *     write and every one of them concludes it won. Error report 270
 *     (dianthus.zuidplas.net, 4.3.3, LiteSpeed, MySQL 8.0.46) is what that
 *     looks like in production: two requests ran the 4.3.2 to 4.3.3 database
 *     upgrade in the same second, each holding what it believed was the
 *     exclusive 'update_db_version' lock.
 *
 *   - Trusting add_option() to return false when the row already exists.
 *     WordPress guards it with that same cache-served get_option(). The
 *     underlying `INSERT ... ON DUPLICATE KEY UPDATE` can replace the first
 *     caller's row after a cached miss and tell both callers they added it.
 *
 * What does arbitrate is the options table's own UNIQUE(option_name) index:
 * an INSERT can satisfy it exactly once no matter how many arrive together.
 * So claim() is an INSERT, and every read here is direct SQL rather than
 * get_option(), because the answer to "who holds this" can only come from the
 * one store all the requests share.
 *
 * This class deliberately knows nothing about WHY a row is being held: no
 * timeouts, no owner ids, no stale-record policy. It is not a lock: every lock
 * and lease of the plugin is the shared locks job's (ABJ404_Solution_SharedLocks),
 * and what remains here is the claim-once and compare-and-swap row for state
 * that is not mutual exclusion (rebuild checkpoints, table-flight tokens, the
 * dashboard snapshot, the legacy suggestion-page cursor, generation ids).
 */
class ABJ404_Solution_ExclusiveOptionRow {

	/** Rows live in the options table of the blog serving the request. */
	const SCOPE_CURRENT_BLOG = 'current_blog';

	/** Delete with 4.4.2 update support: only the 4.4.2 synchronizer's network locks used this scope, and a request that
	 * booted on 4.4.2 can still reach it while an update swaps the files.
	 *
	 * Rows live in the options table of the network's MAIN SITE, so every blog
	 * in a multisite network contends for the same row.
	 *
	 * This is where a network-wide claim has to go, rather than into sitemeta
	 * where get_site_option() would put it: sitemeta indexes meta_key
	 * non-uniquely, so it cannot arbitrate anything -- N concurrent inserts all
	 * succeed there. The main site's options table is the one core table that
	 * is both visible to every blog in the network and uniquely keyed. */
	const SCOPE_NETWORK_MAIN_SITE = 'network_main_site';

	/** @var ABJ404_Solution_OptionsTableLocator */
	private $locator;

	/**
	 * @param string $scope one of the SCOPE_* constants. Defaults to the blog
	 *   serving the request, which is what every non-network claim wants.
	 */
	public function __construct($scope = self::SCOPE_CURRENT_BLOG) {
		if (!in_array($scope, array(self::SCOPE_CURRENT_BLOG, self::SCOPE_NETWORK_MAIN_SITE), true)) {
			$failure = new InvalidArgumentException('Unknown exclusive option-row scope: ' . (string)$scope);
			throw $failure;
		}
		$this->locator = new ABJ404_Solution_OptionsTableLocator($scope === self::SCOPE_NETWORK_MAIN_SITE);
	}

	/** Mint a process- and request-specific value for a claim.
	 *
	 * The caller-provided prefix may carry policy data such as an acquisition
	 * or expiry timestamp. The suffix is what makes conditional release safe
	 * even when two requests acquire the same row during the same clock tick.
	 *
	 * @param string $prefix
	 * @return string
	 * @phpstan-impure
	 */
	public static function uniqueClaimValue($prefix) {
		return $prefix . ':' . ABJ404_Solution_ProcessIdentity::processToken() . ':' . uniqid('', true);
	}

	/** Take $optionName, but only if no row exists for it yet.
	 *
	 * @param array{optionName: string, value: string} $claim
	 * @param string|null $storageError The captured statement error, if requested.
	 * @param-out string $storageError
	 * @return bool true only if this call created the row.
	 * @phpstan-impure
	 */
	public function claim(array $claim, ?string &$storageError = null) {
		$storageError = '';
		$optionName = $claim['optionName'];
		$value = $claim['value'];
		$target = $this->locator->locate();
		$wpdb = $target['wpdb'];
		$table = $target['table'];
		if ($wpdb === null || $table === '') {
			return false;
		}

		// DAO-bypass-approved: the claim must bind its values on the same handle that executes it.
		$boundRow = $wpdb->prepare('%s, %s', $optionName, (string)$value);
		if (!is_string($boundRow) || $boundRow === '') {
			return false;
		}

		// autoload 'no' on purpose: an autoloaded row is loaded into the
		// alloptions cache of every single request on the site, which for a
		// row that exists only while somebody holds it is pure overhead.
		// DAO-bypass-approved: this is the mutual-exclusion primitive itself; the DAO's retry-and-repair path runs INSIDE synchronized sections, and create_db_tables / update_db_version are locked while the DAO is still booting.
        $rowsInserted = $this->runWithBoundedMetadataLockWait($wpdb, array(
            'description' => 'claiming the options row "' . $optionName . '"',
            'operation' => function () use ($wpdb, $table, $boundRow) {
                // DAO-bypass-approved: guarded options-row lock claim must remain available while the DAO bootstraps.
                return ABJ404_Solution_DatabaseDriverCall::query($wpdb, "INSERT IGNORE INTO `" . $table . "` "
                    . "(option_name, option_value, autoload) VALUES (" . $boundRow . ", 'no')");
            },
        ), $storageError);

		// IGNORE turns the duplicate-key rejection into zero affected rows, so
		// "somebody else got there first" arrives as data rather than as an
		// error the site admin would be emailed about.
		//
		// A hard failure has to be told apart from that, even though both mean
		// "not claimed" to the caller. Losing a race is the protocol working
		// and happens constantly; a statement the engine refused (a read-only
		// replica, a full disk, an options table missing the autoload column)
		// means NOBODY can ever take this lock, which silently disables every
		// synchronized section that depends on it. Indistinguishable in
		// behavior, opposite in meaning, so the second one gets logged.
		if ($rowsInserted === false) {
			$this->logStorageFailure('claim the options row "' . $optionName . '"', $storageError);
			return false;
		}

		return ABJ404_Solution_ExactInteger::readOr($rowsInserted, 0, 0) === 1;
	}

	/** The value currently recorded for $optionName, read from the table and
	 * not from WordPress's option cache.
	 *
	 * @param string $optionName
	 * @param string|null $storageError The captured statement error, if requested.
	 * @param-out string $storageError
	 * @return string '' when no row exists, or when the storage cannot answer.
	 * @phpstan-impure
	 */
	public function valueOf($optionName, ?string &$storageError = null) {
		$storageError = '';
		$target = $this->locator->locate();
		$wpdb = $target['wpdb'];
		$table = $target['table'];
		if ($wpdb === null || $table === '') {
			return '';
		}

		$boundName = $this->bindValue($wpdb, $optionName);
		if ($boundName === '') {
			return '';
		}

		// DAO-bypass-approved: this row is what the DAO's own bootstrap locks on (create_db_tables, update_db_version), and it lives in WordPress's options table, which the DAO's recovery path must never CREATE, REPAIR, or raise a missing-plugin-table notice about.
        $value = $this->runWithBoundedMetadataLockWait($wpdb, array(
            'description' => 'reading the options row "' . $optionName . '"',
            'operation' => function () use ($wpdb, $table, $boundName) {
                // DAO-bypass-approved: guarded lock-owner read bypasses WordPress's process-local option cache.
                return ABJ404_Solution_DatabaseDriverCall::getVar($wpdb, "SELECT option_value FROM `" . $table . "` "
                    . "WHERE option_name = " . $boundName . " LIMIT 1");
            },
        ), $storageError);

		// get_var() answers null for "no such row" and for "the statement was
		// refused", and every other statement in this class tells those two
		// apart. Returning '' for both is still the right ANSWER -- a caller
		// reads it as "no holder" and then re-attempts the atomic claim, which
		// a live holder's row still refuses, so an unreadable row can never
		// hand out a second copy of a lock. What it must not do is happen
		// silently: a host that refuses this SELECT refuses the claim next to
		// it too, which stops every synchronized section on the site with
		// nothing anywhere saying why.
		if ($storageError !== '') {
			$this->logStorageFailure('read the options row "' . $optionName . '"', $storageError);
		}

		return is_string($value) ? $value : '';
	}

	/** Give up $optionName, but only while it still records $value.
	 *
	 * Callers that mint a unique value per claim should prefer this: it makes
	 * "delete a row somebody else now holds" impossible rather than merely
	 * unlikely, which matters because every release decision is made on the
	 * strength of a read that happened earlier.
	 *
	 * @param array{optionName: string, value: string} $claim
	 * @return bool true if the row recording $value was removed.
	 * @phpstan-impure
	 */
	public function releaseIfValueIs(array $claim) {
		$optionName = $claim['optionName'];
		$target = $this->locator->locate();
		$wpdb = $target['wpdb'];
		$table = $target['table'];
		if ($wpdb === null || $table === '') {
			return false;
		}

		$boundName = $this->bindValue($wpdb, $optionName);
		if ($boundName === '') {
			return false;
		}
		$sql = "DELETE FROM `" . $table . "` WHERE option_name = " . $boundName;

		$boundValue = $this->bindValue($wpdb, $claim['value']);
		if ($boundValue === '') {
			return false;
		}
		$sql .= " AND option_value = " . $boundValue;

		// DAO-bypass-approved: releasing a lock must not itself need one, and this runs in finally blocks and on shutdown, after the DAO may already have been torn down.
        $storageError = '';
        $rowsDeleted = $this->runWithBoundedMetadataLockWait($wpdb, array(
            'description' => 'releasing the options row "' . $optionName . '"',
            'operation' => function () use ($wpdb, $sql) {
                // DAO-bypass-approved: guarded conditional release runs during finally/shutdown paths outside DAO lifetime.
                return ABJ404_Solution_DatabaseDriverCall::query($wpdb, $sql);
            },
        ), $storageError);

		// Same reasoning as claim(): removing no row is the ordinary outcome of
		// a conditional release whose row somebody else now holds, while a
		// refused statement means a held lock can never be given back, and the
		// two must not read the same way in the log.
		if ($rowsDeleted === false) {
			$this->logStorageFailure('release the options row "' . $optionName . '"', $storageError);
			return false;
		}

		return ABJ404_Solution_ExactInteger::readOr($rowsDeleted, 0, 0) > 0;
	}

	/**
	 * Replace an owned row without opening a delete/reclaim gap.
	 *
	 * @param array{optionName: string, currentValue: string, replacementValue: string} $replacement
	 * @param string|null $storageError The captured statement error, if requested.
	 * @param (callable(\wpdb, string, string): bool)|null $canSend Receives wpdb, the table name and the prepared UPDATE.
	 * @param-out string $storageError
	 * @return bool true only when the row still held currentValue and was renewed.
	 * @phpstan-impure
	 */
	public function replaceValueIfMatches(array $replacement, ?string &$storageError = null, ?callable $canSend = null) {
		$storageError = '';
		$target = $this->locator->locate();
		$wpdb = $target['wpdb'];
		$table = $target['table'];
		if ($wpdb === null || $table === '') {
			return false;
		}

		$boundReplacement = $this->bindValue($wpdb, $replacement['replacementValue']);
		$boundName = $this->bindValue($wpdb, $replacement['optionName']);
		$boundCurrent = $this->bindValue($wpdb, $replacement['currentValue']);
		if ($boundReplacement === '' || $boundName === '' || $boundCurrent === '') {
			return false;
		}
		$sql = "UPDATE `" . $table . "` SET option_value = " . $boundReplacement
			. " WHERE option_name = " . $boundName . " AND option_value = " . $boundCurrent;

		// DAO-bypass-approved: renewing the coordination lease must remain available while the DAO itself is rebuilding tables.
        $rowsUpdated = $this->runWithBoundedMetadataLockWait($wpdb, array(
            'description' => 'renewing the options row "' . $replacement['optionName'] . '"',
            'operation' => function () use ($wpdb, $table, $sql, $canSend) {
                if ($canSend !== null && !$canSend($wpdb, $table, $sql)) {
                    return 0;
                }
                // DAO-bypass-approved: guarded lease renewal must stay on the same raw coordination row.
                return ABJ404_Solution_DatabaseDriverCall::query($wpdb, $sql);
            },
        ), $storageError);
		if ($rowsUpdated === false) {
			$this->logStorageFailure('renew the options row "' . $replacement['optionName'] . '"', $storageError);
			return false;
		}
		return ABJ404_Solution_ExactInteger::readOr($rowsUpdated, 0, 0) === 1;
	}

	/** Report a statement the database refused.
	 *
	 * Deliberately a warning rather than an error: a lock that cannot be taken
	 * stops synchronized WORK from running, which the plugin degrades past, and
	 * the site admin should not be emailed about their host's read-only replica.
	 * It still has to appear, because the alternative is a plugin that quietly
	 * stops rebuilding anything with nothing anywhere saying why.
	 *
	 * @param string $attempted what the statement was trying to do
	 * @return void
	 */
	private function logStorageFailure($attempted, string $storageError) {
		if (!class_exists('ABJ404_Solution_ServiceLocator', false)) {
			return;
		}

		$logger = ABJ404_Solution_ServiceLocator::get('logging');
		if (!is_object($logger) || !method_exists($logger, 'warn')) {
			return;
		}

		$logger->warn('Could not ' . $attempted . '; treating the lock as unavailable. '
			. 'Database error: ' . ($storageError === '' ? '(none reported)' : $storageError));
	}

	/**
	 * @param \wpdb $wpdb
	 * @param array{description: string, operation: callable(): mixed} $request
	 * @return mixed
	 */
	private function runWithBoundedMetadataLockWait($wpdb, array $request, string &$storageError) {
		$guard = new ABJ404_Solution_DatabaseMetadataLockWaitGuard(static function () {
			$candidate = class_exists('ABJ404_Solution_ServiceLocator', false) ? ABJ404_Solution_ServiceLocator::get('logging') : null;
			return $candidate instanceof ABJ404_Solution_Logging ? $candidate : null;
		});
		$result = $guard->runWithBoundedWait($wpdb, $request);
		// Warning logging can itself query options on this handle.
		$storageError = $result['error'];
		return $result['value'];
	}

	/** Bind an option value as an escaped SQL literal.
	 *
	 * Only VALUES are ever passed through wpdb::prepare(); the table name is
	 * concatenated by the caller, after the options-table locator has reduced it to
	 * identifier characters. prepare() has no way to escape an identifier
	 * before WordPress 6.2's %i, and this plugin supports 5.0, so feeding it a
	 * query with the table already interpolated would be asking it to vouch for
	 * something it never checked. Splitting the two makes which half is bound
	 * and which half is validated visible at every call site.
	 *
	 * @param \wpdb $wpdb
	 * @param string $value An option name or value, never an identifier.
	 * @return string '' when wpdb declined to bind, which aborts the statement.
	 */
	private function bindValue($wpdb, $value) {
		// DAO-bypass-approved: value binding for the statements above; escaping has to happen on the same handle that will execute them.
		$prepared = $wpdb->prepare('%s', $value);

		return is_string($prepared) ? $prepared : '';
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ExclusiveOptionRow::class);
}
