<?php
/** Request entry point for the shared runtime jobs. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture\CaptureSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronJob;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Database;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledLog;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledOutbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledSurvey;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\DisabledLocks;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\LocksSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\Runner as LocksRunner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\Outbox as SendingOutbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\SendingSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\Uninstall;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\UninstallSection;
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

    private function __construct(array $jobs, Locks $locks, CronJob $cron)
    {
        $this->capture = $jobs['capture'];
        $this->log = $jobs['log'];
        $this->outbox = $jobs['sending'];
        $this->survey = $jobs['survey'];
        $this->database = $jobs['database'];
        $this->locks = $locks;
        $this->cron = $cron;
    }

    /** Validate raw configuration and return a disabled runtime if boot fails. */
    public static function boot(array $config): self
    {
        $slug = $config['slug'] ?? null;
        $slug = is_string($slug) && trim($slug) !== '' ? $slug : null;
        if ($slug !== null && isset(self::$instances[$slug])) {
            return self::$instances[$slug];
        }

        $key = 'config';
        try {
            $validated = RuntimeConfig::fromArray($config);
            $key = 'log';
            $jobs['log'] = LogSection::job($validated);
            $key = 'sending';
            $jobs['sending'] = SendingSection::job($validated);
            $key = 'survey';
            $jobs[$key] = SurveySection::job($validated, $jobs['log'], $jobs['sending']);
            $key = 'capture';
            $jobs[$key] = CaptureSection::job($validated, $jobs['log'], $jobs['sending']);
            $key = 'database';
            $database = $validated->section($key);
            $jobs[$key] = new Runner(
                $database === null ? null : new DatabaseSection($database, $validated->tablePrefixMode()),
                $jobs['log'],
                $jobs['capture']
            );
            $key = 'locks';
            $section = $validated->section($key);
            $locksConfig = $section === null ? null : new LocksSection($section);
            $locks = $locksConfig === null ? new DisabledLocks() : new LocksRunner(
                $locksConfig, $jobs['database'], $jobs['log'], $jobs['capture']
            );
            $key = 'cron';
            $cronConfig = CronSection::fromRuntime($validated, $locksConfig);
            $outbox = $jobs['sending'] instanceof SendingOutbox ? $jobs['sending'] : null;
            if ($outbox !== null && $locksConfig !== null) {
                // Built after capture, which needs the outbox, so the outbox receives the locks it serializes with here.
                $outbox->serializeRegistrationWith($locks);
            }
            $cron = new CronJob($cronConfig, $validated->slug(), $locks, $jobs['log'], $outbox);
            $jobs[$key] = $cron;
            $key = 'uninstall';
            $uninstall = $validated->section($key) === null ? null : new Uninstall(new UninstallSection($validated, $cronConfig));
            $runtime = new self($jobs, $locks, $cron);
            $runtime->uninstall = $uninstall;
            foreach ($jobs as $key => $job) {
                $job->register();
            }
            if ($uninstall !== null) {
                $key = 'uninstall';
                $uninstall->register();
            }
        } catch (Throwable $cause) {
            $log = new DisabledLog();
            $locks = new DisabledLocks();
            $runtime = new self([
                'capture' => new DisabledCapture(), 'log' => $log, 'sending' => new DisabledOutbox(),
                'survey' => new DisabledSurvey(), 'database' => new Runner(),
            ], $locks, new CronJob(null, '', $locks, $log));
            Diagnostic::write($cause instanceof ConfigError ? $cause : new ConfigError(
                'RUNTIME_BOOT_FAILED',
                $key,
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

    /**
     * Test-only: drop the runtime booted for this slug, so the next boot builds new jobs from its own configuration.
     *
     * A WordPress request boots each plugin once, so boot keeps one runtime per slug for the whole PHP process. A test
     * process runs many tests, and the kept jobs carry their per-process state (such as the database job's once-only
     * warnings) from one test into the next. A plugin's test reset calls this with its slug before booting again.
     * Production code never calls it. Forgetting a slug that was never booted does nothing.
     */
    public static function forgetForTests(string $slug): void
    {
        unset(self::$instances[$slug]);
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
        if ($this->uninstall !== null) {
            $this->cron->stop();
            $this->uninstall->clearVolatile($networkWide);
        }
    }
}
