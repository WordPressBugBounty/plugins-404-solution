<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: real persisted-state, malformed-ID and storage-failure coverage in tests/MaintenanceContinuationIntegrationTest.php.
/**
 * Durable, cache-independent storage for one maintenance pass.
 * JSON is a versioned workflow record, not a WordPress serialized object.
 * Conditional writes cannot replace another pass or an unreadable record.
 */
final class ABJ404_Solution_MaintenancePassRepository {
    public const OPTION = ABJ404_Solution_MaintenanceCheckpoint::OPTION;
    private string $lastFailure = '';

    /** The original storage error or conditional-write outcome from the last attempt. */
    public function lastFailureDetail(): string { return $this->lastFailure; }

    /** @phpstan-impure
     * @return array<array-key,mixed>|null Null only when the row is absent.
     */
    public function read(): ?array {
        $this->lastFailure = '';
        $stored = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::OPTION, $this->failureObserver());
        if ($stored['status'] === 'failed') {
            $this->lastFailure = $this->storageError('read failed');
            // The message is escaped for display; the raw storage error stays in lastFailureDetail().
            $failure = new ABJ404_Solution_DatabaseMutationFailedException(
                ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
                'Maintenance pass could not be read: ' . \esc_html($this->lastFailure)
            );
            throw $failure;
        }
        if ($stored['status'] === 'absent') { return null; }
        return self::decode($stored['value']);
    }

    /**
     * Save only into the absent row or the pass identity the caller owns, under the maintenance pass lock.
     * @param array<string,mixed> $pass
     */
    public function save(array $pass, ?string $expectedId): bool {
        $this->lastFailure = '';
        $encoded = json_encode($pass, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new UnexpectedValueException('Maintenance pass JSON could not be encoded: ' . \esc_html(json_last_error_msg()));
        }
        $outcome = ABJ404_Solution_OptionRowCompareAndSwap::update([
            'optionName' => self::OPTION,
            'onFailure' => $this->failureObserver(),
            'compute' => static function (?string $stored) use ($expectedId, $encoded): ?string {
                if ($stored === null) { return $expectedId === null ? $encoded : null; }
                $current = json_decode($stored, true);
                return is_array($current) && $expectedId !== null && ($current['id'] ?? null) === $expectedId
                    ? $encoded : null;
            },
        ]);
        $saved = $outcome === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED
            || ($outcome === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED
                && ABJ404_Solution_OptionRowCompareAndSwap::read(self::OPTION) === $encoded);
        if (!$saved) { $this->lastFailure = $this->storageError('conditional write ' . $outcome); }
        return $saved;
    }

    /** @return array<array-key,mixed> */
    private static function decode(string $stored): array {
        $pass = json_decode($stored, true);
        if (!is_array($pass)) {
            throw new UnexpectedValueException('Maintenance pass JSON is unreadable: ' . \esc_html(json_last_error_msg()));
        }
        return $pass;
    }

    private function storageError(string $outcome): string {
        return $this->lastFailure !== '' ? $this->lastFailure : $outcome . ' for option ' . self::OPTION;
    }

    /** Capture the actual boundary result while it still exists. @return callable(string):void */
    private function failureObserver(): callable {
        return function (string $error): void {
            if ($this->lastFailure === '') { $this->lastFailure = $error; }
        };
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MaintenancePassRepository::class);
}
