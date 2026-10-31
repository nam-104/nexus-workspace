<?php

namespace App\Shared\MultiTenancy;

use Throwable;

/**
 * What TenantRunner::runForEach did: which tenants ran, which failed (and why), which were left out.
 */
final class TenantRunResult
{
    /**
     * @param  list<string>  $succeeded  tenants whose callback finished
     * @param  array<string, Throwable>  $failed  tenant id => what went wrong (its work was rolled back)
     * @param  list<string>  $skipped  tenants that were not run: no longer ACTIVE, or left after a fail-fast stop
     */
    public function __construct(
        public readonly array $succeeded,
        public readonly array $failed,
        public readonly array $skipped,
        public readonly bool $stoppedEarly,
    ) {}

    public function hasFailures(): bool
    {
        return $this->failed !== [];
    }
}
