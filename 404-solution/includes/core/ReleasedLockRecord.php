<?php

if (!defined('ABSPATH')) {
    exit;
}

// allow-no-test-found: tests/ReleasedLockExclusionTest.php exercises released records through SharedLocks and LogsHitsRebuildLock.
/**
 * The record the released code (4.4.3) keeps for a lock, held beside the lease that replaced it.
 *
 * A request that booted on the released code finishes on it while an update swaps the files, and it looks only at this
 * record, so without it that request and one on this release both do the work. Between two requests of this release the
 * lease alone decides: their records end in a mark, and a marked record never blocks one of them.
 *
 * Delete with 4.4.3 update support, together with ABJ404_Solution_ReleasedLockFile.
 */
final class ABJ404_Solution_ReleasedLockRecord {

    /** The released readers use only what precedes the first separator of a value, so they do not see this suffix. */
    private const THIS_RELEASE = ':abj404-lease';

    /** @var ABJ404_Solution_ExclusiveOptionRow|ABJ404_Solution_ReleasedLockFile */
    private $storage;

    /** @var string Option name, or file path. */
    private $name;

    /** @var int */
    private $ttlSeconds;

    /** @var bool Whether the released code stored the expiry time rather than the time of the claim. */
    private $storesExpiry;

    /** @var string The value this request wrote, or ''. */
    private $value = '';

    /** @param ABJ404_Solution_ExclusiveOptionRow|ABJ404_Solution_ReleasedLockFile $storage */
    private function __construct($storage, string $name, int $ttlSeconds, bool $storesExpiry) {
        $this->storage = $storage;
        $this->name = $name;
        $this->ttlSeconds = $ttlSeconds;
        $this->storesExpiry = $storesExpiry;
    }

    /** An options row stamped with the time it was taken or renewed. */
    public static function acquiredAt(string $optionName, int $ttlSeconds): self {
        return new self(new ABJ404_Solution_ExclusiveOptionRow(), $optionName, $ttlSeconds, false);
    }

    /** An options row stamped with the time it expires. */
    public static function expiringAt(string $optionName, int $ttlSeconds): self {
        return new self(new ABJ404_Solution_ExclusiveOptionRow(), $optionName, $ttlSeconds, true);
    }

    /** The released code named some rows after the table prefix of the site. */
    public static function siteName(string $suffix): string {
        global $wpdb;
        return strtolower($wpdb->prefix ?? 'wp_') . $suffix;
    }

    /**
     * The synchronizer's record: a file on a site the released code had latched onto files, otherwise an options row.
     *
     * @return self|null Null for a key that cannot be a file name, which the released code could not hold either.
     */
    public static function forSynchronizerKey(string $key, int $ttlSeconds): ?self {
        $name = ABJ404_PP . '_SYNC_' . $key;
        $directory = ABJ404_Solution_UploadsDirectory::path();
        if (!file_exists($directory . 'sync_mode_file.txt') || file_exists($directory . 'sync_mode_options.txt')) {
            return self::acquiredAt($name, $ttlSeconds);
        }
        if (strpbrk($name, "/\\\0") !== false) {
            return null;
        }
        return new self(new ABJ404_Solution_ReleasedLockFile(), $directory . 'SYNC_FILE_' . $name . '.txt',
            $ttlSeconds, false);
    }

    /**
     * Write this request's record. The caller holds the lease, so only a released request can be in the way.
     *
     * @return bool False while a released request holds the record, or when it cannot be written.
     */
    public function claim(): bool {
        $current = $this->storage->valueOf($this->name);
        if ($this->isReleasedHolder($current)) {
            return false;
        }
        if ($current !== '') {
            $this->storage->releaseIfValueIs(array('optionName' => $this->name, 'value' => $current));
        }
        $value = $this->newValue();
        $claim = array('optionName' => $this->name, 'value' => $value);
        // An empty record reads like an absent one and would otherwise refuse every later claim.
        if (!$this->storage->claim($claim)
                && (!$this->storage->releaseIfValueIs(array('optionName' => $this->name, 'value' => ''))
                    || !$this->storage->claim($claim))) {
            return false;
        }
        $this->value = $value;
        return true;
    }

    /** Restamp the record, so a long job does not look abandoned to the released code. */
    public function renew(): bool {
        $value = $this->newValue();
        if ($this->value === '' || !$this->storage->replaceValueIfMatches(array('optionName' => $this->name,
                'currentValue' => $this->value, 'replacementValue' => $value))) {
            return false;
        }
        $this->value = $value;
        return true;
    }

    /** Remove the record while it is still this request's. */
    public function release(): void {
        if ($this->value !== '') {
            $this->storage->releaseIfValueIs(array('optionName' => $this->name, 'value' => $this->value));
        }
    }

    /** Whether a request on the released code holds the record now. Side-effect free. */
    public function heldByReleasedRequest(): bool {
        return $this->isReleasedHolder($this->storage->valueOf($this->name));
    }

    private function isReleasedHolder(string $value): bool {
        if (substr($value, -strlen(self::THIS_RELEASE)) === self::THIS_RELEASE) {
            return false;
        }
        // Every released value starts with its time in seconds, whatever separator follows it.
        $stamp = ABJ404_Solution_ExactInteger::read(substr($value, 0, strspn($value, '0123456789')), 1);
        if ($stamp === null) {
            return false;
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        return $this->storesExpiry ? $stamp > $now : $now - $stamp <= $this->ttlSeconds;
    }

    private function newValue(): string {
        $stamp = ABJ404_Solution_ServiceLocator::clock()->now() + ($this->storesExpiry ? $this->ttlSeconds : 0);
        return ABJ404_Solution_ExclusiveOptionRow::uniqueClaimValue((string)$stamp) . self::THIS_RELEASE;
    }
}
