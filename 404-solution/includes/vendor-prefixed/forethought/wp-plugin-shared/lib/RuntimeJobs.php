<?php
/** Assemble the runtime's jobs from validated configuration, in the order they are built and registered. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\CaptureSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\ErrorCapture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronJob;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledLog;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledOutbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledSurvey;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\DisabledLocks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\LocksSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Runner as LocksRunner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\FileLog;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\Outbox as SendingOutbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\SendingSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey\Dialog;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey\Submission;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey\SurveySection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\SiteTableDrop;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\Uninstall;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\UninstallSection;

/**
 * The one place that turns each configured section into its job, so a section class only describes its configuration.
 *
 * A job whose section is absent becomes its disabled implementation. Every step names itself in `stage()` before it runs,
 * so the runtime can report which job failed when a step throws.
 *
 * @internal
 */
final class RuntimeJobs
{
    /** @var string The step that is running or ran last: `config` until `build()` starts, then the job's name. */
    private string $stage = 'config';

    /** @var array<string, Job> The jobs that register at boot, in build and registration order. */
    private array $jobs = [];

    private ?Locks $locks = null;
    private ?Uninstall $uninstall = null;

    /** Build every job from the validated configuration. */
    public function build(RuntimeConfig $config): void
    {
        $this->stage = 'log';
        $this->jobs['log'] = $this->logJob($config);
        $this->stage = 'sending';
        $this->jobs['sending'] = $this->sendingJob($config);
        $this->stage = 'survey';
        $this->jobs['survey'] = $this->surveyJob($config);
        $this->stage = 'capture';
        $this->jobs['capture'] = $this->captureJob($config);
        $this->stage = 'database';
        $this->jobs['database'] = $this->databaseJob($config);
        $this->stage = 'locks';
        $locksConfig = $config->section('locks') === null ? null : new LocksSection($config->section('locks'));
        $this->locks = $locksConfig === null ? new DisabledLocks() : new LocksRunner(
            $locksConfig, $this->jobs['database'], $this->jobs['log'], $this->jobs['capture']
        );
        $this->stage = 'cron';
        $cronConfig = CronSection::fromRuntime($config, $locksConfig);
        $this->jobs['cron'] = $this->cronJob($cronConfig, $locksConfig !== null);
        $this->stage = 'uninstall';
        $this->uninstall = $config->section('uninstall') === null ? null : new Uninstall(new UninstallSection($config, $cronConfig));
    }

    /** Register every job's hooks, then the uninstall inventory's. */
    public function register(): void
    {
        foreach ($this->jobs as $stage => $job) {
            $this->stage = $stage;
            $job->register();
        }
        if ($this->uninstall !== null) {
            $this->stage = 'uninstall';
            // The site-deletion filter may already be registered lean by the plugin's main file: this hands it the built inventory.
            SiteTableDrop::adopt($this->uninstall);
        }
    }

    /** The name of the job being built or registered, or of the last one that was: the key of a boot failure. */
    public function stage(): string
    {
        return $this->stage;
    }

    /** @return array<string, Job> The jobs keyed by name, in registration order. */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /** Session locks and cross-request leases, disabled when the locks section is absent. */
    public function locks(): Locks
    {
        return $this->locks;
    }

    /** The cron job, a no-op when the cron section is absent. */
    public function cron(): CronJob
    {
        return $this->jobs['cron'];
    }

    /** The uninstall inventory, or null when the uninstall section is absent. */
    public function uninstall(): ?Uninstall
    {
        return $this->uninstall;
    }

    private function logJob(RuntimeConfig $config): Job
    {
        $section = $config->section('log');
        return $section === null ? new DisabledLog() : new FileLog(LogSection::fromArray($section), new SystemClock());
    }

    private function sendingJob(RuntimeConfig $config): Job
    {
        $section = $config->section('sending');
        return $section === null ? new DisabledOutbox() : new SendingOutbox(SendingSection::fromArray($section), $config, new SystemClock());
    }

    private function surveyJob(RuntimeConfig $config): Job
    {
        $section = $config->section('survey');
        if ($section === null) {
            return new DisabledSurvey();
        }
        $survey = SurveySection::fromArray($section, $config->slug());
        $submission = new Submission($survey, $config, $this->jobs['sending'], $this->jobs['log'], new SystemClock());
        return new Dialog($survey, $config, $submission);
    }

    private function captureJob(RuntimeConfig $config): Job
    {
        $section = $config->section('capture');
        return $section === null ? new DisabledCapture()
            : new ErrorCapture(CaptureSection::fromArray($section), $config, $this->jobs['log'], $this->jobs['sending'], new SystemClock());
    }

    private function databaseJob(RuntimeConfig $config): Job
    {
        $section = $config->section('database');
        return new Runner(
            $section === null ? null : new DatabaseSection($section, $config->tablePrefixMode()),
            $this->jobs['log'],
            $this->jobs['capture']
        );
    }

    private function cronJob(?CronSection $cronConfig, bool $locksConfigured): CronJob
    {
        $outbox = $this->jobs['sending'] instanceof SendingOutbox ? $this->jobs['sending'] : null;
        if ($outbox !== null && $locksConfigured) {
            // Built after capture, which needs the outbox, so the outbox receives the locks it serializes with here.
            $outbox->serializeRegistrationWith($this->locks);
        }
        return new CronJob($cronConfig, $this->locks, $this->jobs['log'], $outbox);
    }
}
