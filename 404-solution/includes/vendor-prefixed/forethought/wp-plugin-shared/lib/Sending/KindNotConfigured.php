<?php
/** Typed refusal of an operation without a suitable outbox store. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** Identify the configured store required for an operation. */
final class KindNotConfigured extends PackageError
{
    /** Carry the configuration path for the missing or drain-only store. */
    public function __construct(string $kind)
    {
        parent::__construct(
            'KIND_NOT_CONFIGURED',
            'sending.stores.' . $kind,
            'This report kind has no store accepting the operation.',
            'Configure a store for the kind, using a bare kind with intake enabled for new reports.'
        );
    }
}
