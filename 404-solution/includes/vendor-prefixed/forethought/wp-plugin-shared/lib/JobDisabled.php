<?php
/** Typed refusal of an operation that a disabled job cannot perform. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Lets callers distinguish a disabled job from a successful operation. */
final class JobDisabled extends PackageError
{
    /** Identify the job section that must be adopted to perform the operation. */
    public function __construct(string $job)
    {
        parent::__construct('JOB_DISABLED', $job, 'The runtime job is disabled.', 'Configure and enable this job before using it.');
    }
}
