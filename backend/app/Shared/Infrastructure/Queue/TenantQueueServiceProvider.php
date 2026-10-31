<?php

namespace App\Shared\Infrastructure\Queue;

use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Connects the queue to the tenant context in both directions:
 * - at dispatch, the tenant of the running context is written into the payload (`tenant_id`, also inside `data`,
 *   which is what the failed() hook receives); a tenant-scoped job cannot be dispatched without a context;
 * - at the worker, TenantAwareCallQueuedHandler replaces Laravel's handler and restores that tenant.
 */
class TenantQueueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CallQueuedHandler::class, TenantAwareCallQueuedHandler::class);
    }

    public function boot(): void
    {
        // Laravel keeps these hooks in a static list that the test case empties after every test, so the hook is
        // registered on every boot; the callback reads the container through app() and needs no state of its own.
        Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
            $tenantId = app(TenantContext::class)->current();
            // While the hooks run, Laravel still holds the job object here (it is serialized afterwards).
            $command = $payload['data']['commandName'] ?? null;
            $class = is_object($command) ? $command::class : (is_string($command) ? $command : null);

            if ($tenantId === null) {
                if ($class !== null && is_subclass_of($class, TenantScopedJob::class)) {
                    throw new TenantContextNotFoundException("The job {$class} needs a tenant context to be dispatched.");
                }

                return [];
            }

            if (! Str::isUuid($tenantId)) {
                throw new InvalidArgumentException('The tenant id of the context is not a UUID.');
            }

            $tenantId = strtolower($tenantId);

            return [
                'tenant_id' => $tenantId,
                'data' => [...(array) ($payload['data'] ?? []), 'tenant_id' => $tenantId],
            ];
        });
    }
}
