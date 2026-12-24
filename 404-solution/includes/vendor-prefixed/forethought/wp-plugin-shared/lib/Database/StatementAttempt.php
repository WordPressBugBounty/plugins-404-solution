<?php
/** Build the single bracketed attempt of one statement: the session limits it runs under and the connection it is pinned to. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class StatementAttempt
{
    private SessionLimits $limits;
    private bool $reports;

    /** Cap metadata waits only where failures are reported: the plain runner adds no limit of its own. */
    public function __construct(SessionLimits $limits, bool $reports)
    {
        $this->limits = $limits;
        $this->reports = $reports;
    }

    /**
     * Build a fresh pin for each bracketed attempt, including a permitted replay.
     *
     * @template T
     * @param callable(?NativeSession): T $execute
     * @return callable(?float=, ?DatabaseError=): T
     */
    public function build(
        object $db, string $name, ?NativeSession $session, string $verb, ?int $writeSeconds, callable $execute,
        ?int $optionLockSeconds
    ): callable {
        $keepZero = StatementLimits::keepsZeroIds($verb);
        $capMetadata = $this->reports && StatementLimits::hasMetadataWait($verb);
        if (!$keepZero && !$capMetadata && $writeSeconds === null && $optionLockSeconds === null) {
            return static fn (?float $deadline = null, ?DatabaseError $first = null) => $execute($session);
        }
        return function (?float $deadline = null, ?DatabaseError $first = null) use (
            $db, $name, $session, $verb, $writeSeconds, $execute, $keepZero, $capMetadata, $optionLockSeconds
        ) {
            $on = $session ?? self::pinForBrackets($db, $name);
            $operation = static fn () => $execute($on);
            if ($optionLockSeconds !== null) {
                $seconds = $deadline === null ? $optionLockSeconds : (int) floor($deadline - hrtime(true) / 1e9);
                if ($seconds < 1 && $first !== null) {
                    throw $first;
                }
                return $this->limits->capOptionWait($db, $on, $seconds, $verb !== 'SELECT', $operation);
            }
            if ($writeSeconds !== null) {
                $operation = fn () => $this->limits->capStatementTime($db, $on, $writeSeconds, $operation);
            }
            if ($keepZero) {
                // The plain runner also keeps zero ids (section 6.12).
                $operation = fn () => $this->limits->keepZeroIds($db, $on, $operation);
            }
            if ($capMetadata) {
                $operation = fn () => $this->limits->capMetadataWait($db, $on, $verb, $operation);
            }
            return $operation();
        };
    }

    /**
     * Bound a lock-wait replay on the connection that sent the first read.
     *
     * @template T
     * @param callable(?NativeSession): T $execute
     * @return T
     */
    public function replayReadWithLockBudget(
        object $db, string $name, string $verb, callable $execute, float $deadline, DatabaseError $first
    ) {
        $seconds = (int) floor($deadline - hrtime(true) / 1e9);
        if ($seconds < 1) {
            throw $first;
        }
        $on = self::pinForBrackets($db, $name, true);
        $operation = static fn () => $execute($on);
        if ($on !== null && !StatementLimits::hasMetadataWait($verb)) {
            $operation = static function () use ($on, $name, $execute) {
                $scope = WordPressScope::transaction($on, $name);
                try {
                    return MysqliReports::disconnectGuard($on->handle(), $name, static fn () => $execute(null));
                } finally {
                    $scope->close();
                }
            };
        }
        return $this->limits->capMetadataWait($db, $on, $verb, $operation, $seconds);
    }

    private static function pinForBrackets(object $db, string $name, bool $current = false): ?NativeSession
    {
        try {
            return $current ? new NativeSession($db, $name) : NativeSession::pin($db, $name);
        } catch (DatabaseError $error) {
            if ($error->getCode() === 'DATABASE_TRANSACTION_UNSUPPORTED') {
                return null;
            }
            throw $error;
        }
    }
}
