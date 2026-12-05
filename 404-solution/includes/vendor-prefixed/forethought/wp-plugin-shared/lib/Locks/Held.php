<?php
/** Outcome of a named lock scope. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @template-covariant T = never */
final class Held
{
    private string $name;
    /** @var array{}|array{T} */
    private array $result;

    /**
     * @internal
     * @param array{}|array{T} $result The body's value in a one-element array, or an empty array on busy.
     */
    public function __construct(string $name, array $result)
    {
        $this->name = $name;
        $this->result = $result;
    }

    /** Whether the body ran under the lock. */
    public function acquired(): bool
    {
        return $this->result !== [];
    }

    /** @return T The body's value, including null when returned by the body. */
    public function value()
    {
        if ($this->result === []) {
            throw new PackageError('LOCK_NOT_ACQUIRED', \esc_html($this->name), 'The lock body did not run.',
                'Check Held::acquired() before reading the value.');
        }
        return $this->result[0];
    }
}
