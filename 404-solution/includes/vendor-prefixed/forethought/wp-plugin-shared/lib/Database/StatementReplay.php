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
        // Without a description to report, every path below still recovers and raises the failure but records nothing.
        $statement = $options->logErrors ? Reporting::statement($call->sql) : null;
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
            if ($error->kind === Kind::CONNECTION_LOST) {
                return $call->options->idempotent && WpdbConnection::reconnect($call->db, $call->sql);
            }
            if ($error->kind === Kind::OUT_OF_SYNC) {
                return ($call->options->idempotent || self::unsentInsert($call, $error)) && PendingResults::drain($call->db);
            }
            if ($call->options->skipRepair && in_array($error->kind, [Kind::MISSING_TABLE, Kind::TABLE_DAMAGED], true)) {
                return false;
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
     * Whether an INSERT that asked for it was refused by the driver before it was sent, so that sending it stores it once.
     * Driver error 2014 is raised by the client itself. A handle that exposes no number leaves the driver's text as the
     * evidence. The same kind from another statement that ran inside this one says nothing about this one.
     */
    private static function unsentInsert(StatementCall $call, DatabaseError $error): bool
    {
        // Options loaded before an update have no such property.
        return ($call->options->replayOutOfSync ?? false) && $error->key === $call->name && ($error->driverCode ?? 2014) === 2014;
    }

    /**
     * @param callable(?float=, ?DatabaseError=): mixed $operation
     * @return mixed
     */
    private function replay(
        StatementCall $call, DatabaseError $first, ?array $statement, callable $operation, bool $wrapper = false,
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
        object $db, DatabaseError $error, ?array $statement, int $attempt, callable $fallback, ?NativeSession $session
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

    /** Show the notice for a failure that stands, then report it unless its statement asked for no report. */
    private function record(
        object $db, DatabaseError $error, ?array $statement, int $attempt, bool $recovered, ?string $level = null
    ): void {
        if (!$recovered) {
            $this->recovery->notice($db, $error);
        }
        if ($statement === null) {
            return;
        }
        if (!$recovered && $error->kind === Kind::COLLATION_MISMATCH && $this->recovery->handles($error->kind)) {
            // The plugin's own repair answers for its schema; the statement still fails.
            $level = $level ?? 'warning';
        }
        if (!$recovered && $error->kind === Kind::MISSING_TABLE && $error->infrastructure && $this->recovery->unverified($db, $error)) {
            // The failure itself is unchanged, so a caller that logs only its own faults does not add a second report.
            $level = 'error';
        }
        // A report never opens a connection: with the server away, that connect ends the request in wp_die() or the
        // site's db-error.php, and the report is lost with it.
        $away = $error->kind === Kind::CONNECTION_LOST || (RoutingDropIn::handles($db) && !RoutingDropIn::connected($db));
        $version = $away ? $this->version->known($db) : $this->version->read($db);
        $this->reporting->record($error, $statement, $version, $attempt, $recovered, $level);
    }
}
