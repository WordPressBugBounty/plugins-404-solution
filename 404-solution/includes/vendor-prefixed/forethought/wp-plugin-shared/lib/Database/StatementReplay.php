<?php
/** Decide what a failed statement does next: fail, replay, fall back, and what to report. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError as Kind;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class StatementReplay
{
    private ?NoticeBoard $notices;
    private ?Recovery $recovery;
    private ?Reporting $reporting;
    private SessionLimits $limits;
    private ServerVersion $version;
    private array $pending = [];

    /** Without a reporting sink the policy only classifies; nothing is retried or reported. */
    public function __construct(
        ?NoticeBoard $notices, ?Recovery $recovery, ?Reporting $reporting, SessionLimits $limits, ServerVersion $version
    ) {
        $this->notices = $notices;
        $this->recovery = $recovery;
        $this->reporting = $reporting;
        $this->limits = $limits;
        $this->version = $version;
    }

    /** Whether failures are reported and recovered. */
    public function configured(): bool
    {
        return $this->reporting !== null;
    }

    /**
     * Resolve a failed first attempt: return the replayed or fallback value, or throw the failure that stands.
     *
     * @return mixed
     */
    public function recover(DatabaseError $error, StatementCall $call)
    {
        $db = $call->db;
        $options = $call->options;
        $this->assignOwnership($db, $error);
        if ($call->session !== null) {
            $call->session->observeFailure($error);
        } elseif ($error->kind === Kind::CONNECTION_LOST) {
            // Retried or not, the rest of the request must not be handed the dead link.
            RoutingDropIn::discardLostLinks($db);
        }
        if ($this->reporting === null || in_array($error->kind, $options->expect, true)) {
            throw $error;
        }
        $statement = Reporting::statement($call->sql);
        if ($error->kind === Kind::TIMEOUT && $options->fallback !== null) {
            return $this->fallback($db, $error, $statement, 1, $options->fallback, $call->session);
        }
        if ($call->session !== null) {
            $this->pending[] = [$db, $error, $statement, false];
            throw $error;
        }
        if ($call->unwrapped !== null && StatementLimits::wrapperRejected($error)) {
            return $this->replay($call, $error, $statement, $call->unwrapped, true);
        }
        if (!$this->canRetry($call, $error)) {
            $this->record($db, $error, $statement, 1, false);
            throw $error;
        }
        if ($call->budgeted !== null && $error->kind === Kind::LOCK_WAIT_TIMEOUT) {
            $budgeted = $call->budgeted;
            return $this->replay($call, $error, $statement, static fn () => $budgeted($error), false, false);
        }
        return $this->replay($call, $error, $statement, $call->operation);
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

    private function canRetry(StatementCall $call, DatabaseError $error): bool
    {
        try {
            if (self::waitFailure($error)) {
                self::backoff();
                return true;
            }
            if ($error->kind === Kind::CONNECTION_LOST || $error->kind === Kind::OUT_OF_SYNC) {
                return $call->options->idempotent && ($error->kind === Kind::CONNECTION_LOST
                    ? WpdbConnection::reconnect($call->db, $call->sql) : PendingResults::drain($call->db));
            }
            return $this->recovery->attempt($call->db, $error);
        } catch (Throwable $recoveryFailure) {
            Diagnostic::write(new PackageError(
                'DATABASE_RETRY_PREPARATION_FAILED', $error->key, 'Could not prepare the database retry.',
                'Check the database connection and pending results.', $recoveryFailure
            ));
            return false;
        }
    }

    /**
     * @param callable(?float=, ?DatabaseError=): mixed $operation
     * @return mixed
     */
    private function replay(
        StatementCall $call, DatabaseError $first, array $statement, callable $operation, bool $wrapper = false,
        bool $refreshPrimary = true
    ) {
        $db = $call->db;
        $options = $call->options;
        try {
            if ($refreshPrimary && $options->primary) {
                WpdbConnection::preferPrimary($db);
            }
            $value = $operation($call->deadline, $first);
        } catch (DatabaseError $next) {
            if ($next === $first) {
                // Retry preparation used the remaining lock budget before a replay could be sent.
                $this->record($db, $first, $statement, 1, false);
                throw $first;
            }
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
        // A report never opens a routing drop-in's connection: with the server away, that connect can end the request.
        $version = RoutingDropIn::handles($db) && !RoutingDropIn::connected($db) ? '' : $this->version->read($db);
        $this->reporting->record($error, $statement, $version, $attempt, $recovered, $level);
    }
}
