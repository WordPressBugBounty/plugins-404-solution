<?php
/** Request entry point for the shared runtime jobs. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronJob;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Database;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledLog;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledOutbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledSurvey;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\DisabledLocks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\SiteTableDrop;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\Uninstall;
use Throwable;

/** One shared runtime per plugin slug within the current PHP request. */
final class Runtime
{
    /** @var array<string, self> First boot result for each usable slug. */
    private static array $instances = [];

    private Capture $capture;
    private Log $log;
    private Outbox $outbox;
    private Survey $survey;
    private Database $database;
    private Locks $locks;
    private CronJob $cron;
    private ?Uninstall $uninstall = null;

    private function __construct(array $jobs, Locks $locks, CronJob $cron, ?Uninstall $uninstall = null)
    {
        $this->capture = $jobs['capture'];
        $this->log = $jobs['log'];
        $this->outbox = $jobs['sending'];
        $this->survey = $jobs['survey'];
        $this->database = $jobs['database'];
        $this->locks = $locks;
        $this->cron = $cron;
        $this->uninstall = $uninstall;
    }

    /** Validate raw configuration and return a disabled runtime if boot fails. */
    public static function boot(array $config): self
    {
        $slug = $config['slug'] ?? null;
        $slug = is_string($slug) && trim($slug) !== '' ? $slug : null;
        if ($slug !== null && isset(self::$instances[$slug])) {
            return self::$instances[$slug];
        }

        $assembly = new RuntimeJobs();
        try {
            $assembly->build(RuntimeConfig::fromArray($config));
            $runtime = new self($assembly->jobs(), $assembly->locks(), $assembly->cron(), $assembly->uninstall());
            $assembly->register();
        } catch (Throwable $cause) {
            $runtime = self::disabled();
            Diagnostic::write($cause instanceof ConfigError ? $cause : new ConfigError(
                'RUNTIME_BOOT_FAILED',
                $assembly->stage(),
                'The runtime could not boot.',
                'Check the job configuration and its callbacks.',
                $cause
            ));
        }

        if ($slug !== null) {
            self::$instances[$slug] = $runtime;
        }
        return $runtime;
    }

    /** The runtime a failed boot returns: every job is its disabled implementation, so plugin calls stay safe. */
    private static function disabled(): self
    {
        $log = new DisabledLog();
        $locks = new DisabledLocks();
        return new self([
            'capture' => new DisabledCapture(), 'log' => $log, 'sending' => new DisabledOutbox(),
            'survey' => new DisabledSurvey(), 'database' => new Runner(),
        ], $locks, new CronJob(null, $locks, $log));
    }

    /**
     * Test-only: drop the runtime booted for this slug, so the next boot builds new jobs from its own configuration.
     *
     * A WordPress request boots each plugin once, so boot keeps one runtime per slug for the whole PHP process. A test
     * process runs many tests, and the kept jobs carry their per-process state (such as the database job's once-only
     * warnings) from one test into the next. A plugin's test reset calls this with its slug before booting again.
     * It also forgets the slug's site-table registration. Production code never calls it. Forgetting a slug that was never booted does nothing.
     */
    public static function forgetForTests(string $slug): void
    {
        unset(self::$instances[$slug]);
        SiteTableDrop::forget($slug);
    }

    /** Access the error capture job. */
    public function capture(): Capture
    {
        return $this->capture;
    }

    /** Access the local log job. */
    public function log(): Log
    {
        return $this->log;
    }

    /** Access the sending job. */
    public function outbox(): Outbox
    {
        return $this->outbox;
    }

    /** Access the deactivation survey job. */
    public function survey(): Survey
    {
        return $this->survey;
    }

    /** Access checked database operations, including when runtime configuration is unavailable. */
    public function database(): Database
    {
        return $this->database;
    }

    /** Access session locks and cross-request leases when configured. */
    public function locks(): Locks
    {
        return $this->locks;
    }

    /** Access the cron job, including when runtime configuration is absent. */
    public function cron(): CronJob
    {
        return $this->cron;
    }

    /** Clear the plugin's scheduled hooks and transients during deactivation. */
    public function clearVolatile(bool $networkWide): void
    {
        if ($this->uninstall === null) {
            Diagnostic::write(new PackageError('UNINSTALL_CONFIG_MISSING', 'deactivation.uninstall',
                'The runtime has no uninstall inventory.', 'Check the uninstall configuration and runtime boot diagnostics.'));
            return;
        }
        $this->cron->stop();
        $this->uninstall->clearVolatile($networkWide);
    }
}
