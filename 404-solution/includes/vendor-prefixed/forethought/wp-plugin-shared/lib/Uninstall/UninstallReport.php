<?php
/** Collect structured outcomes from a standalone uninstall request. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class UninstallReport
{
    /** @var array<int, array{networkId: int, erased: list<string>, kept: list<string>, failure: ?string}> */
    public array $sites = [];
    /** @var array<int, string> Network cleanup outcome by network ID. */
    public array $networks = [];
    /** @var list<array{code: string, key: string}> */
    public array $failures = [];

    /** Whether any operation reported a failure, including a non-blocking callback. */
    public function succeeded(): bool
    {
        return $this->failures === [];
    }

    /** @internal Log once and retain the same safe fields for the caller. */
    public function recordFailure(PackageError $failure): void
    {
        $this->failures[] = ['code' => $failure->getCode(), 'key' => $failure->key];
        Diagnostic::write($failure);
    }
}
