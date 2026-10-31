<?php

namespace App\Shared\Infrastructure\Queue;

use App\Shared\MultiTenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Runs every queued job, and its failed() hook, inside the tenant that was recorded when it was dispatched.
 *
 * The worker resolves this class for each job (see TenantQueueServiceProvider), so the context is restored from the
 * payload, runs in one transaction (TenantContext::run) and is removed afterwards whether the job succeeds, throws
 * or fails: a long-lived worker never carries a tenant from one job to the next.
 */
class TenantAwareCallQueuedHandler extends CallQueuedHandler
{
    public function __construct(
        Dispatcher $dispatcher,
        Container $container,
        private readonly TenantContext $context,
    ) {
        parent::__construct($dispatcher, $container);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function call(Job $job, array $data)
    {
        $tenantId = $this->tenantIdOf($data);

        if ($tenantId === null) {
            if ($this->isTenantScoped($data)) {
                // Retrying cannot help: the payload will never gain a tenant.
                $job->fail(new TenantJobWithoutTenantException('The job is tenant-scoped but its payload has no tenant.'));

                return;
            }

            $this->assertNoContext();
            parent::call($job, $data);

            return;
        }

        $this->inTenant($tenantId, fn () => parent::call($job, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function failed(array $data, $e, string $uuid, ?Job $job = null)
    {
        $tenantId = $this->tenantIdOf($data);

        if ($tenantId === null) {
            if ($this->isTenantScoped($data)) {
                // Its failed() hook would run without a tenant; leave a trace instead of guessing one.
                Log::error('A tenant-scoped job failed without a tenant in its payload; its failed() hook was not run.', ['job' => $data['commandName'] ?? null]);

                return;
            }

            parent::failed($data, $e, $uuid, $job);

            return;
        }

        $this->inTenant($tenantId, fn () => parent::failed($data, $e, $uuid, $job));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function tenantIdOf(array $data): ?string
    {
        $tenantId = $data['tenant_id'] ?? null;

        if ($tenantId === null) {
            return null;
        }

        if (! is_string($tenantId) || ! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('The tenant of the job payload is not a UUID.');
        }

        return strtolower($tenantId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isTenantScoped(array $data): bool
    {
        $command = $data['commandName'] ?? null;

        return is_string($command) && is_subclass_of($command, TenantScopedJob::class);
    }

    private function assertNoContext(): void
    {
        $current = $this->context->current();

        if ($current !== null) {
            throw new LogicException("A job without a tenant is about to run inside the context of tenant {$current}.");
        }
    }

    private function inTenant(string $tenantId, Closure $run): void
    {
        $this->context->run($tenantId, function () use ($run): void {
            $run();
        });
    }
}
