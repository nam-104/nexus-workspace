<?php

namespace App\Shared\MultiTenancy;

use App\Shared\Contracts\TenantLister;
use App\Shared\Contracts\TenantResolver;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Runs work once for each tenant: scheduled tasks and console commands that are not triggered by one tenant.
 *
 * Each tenant gets its own TenantContext::run (one transaction, container and database session set, everything
 * removed afterwards), so the work of a tenant that fails is rolled back and the next tenant starts clean. While a
 * tenant runs, its id is in every log line. A failure is reported and recorded, and by default the remaining tenants
 * still run: one broken tenant must not stop the schedule for all the others. With $failFast the first failure stops
 * the run and the tenants not yet reached are listed as skipped.
 *
 * It refuses to start inside a tenant context, because the work of one tenant must never run inside another's.
 */
final class TenantRunner
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantLister $lister,
        private readonly TenantResolver $tenants,
    ) {}

    /**
     * @param  Closure(string): mixed  $callback  receives the tenant id; runs inside that tenant's context
     * @param  list<string>|null  $only  run just these tenants (they must be ACTIVE) instead of all of them
     */
    public function runForEach(Closure $callback, bool $failFast = false, ?array $only = null): TenantRunResult
    {
        $current = $this->context->current();

        if ($current !== null) {
            throw new LogicException("Work for each tenant cannot start inside the context of tenant {$current}.");
        }

        if ($only !== null) {
            foreach ($only as $id) {
                if (! Str::isUuid($id)) {
                    throw new InvalidArgumentException('A tenant to run for must be given as a UUID.');
                }
            }

            $only = array_values(array_unique(array_map('strtolower', $only)));
        }

        $succeeded = [];
        $failed = [];
        $skipped = [];
        $stopped = false;

        foreach ($only ?? $this->lister->activeTenantIds() as $tenantId) {
            if ($stopped) {
                $skipped[] = $tenantId;

                continue;
            }

            // The list may be a little old by the time a tenant is reached.
            if ($this->tenants->activeIdById($tenantId) === null) {
                if ($only === null) {
                    $skipped[] = $tenantId;
                } else {
                    $failed[$tenantId] = new RuntimeException('The tenant is not active.');
                    $stopped = $failFast;
                }

                continue;
            }

            try {
                $this->runFor($tenantId, $callback);
                $succeeded[] = $tenantId;
            } catch (Throwable $e) {
                // Already reported by runFor(), inside the tenant's log context.
                $failed[$tenantId] = $e;
                $stopped = $failFast;
            }
        }

        return new TenantRunResult($succeeded, $failed, $skipped, $stopped);
    }

    /**
     * @param  Closure(string): mixed  $callback
     */
    private function runFor(string $tenantId, Closure $callback): void
    {
        $shared = Log::sharedContext();
        Log::shareContext(['tenant_id' => $tenantId]);

        try {
            $this->context->run($tenantId, function () use ($callback, $tenantId): void {
                $callback($tenantId);
            });
        } catch (Throwable $e) {
            // Reported here, while the tenant is still in the log context, so the report names the tenant.
            report($e);

            throw $e;
        } finally {
            Log::flushSharedContext();
            Log::withoutContext(['tenant_id']);

            if ($shared !== []) {
                Log::shareContext($shared);
            }
        }
    }
}
