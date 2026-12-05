<?php
/** Run one database operation and apply the configured failure policy. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError as Kind;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;
use Throwable;

/** @internal */
final class StatementRunner
{
    public ?NoticeBoard $notices = null;
    private ?DatabaseSection $config;
    private ?Recovery $recovery = null;
    private StatementLimits $limits;
    private ?Reporting $reporting = null;
    private array $pending = [];

    /** Bind the configured policies or run without side effects when the section is absent. */
    public function __construct(?DatabaseSection $config, ?Log $log, ?Capture $capture)
    {
        $this->config = $config;
        if ($config === null || $log === null || $capture === null) {
            $this->limits = new StatementLimits();
            return;
        }
        $state = new TransientState($config->stateKey);
        $this->notices = new NoticeBoard($state, new SystemClock(), $config->notices);
        $this->limits = new StatementLimits($state);
        $this->recovery = new Recovery($config, $state, $this->notices, $this->limits, $log);
        $this->reporting = new Reporting($log, $capture);
    }

    /**
     * Run a row-producing statement and project its checked result.
     *
     * @template T
     * @param callable(list<array<string, mixed>>): T $project
     * @return T
     */
    public function read(string $name, string $sql, array $values, ?NativeSession $session, callable $project)
    {
        $options = new StatementOptions('read', $values, $this->config->safetyNetSeconds ?? null);
        $db = WpdbConnection::current($name);
        if ($options->primary) {
            WpdbConnection::preferPrimary($db);
        }
        $seconds = $this->reporting === null ? null : $options->seconds;
        [$wrapped, $mariaDb] = $this->limits->readSql($db, $sql, $seconds, $session);
        $execute = static function (string $statement) use ($db, $name, $options, $session, $project) {
            $result = $session === null
                ? WpdbConnection::query($db, $name, $statement, $options->expect !== [] || $options->fallback !== null)
                : $session->query($name, $statement);
            return $project($result['rows']);
        };
        return $this->run($db, $options, fn () => $execute($wrapped), $sql, $session, $mariaDb ? fn () => $execute($sql) : null);
    }

    /** Detect the server version on the connection used for primary reads. */
    public function version(?NativeSession $session): string
    {
        $db = WpdbConnection::current('database.version');
        WpdbConnection::preferPrimary($db);
        return $this->limits->version($db, $session);
    }

    /** Run a direct DML or DDL statement and harvest its success result. */
    public function write(string $name, string $sql, StatementOptions $options, ?NativeSession $session): WriteResult
    {
        $db = WpdbConnection::current($name);
        $execute = static fn (): WriteResult => $session === null
            ? WpdbConnection::query($db, $name, $sql)['write'] : $session->query($name, $sql)['write'];
        $seconds = $options->seconds;
        $operation = $seconds === null ? $execute : fn (): WriteResult => $this->limits->capStatementTime($db, $session, $seconds, $execute);
        $result = $this->run($db, $options, $operation, $sql, $session);
        if ($session !== null) {
            $session->markWrite();
        } elseif ($this->notices !== null) {
            $this->notices->clearWriteBlocks();
        }
        return $result;
    }

    /**
     * Preserve a WordPress API call's own result and detect SQL failures from its scope.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function call(string $name, callable $operation, array $values, ?NativeSession $session = null)
    {
        $options = new StatementOptions('call', $values);
        $db = WpdbConnection::current($name);
        $execute = static fn () => WpdbConnection::scope($db, $name, $operation);
        return $this->run($db, $options, $execute, null, $session);
    }

    /** Write deferred diagnostics only after the original native session is finished. */
    public function finishTransaction(bool $committed, bool $wrote = false, array $expect = []): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$db, $error, $statement, $fallback]) {
            if (!in_array($error->kind, $expect, true)) {
                $resolved = $fallback || ($committed && self::waitFailure($error));
                $this->record($db, $error, $statement, 1, $resolved, $fallback ? 'notice' : null);
            }
        }
        if ($committed && $wrote && $this->notices !== null) {
            $this->notices->clearWriteBlocks();
        }
    }

    /** Deadlocks and lock waits can be replayed after the transaction has rolled back. */
    public static function waitFailure(Kind $error): bool
    {
        return in_array($error->kind, [Kind::DEADLOCK, Kind::LOCK_WAIT_TIMEOUT], true);
    }

    /** Back off once before each permitted replay. */
    public static function backoff(): void
    {
        usleep(random_int(50000, 100000));
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(): T)|null $unwrapped
     * @return T
     */
    private function run(
        object $db, StatementOptions $options, callable $operation, ?string $sql, ?NativeSession $session, ?callable $unwrapped = null
    ) {
        $verb = $sql === null ? '' : Reporting::verb($sql);
        if (!in_array($verb, Runner::DDL, true) && !StatementLimits::hasMetadataWait($verb)) {
            // An explicit DDL flag also covers opaque calls and SQL whose verb cannot be recognized.
            $verb = $options->ddl ? 'ALTER' : '';
        }
        if (StatementLimits::keepsZeroIds($verb)) {
            // Innermost wrapper, and independent of reporting: the plain runner must keep zero ids too (section 6.12).
            $operation = fn () => $this->limits->keepZeroIds($db, $session, $operation);
        }
        if ($this->reporting !== null && $verb !== '') {
            $operation = fn () => $this->limits->capMetadataWait($db, $session, $verb, $operation);
            if ($unwrapped !== null) {
                $unwrapped = fn () => $this->limits->capMetadataWait($db, $session, $verb, $unwrapped);
            }
        }
        try {
            return $operation();
        } catch (DatabaseError $error) {
            $this->assignOwnership($db, $error);
            if ($session !== null) {
                $session->observeFailure($error);
            }
            if ($this->reporting === null || in_array($error->kind, $options->expect, true)) {
                throw $error;
            }
            $statement = Reporting::statement($sql);
            if ($error->kind === Kind::TIMEOUT && $options->fallback !== null) {
                return $this->fallback($db, $error, $statement, 1, $options->fallback, $session);
            }
            if ($session !== null) {
                $this->pending[] = [$db, $error, $statement, false];
                throw $error;
            }
            $rejected = $unwrapped !== null && StatementLimits::wrapperRejected($error);
            if ($rejected) {
                return $this->replay($db, $error, $statement, $options, $unwrapped, true);
            }
            if ($this->canRetry($db, $error, $options)) {
                return $this->replay($db, $error, $statement, $options, $operation);
            }
            $this->record($db, $error, $statement, 1, false);
            throw $error;
        }
    }

    private function canRetry(object $db, DatabaseError $error, StatementOptions $options): bool
    {
        try {
            if (self::waitFailure($error)) {
                self::backoff();
                return true;
            }
            if ($error->kind === Kind::CONNECTION_LOST || $error->kind === Kind::OUT_OF_SYNC) {
                return $options->idempotent && ($error->kind === Kind::CONNECTION_LOST
                    ? WpdbConnection::reconnect($db) : WpdbConnection::drain($db));
            }
            return $this->recovery->attempt($db, $error);
        } catch (Throwable $recoveryFailure) {
            Diagnostic::write(new \ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError(
                'DATABASE_RETRY_PREPARATION_FAILED', $error->key, 'Could not prepare the database retry.',
                'Check the database connection and pending results.', $recoveryFailure
            ));
            return false;
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function replay(
        object $db, DatabaseError $first, array $statement, StatementOptions $options, callable $operation, bool $wrapper = false
    ) {
        try {
            if ($options->primary) {
                WpdbConnection::preferPrimary($db);
            }
            $value = $operation();
        } catch (DatabaseError $next) {
            $this->assignOwnership($db, $next);
            if (!in_array($next->kind, $options->expect, true)) {
                if ($next->kind === Kind::TIMEOUT && $options->fallback !== null) {
                    return $this->fallback($db, $next, $statement, 2, $options->fallback, null);
                }
                $this->record($db, $next, $statement, 2, false);
            }
            throw $next;
        }
        if ($wrapper) {
            $this->limits->rejectMariaDbWrapper();
        }
        $this->record($db, $first, $statement, 2, true, $wrapper ? 'warning' : null);
        return $value;
    }

    /** @return mixed */
    private function fallback(
        object $db, DatabaseError $error, array $statement, int $attempt, callable $fallback, ?NativeSession $session
    ) {
        $recovered = false;
        try {
            $value = $fallback();
            $recovered = true;
            return $value;
        } finally {
            if ($session !== null) {
                $this->pending[] = [$db, $error, $statement, $recovered];
            } else {
                $this->record($db, $error, $statement, $attempt, $recovered, $recovered ? 'notice' : null);
            }
        }
    }

    private function assignOwnership(object $db, DatabaseError $error): void
    {
        if ($this->recovery !== null && $error->kind === Kind::MISSING_TABLE) {
            $error->infrastructure = !$this->recovery->owns($db, $error);
        }
    }

    private function record(
        object $db, DatabaseError $error, array $statement, int $attempt, bool $recovered, ?string $level = null
    ): void {
        if (!$recovered) {
            $this->recovery->notice($db, $error);
        }
        $this->reporting->record($error, $statement, $this->limits->version($db), $attempt, $recovered, $level);
    }
}
