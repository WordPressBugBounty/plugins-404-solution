<?php
/** Install the missed-cron recovery lifecycle for a plugin. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

final class CronJob implements Job
{
    private ?CronSection $config;
    private ?Rearm $rearm = null;
    private ?StallProof $proof = null;
    private ?RecoveryPass $pass = null;
    private array $events = [];
    private string $action;
    private ?string $endpointAdmission = null;
    private ?CronEventSource $eventSource = null;

    /** @internal Build an unregistered cron job, including a no-op when configuration is absent. */
    public function __construct(?CronSection $config, Locks $locks, Log $log, ?CronEventSource $eventSource = null)
    {
        $this->config = $config;
        $this->action = $config === null ? '' : $config->recoveryAction;
        if ($config !== null) {
            $this->events = $config->events;
            if ($eventSource !== null) {
                $this->eventSource = $eventSource;
                $this->events[] = $eventSource->cronEvent();
            }
            $this->proof = new StallProof($config->stallOption, $config->writeStall);
            $this->pass = new RecoveryPass($config, $this->proof, $locks, $log);
            $this->rearm = new Rearm($locks, $config->leaseRearm);
        }
    }

    /** @internal Keep intervals registered on every request and run the recovery policy at shutdown. */
    public function register(): void
    {
        if ($this->config === null) {
            return;
        }
        \add_filter('cron_schedules', [$this, 'schedules'], PHP_INT_MAX, 1);
        \add_action('init', [$this->proof, 'observeRequest'], 0, 0);
        DeclaredName::subscribe($this->config->subscribeRecovery, ['wp_ajax_' . $this->action, 'wp_ajax_nopriv_' . $this->action],
            [$this, 'acceptEndpoint'], 'cron.subscribeRecovery');
        \add_action('shutdown', [$this, 'onShutdown'], PHP_INT_MAX, 0);
    }

    /** @internal Leave cleared events unscheduled when deactivation finishes this request. */
    public function stop(): void
    {
        if ($this->config !== null) {
            \remove_action('shutdown', [$this, 'onShutdown'], PHP_INT_MAX);
            if ($this->eventSource !== null) {
                $this->eventSource->stopShutdownDrain();
            }
        }
    }

    /** Arm the declared recurring event for a hook when plugin work starts. */
    public function ensure(string $hook): void
    {
        if ($this->rearm === null) {
            return;
        }
        try {
            $events = array_filter($this->events, static fn (array $event): bool => $event['hook'] === $hook && $event['kind'] === 'recurring');
            $this->rearm->arm($events, true);
        } catch (Throwable $cause) {
            self::report('CRON_NOT_SCHEDULED', $hook, $cause);
        }
    }

    /** @internal Keep the existing interval when another component already registered its name. */
    public function schedules(array $existing): array
    {
        foreach ($this->config->schedules ?? [] as $name => $entry) {
            if (!array_key_exists($name, $existing)) {
                $existing[$name] = $entry;
            } elseif (EventStore::intervalSeconds($existing[$name]['interval'] ?? null) !== $entry['interval']) {
                Diagnostic::write(new PackageError('CRON_SCHEDULE_CONFLICT', $name, 'A different interval owns the cron schedule.',
                    'Give the declared interval a unique name.'));
            }
        }
        return $existing;
    }

    /** @internal Authorize only the signed public scope, then let the normal shutdown run it. */
    public function acceptEndpoint(): void
    {
        $this->endpointAdmission = 'none';
        try {
            if (RecoveryEndpoint::authentic($this->action)) {
                $this->endpointAdmission = 'public';
            }
        } catch (Throwable $cause) {
            self::report('CRON_LOOPBACK_AUTH_FAILED', $this->action, $cause);
        }
        if ($this->endpointAdmission === 'public') {
            // The caller is a visitor's page request, still open on cURL until it has this answer. The pass runs after it.
            AfterResponse::acknowledge(202);
            \wp_die('', '', ['response' => 202]);
        }
        \wp_send_json_error(null, 403);
    }

    /** @internal Keep plugin callbacks and store errors inside the shutdown boundary. */
    public function onShutdown(): void
    {
        if ($this->pass === null || $this->rearm === null) {
            return;
        }
        try {
            $kind = $this->requestKind();
            $events = $this->events;
            $admit = $this->config->admit ?? null;
            if ($admit !== null) {
                $events = $kind === 'none' ? [] : array_filter($events, static fn (array $event): bool =>
                    $admit($event['hook'], $kind, $event['args']) === true);
            }
        } catch (Throwable $cause) {
            self::report('CRON_ADMISSION_FAILED', 'shutdown', $cause);
            return;
        }
        if ($kind !== 'none') {
            try {
                $this->pass->run($events, $kind, $this->action);
            } catch (Throwable $cause) {
                self::report('CRON_RECOVERY_FAILED', 'shutdown', $cause);
            }
        }
        try {
            $this->rearm->check($events, $kind === 'admin');
        } catch (Throwable $cause) {
            self::report('CRON_REARM_FAILED', 'shutdown', $cause);
        }
    }

    private function requestKind(): string
    {
        if (\wp_doing_cron() || self::activeFlag('WP_CLI') || self::activeFlag('REST_REQUEST') || self::activeFlag('XMLRPC_REQUEST')) {
            return 'none';
        }
        if ($this->endpointAdmission !== null) {
            return $this->endpointAdmission;
        }
        if (\is_admin() || \wp_doing_ajax()) {
            // With a custom policy, admin identifies the request context. The callback authorizes each declaration.
            $capability = $this->config->capability;
            return $capability === null || \current_user_can($capability) ? 'admin' : 'none';
        }
        return 'front';
    }

    private static function activeFlag(string $flag): bool
    {
        return defined($flag) && (bool) constant($flag);
    }

    private static function report(string $code, string $key, Throwable $cause): void
    {
        Diagnostic::write(new PackageError($code, $key, 'Cron recovery could not finish the current operation.',
            'Check the cron declaration and the underlying error.', $cause));
    }
}
