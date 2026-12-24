<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns the frontend write side of the `abj404_suggest_<md5(url)>` transient:
 * the handoff between the request that renders the 404 page and the request
 * that fills in its suggestions.
 *
 * Two ways a request can fill that slot, and this class owns both so the key
 * derivation, the TTLs and the pending/complete state machine have one home:
 *
 *   - The suggestions were already computed while resolving the request (the
 *     spelling scan ran and produced candidates that scored under the
 *     auto-redirect threshold): publish them directly.
 *   - Nothing is computed yet and the 404 page is rendering its placeholder:
 *     open a pending job. The page's polling script runs it on its first
 *     poll (SuggestionComputeJob), so a client that never runs the script
 *     never pays for the compute.
 *
 * This lived on SpellChecker, which made a Levenshtein-scoring domain class
 * also own a transient lifecycle. SuggestionTransient owns the shared URL normalization, key shape,
 * and TTL constants used by every producer and consumer.
 */
class ABJ404_Solution_SuggestionPublisher {

	/**
	 * How many {@see self::whileDiscarding()} calls are open. Static, so every publisher instance (the spell
	 * checker and the shortcode each hold their own) obeys the one scope.
	 *
	 * @var int
	 */
	private static $discardingDepth = 0;

	/** @var ABJ404_Solution_Logging */
	private $logger;

	/**
	 * @param ABJ404_Solution_Logging $logger
	 */
	public function __construct($logger) {
		$this->logger = $logger;
	}

	/**
	 * Runs $work with nothing published: a caller that asks what a visit to an address would get walks the
	 * steps that publish the 404 page's suggestions for that address, and a page that was never rendered must
	 * not find them waiting ({@see ABJ404_Solution_RedirectForecast}). Opened and closed in pairs, also when
	 * $work throws.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T What $work returns.
	 */
	public static function whileDiscarding(callable $work) {
		self::$discardingDepth++;
		try {
			return $work();
		} finally {
			self::$discardingDepth--;
		}
	}

	/**
	 * Publish an already-computed suggestion packet so the shortcode renders it
	 * immediately instead of dispatching a background compute for work that is
	 * already done. The completed packet is authoritative over pending work and
	 * is written directly, avoiding a read-before-write producer race.
	 *
	 * @param string $fullRequestedURL The URL as requested, before normalization.
	 * @param array<int, mixed> $permalinksPacket Two-tuple from the spell checker.
	 * @return void
	 */
	public function cacheComputedSuggestionsForShortcode(string $fullRequestedURL, array $permalinksPacket): void {
		if (self::$discardingDepth > 0) {
			return;
		}
		$normalizedURL = ABJ404_Solution_SuggestionTransient::normalizedUrl($fullRequestedURL);
		$transientKey = ABJ404_Solution_SuggestionTransient::transientKeyForNormalizedUrl($normalizedURL);
		$claim = $this->acquireStateLock($normalizedURL);
		if ($claim === null) {
			$this->logger->debugMessage('Suggestion cache write skipped because another writer owns ' .
				esc_html($normalizedURL));
			return;
		}

		try {
			// allow-cache-empty: factory-built typed array; SuggestionTransient::completeArray
			// always returns a non-empty associative array with at minimum a 'status' key.
			$stored = ABJ404_Solution_ExpiringKeyStore::set(
				$transientKey,
				ABJ404_Solution_SuggestionTransient::completeArray(
					$normalizedURL,
					$permalinksPacket,
					ABJ404_Solution_ServiceLocator::clock()->now(),
					''
				),
				ABJ404_Solution_SuggestionTransient::COMPLETE_TTL_SECONDS
			);
		} finally {
			$this->releaseStateLock($claim);
		}

		if (!$stored) {
			$this->logger->warn('[SUGGESTION_CACHE_WRITE_FAILED] Could not store completed suggestions for ' .
				esc_html($normalizedURL) . '. Recovery: the shortcode will compute suggestions synchronously.');
			return;
		}

		$this->logger->debugMessage("Cached spell-check suggestions for shortcode: " .
			esc_html($normalizedURL));
	}

	/**
	 * Publish a computed packet as the 404 page's suggestions, but only when it was computed for the
	 * scope the page shows. The page renders a published packet as it is, so a packet computed for
	 * another scope could offer a category or tag the admin turned off there; the page then computes
	 * its own suggestions for its own scope.
	 *
	 * @param string $fullRequestedURL The URL the packet answers.
	 * @param array<int, mixed> $permalinksPacket The [permalinks, rowType] packet.
	 * @param ABJ404_Solution_SpellingMatchScope $computedScope The scope the packet was computed for.
	 * @param array<string, mixed> $options The plugin options.
	 */
	public function publishWhenComputedForPageScope(string $fullRequestedURL, array $permalinksPacket,
			ABJ404_Solution_SpellingMatchScope $computedScope, array $options): void {
		$pageScope = ABJ404_Solution_SuggestionPageScope::of(ABJ404_Solution_SuggestionDisplayOptions::fromOptionsArray($options));
		if (!$computedScope->equals($pageScope)) {
			return;
		}
		$this->cacheComputedSuggestionsForShortcode($fullRequestedURL, $permalinksPacket);
	}

	/**
	 * Open a pending suggestion job for a 404 page that is about to render the
	 * suggestions placeholder. Nothing is computed here: the page's own polling
	 * script runs the job on its first poll (Ajax_SuggestionPolling ->
	 * SuggestionComputeJob), so compute is paid only when a browser that will
	 * show the result is waiting for it. A client that fetches the page and
	 * never runs its script (a scanner, a crawler) leaves an unclaimed job that
	 * expires after PENDING_TTL_SECONDS.
	 *
	 * The job token identifies this job instance so a stale worker can never
	 * publish over, or mark as crashed, a job that was re-opened after it.
	 *
	 * @param string $requestedURL The URL as requested, before normalization.
	 * @return bool True when a pending job now exists for the URL (opened here
	 *              or already open), so the caller may render the placeholder.
	 *              False when no job could be recorded; the caller then
	 *              computes synchronously so the reader still gets suggestions.
	 */
	public function openPendingJob(string $requestedURL): bool {
		if (self::$discardingDepth > 0) {
			return false;
		}
		$normalizedURL = ABJ404_Solution_SuggestionTransient::normalizedUrl($requestedURL);
		$transientKey = ABJ404_Solution_SuggestionTransient::transientKeyForNormalizedUrl($normalizedURL);

		$claim = $this->acquireStateLock($normalizedURL);
		if ($claim === null) {
			$this->logger->debugMessage('Suggestion job not opened: another writer owns ' . esc_html($normalizedURL));
			return false;
		}

		try {
			$existing = ABJ404_Solution_SuggestionTransient::fromRaw(ABJ404_Solution_ExpiringKeyStore::get($transientKey));
			if ($existing !== null && $existing->isPending()) {
				return true;
			}
			if ($existing !== null && $existing->isComplete()) {
				// Completed while this request was rendering; the caller re-reads it
				// on the next render, and a poll answers it immediately.
				return true;
			}

			// allow-cache-empty: pendingArray always returns a typed, non-empty state packet.
			$stored = ABJ404_Solution_ExpiringKeyStore::set(
				$transientKey,
				ABJ404_Solution_SuggestionTransient::pendingArray(
					$normalizedURL,
					wp_generate_password(32, false),
					0,
					ABJ404_Solution_ServiceLocator::clock()->now()
				),
				ABJ404_Solution_SuggestionTransient::PENDING_TTL_SECONDS
			);
		} finally {
			$this->releaseStateLock($claim);
		}

		if (!$stored) {
			$this->logger->warn('[SUGGESTION_PENDING_WRITE_FAILED] Could not persist the suggestion job for ' .
				esc_html($normalizedURL) . '. Recovery: the page computes suggestions synchronously.');
			return false;
		}

		$this->logger->debugMessage('Suggestion job opened for ' . esc_html($normalizedURL) .
			'; the first poll from the page computes it.');
		return true;
	}

	/**
	 * Preserve the preceding release's producer API for retained SpellChecker instances.
	 * @param string $requestedURL Preceding release's requested URL.
	 * @return bool False declines the retired loopback; a reader opens its own job.
	 */
	public function triggerAsyncSuggestions(string $requestedURL): bool {
		return false;
	}

	/** @return array{key: string, owner: string}|null */
	private function acquireStateLock(string $normalizedURL): ?array {
		$key = ABJ404_Solution_SuggestionTransient::lockKeyForNormalizedUrl($normalizedURL);
		$owner = ABJ404_Solution_ServiceLocator::get('sync_utils')
			->synchronizerAcquireLockTry($key);
		return $owner === '' ? null : array('key' => $key, 'owner' => $owner);
	}

	/** @param array{key: string, owner: string} $claim */
	private function releaseStateLock(array $claim): void {
		ABJ404_Solution_ServiceLocator::get('sync_utils')
			->synchronizerReleaseLock($claim['owner'], $claim['key']);
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SuggestionPublisher::class);
}
