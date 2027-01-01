<?php
/** Run one database operation and apply the configured failure policy. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use Closure;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;

/** @internal */
final class StatementRunner
{
    public ?NoticeBoard $notices = null;
    public StatementReplay $replay;
    private ?DatabaseSection $config;
    private SessionLimits $limits;
    private ServerVersion $version;
    private StatementAttempt $attempts;

    /**
     * Bind the configured policies or run without side effects when the section is absent.
     *
     * @param Database|null $plain The unconfigured runner that sends recovery's own statements.
     */
    public function __construct(?DatabaseSection $config, ?Log $log, ?Capture $capture, ?Database $plain = null)
    {
        $this->config = $config;
        $this->version = new ServerVersion();
        $configured = $config !== null && $log !== null && $capture !== null && $plain !== null;
        $state = $configured ? new TransientState($config->stateTransient, $config->writeState) : null;
        $this->limits = new SessionLimits($this->version, $state);
        $this->attempts = new StatementAttempt($this->limits, $configured);
        $recovery = $reporting = null;
        if ($configured) {
            $clock = new SystemClock();
            $this->notices = new NoticeBoard($state, $clock, $config->notices);
            $cooldowns = new RecoveryCooldowns($config->stateKey, $clock, $plain);
            $recovery = new Recovery($config, $cooldowns, $this->notices, $this->limits, $log);
            $reporting = new Reporting($log, $capture);
        }
        $this->replay = new StatementReplay($this->notices, $recovery, $reporting, $this->limits, $this->version);
    }

    /**
     * Run a row-producing statement and project its checked result.
     *
     * @template T
     * @param callable(list<array<string, mixed>>): T $project
     * @return T
     */
    public function read(
        string $name, string $sql, array $values, ?NativeSession $session, callable $project, bool $optionRow = false
    ) {
        $safetyNet = $this->config->safetyNetSeconds ?? null;
        $options = new StatementOptions('read', $values, $safetyNet);
        $options->optionLockSeconds = $optionRow ? $safetyNet : null;
        $db = WpdbConnection::current($name);
        if ($options->primary) {
            WpdbConnection::preferPrimary($db);
        }
        $seconds = $this->replay->configured() ? $options->seconds : null;
        [$wrapped, $mariaDb] = $this->limits->readSql($db, $sql, $seconds, $session, $options->optionLockSeconds === null);
        $quiet = $options->expect !== [] || $options->fallback !== null || !$options->logErrors;
        $execute = static function (string $statement, ?NativeSession $on) use ($db, $name, $quiet, $project) {
            $result = $on === null
                ? WpdbConnection::query($db, $name, $statement, $quiet)
                : $on->query($name, $statement);
            return $project($result['rows']);
        };
        return $this->run($db, $name, $options, static fn (?NativeSession $on) => $execute($wrapped, $on), $sql, $session,
            $mariaDb ? static fn (?NativeSession $on) => $execute($sql, $on) : null, null, $optionRow ? null : $safetyNet);
    }

    /** Detect the server version, optionally directing a drop-in to the writer first. */
    public function version(?NativeSession $session, bool $primary): string
    {
        $db = WpdbConnection::current('database.version');
        if ($primary) {
            WpdbConnection::preferPrimary($db);
        }
        return $this->version->read($db, $session);
    }

    /**
     * Run a direct DML or DDL statement and harvest its success result.
     *
     * @param string|null $optionTable The options table when $sql is an option-row mutation, which runs inside the
     *                                 option lock budget and is refused before sending if the writer cannot take it.
     */
    public function write(
        string $name, string $sql, StatementOptions $options, ?NativeSession $session, ?string $optionTable = null
    ): WriteResult {
        $options->optionLockSeconds = $optionTable !== null ? $this->config->safetyNetSeconds ?? null : null;
        $db = WpdbConnection::current($name);
        $send = static fn (?NativeSession $on): array => $on === null
            ? WpdbConnection::query($db, $name, $sql, !$options->logErrors) : $on->query($name, $sql);
        // A refusal is the attempt's value, not its failure, so recovery, reporting and replay never see it.
        $execute = $optionTable === null ? $send
            : static fn (?NativeSession $on) => OptionPacket::refusal($db, $name, $sql, $optionTable, $on) ?? $send($on);
        $result = $this->run($db, $name, $options, $execute, $sql, $session, null, $options->seconds);
        if ($result instanceof DatabaseError) {
            throw $result;
        }
        // A write that stored nothing says nothing about the storage. A clean schema statement does, and has no row count.
        if (TransactionRules::changedSchema($sql, $options->ddl, $result['rows']) || ($result['confirmed'] ?? false)) {
            if ($session !== null) {
                $session->markWrite();
            } elseif ($this->notices !== null) {
                $this->notices->clearWriteBlocks();
            }
        }
        return $result['write'];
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
        $execute = static function (?NativeSession $on) use ($db, $name, $operation, $session) {
            // A transaction's call is already guarded by the transaction.
            if ($on === null || $session !== null) {
                return WpdbConnection::scope($db, $name, $operation);
            }
            $scope = WordPressScope::ddl($on, $name);
            try {
                $result = WpdbConnection::scope($db, $name,
                    static fn () => MysqliReports::disconnectGuard($on->handle(), $name, $operation));
                if ($scope !== null) {
                    // Read wpdb's diagnostics before the probe can clear the driver's last error.
                    $on->probe($db, $name);
                }
                return $result;
            } finally {
                if ($scope !== null) {
                    $scope->close();
                }
            }
        };
        return $this->run($db, $name, $options, $execute, null, $session);
    }

    /**
     * @template T
     * @param callable(?NativeSession): T $execute
     * @param (callable(?NativeSession): T)|null $unwrapped
     * @return T
     */
    private function run(
        object $db, string $name, StatementOptions $options, callable $execute, ?string $sql, ?NativeSession $session,
        ?callable $unwrapped = null, ?int $writeSeconds = null, ?int $readLockSeconds = null
    ) {
        $variables = $sql !== null && StatementLimits::readsOnlyVariables($sql);
        $verb = $sql === null || $variables ? '' : Reporting::verb($sql);
        if ($options->ddl && !StatementLimits::hasMetadataWait($verb)) {
            // An explicit DDL flag also covers opaque calls and SQL whose verb cannot be recognized.
            $verb = 'ALTER';
        }
        $budget = $options->optionLockSeconds;
        $operation = $this->attempts->build($db, $name, $session, $verb, $writeSeconds, $execute, $budget);
        $call = new StatementCall($db, $options, $sql, $session, Closure::fromCallable($operation));
        $call->name = $name;
        if ($unwrapped !== null) {
            $call->unwrapped = Closure::fromCallable($this->attempts->build($db, $name, $session, $verb, null, $unwrapped, $budget));
        }
        $call->deadline = $budget === null ? null : hrtime(true) / 1e9 + $budget;
        if ($readLockSeconds !== null && $this->replay->configured() && $session === null && !$variables
            && !StatementLimits::hasExclusiveMetadataWait($verb)) {
            $readDeadline = hrtime(true) / 1e9 + $readLockSeconds;
            $call->budgeted = fn (DatabaseError $first) => $this->attempts->replayReadWithLockBudget(
                $db, $name, $verb, $execute, $readDeadline, $first
            );
        }
        try {
            return $operation();
        } catch (DatabaseError $error) {
            return $this->replay->recover($error, $call);
        }
    }
}
