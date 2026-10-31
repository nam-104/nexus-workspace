<?php

namespace App\Shared\MultiTenancy;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Runs code "as" one tenant: sets the tenant for the application container (read by TenantScope and
 * BelongsToTenant) and for PostgreSQL row-level security (app.current_tenant_id), inside one transaction.
 *
 * set_config(..., true) only lives for the current transaction (outside one it is gone right after the
 * statement), so the transaction is part of the contract. Seeders, factories, commands and jobs use this;
 * the HTTP middleware sets the same two things for the request.
 */
class TenantContext
{
    /** Container key read by TenantScope and BelongsToTenant. */
    public const CONTAINER_KEY = 'current_tenant_id';

    public function __construct(
        private readonly Application $app,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * The tenant of the running context, or null when none is set.
     */
    public function current(): ?string
    {
        $id = $this->app->bound(self::CONTAINER_KEY) ? $this->app->make(self::CONTAINER_KEY) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $callback  receives the tenant id
     * @return T
     */
    public function run(string $tenantId, Closure $callback, ?string $connection = null): mixed
    {
        if (! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('The tenant id must be a UUID.');
        }

        $previous = $this->current();

        // Switching tenant inside another run() would leave the database setting of the inner tenant
        // behind after the inner call returns, so it is refused instead of risking a wrong tenant.
        if ($previous !== null && $previous !== $tenantId) {
            throw new LogicException("Cannot run as tenant {$tenantId} inside the context of tenant {$previous}.");
        }

        try {
            return $this->db->connection($connection)->transaction(function (ConnectionInterface $db) use ($tenantId, $callback) {
                $db->statement("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
                $this->app->instance(self::CONTAINER_KEY, $tenantId);

                return $callback($tenantId);
            });
        } finally {
            if ($previous === null) {
                $this->app->forgetInstance(self::CONTAINER_KEY);
            }
        }
    }
}
