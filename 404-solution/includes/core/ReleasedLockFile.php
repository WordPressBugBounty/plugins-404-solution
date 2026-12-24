<?php

if (!defined('ABSPATH')) {
    exit;
}

// allow-no-test-found: tests/ReleasedLockExclusionTest.php exercises file-mode claims and release through SynchronizationUtils.
/**
 * The released synchronizer's owner record on a site latched onto files: the four operations of
 * ABJ404_Solution_ExclusiveOptionRow, with the file's path as the option name. Changes run under the `.guard` flock
 * the released code takes for its own.
 *
 * Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_ReleasedLockFile {

    /** An empty file is a released claim between its create and its write until it is this old. */
    private const EMPTY_GRACE_SECONDS = 5;

    /**
     * @param array{optionName: string, value: string} $claim
     * @return bool True only if this call created the file.
     * @phpstan-impure
     */
    public function claim(array $claim): bool {
        $path = $claim['optionName'];
        $value = $claim['value'];
        return $this->guarded($path, static function () use ($path, $value): bool {
            $mode = self::createFirst($path, 'xb') ? 'r+b' : 'xb';
            try {
                // SplFileObject is there when the host has disabled fopen(); creating an existing name throws.
                $handle = new SplFileObject($path, $mode);
            } catch (Exception $error) {
                if ($mode === 'r+b') {
                    ABJ404_Solution_FileSystemService::safeUnlink($path); // This call created it, so nobody holds it.
                }
                clearstatcache(true, $path);
                if (!is_file($path)) {
                    abj404_logPhpFallback('early-boot',
                        'Released lock file ' . $path . ' cannot be created. ' . $error->getMessage());
                }
                return false;
            }
            $written = $value === '' ? 0 : $handle->fwrite($value);
            $handle = null;
            if ($written === strlen($value)) {
                return true;
            }
            ABJ404_Solution_FileSystemService::safeUnlink($path);
            return false;
        });
    }

    /**
     * @return string '' when there is no file or it cannot be read; a claim on an existing file still fails.
     * @phpstan-impure
     */
    public function valueOf(string $path): string {
        return $this->read($path) ?? '';
    }

    /**
     * @param array{optionName: string, value: string} $claim
     * @phpstan-impure
     */
    public function releaseIfValueIs(array $claim): bool {
        $path = $claim['optionName'];
        $value = $claim['value'];
        return $this->guarded($path, function () use ($path, $value): bool {
            if ($this->read($path) !== $value) {
                return false;
            }
            clearstatcache(true, $path);
            $age = ABJ404_Solution_ServiceLocator::clock()->now() - (int)filemtime($path);
            if ($value === '' && $age < self::EMPTY_GRACE_SECONDS) {
                return false;
            }
            ABJ404_Solution_FileSystemService::safeUnlink($path);
            clearstatcache(true, $path);
            return !is_file($path);
        });
    }

    /**
     * @param array{optionName: string, currentValue: string, replacementValue: string} $replacement
     * @phpstan-impure
     */
    public function replaceValueIfMatches(array $replacement): bool {
        $path = $replacement['optionName'];
        return $this->guarded($path, function () use ($path, $replacement): bool {
            return $this->read($path) === $replacement['currentValue']
                && file_put_contents($path, $replacement['replacementValue'])
                    === strlen($replacement['replacementValue']);
        });
    }

    /** @return string|null Null when the file is absent or unreadable. */
    private function read(string $path): ?string {
        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        return is_string($contents) ? $contents : null;
    }

    /**
     * Run a change under the released code's mutation guard, without waiting for it.
     *
     * @param callable(): bool $change
     * @return bool False when the guard cannot be had, so the lock reads as busy.
     */
    private function guarded(string $path, callable $change): bool {
        self::createFirst($path . '.guard', 'c');
        try {
            $guard = new SplFileObject($path . '.guard', 'c');
        } catch (Exception $error) {
            abj404_logPhpFallback('early-boot', 'Lock guard ' . $path . '.guard cannot be opened; treating the lock '
                . 'as busy. ' . $error->getMessage());
            return false;
        }
        try {
            return $guard->flock(LOCK_EX | LOCK_NB) && $change();
        } finally {
            $guard->flock(LOCK_UN);
            $guard = null;
        }
    }

    /**
     * Create through fopen() where the host allows it: SplFileObject's own stat fails under a replaced `file`
     * wrapper (a profiler's, for one) when the file is missing.
     *
     * @return bool True if fopen() opened the file in this mode.
     */
    private static function createFirst(string $path, string $mode): bool {
        if (!function_exists('fopen') || !is_resource($created = @fopen($path, $mode))) {
            return false;
        }
        fclose($created);
        return true;
    }
}
