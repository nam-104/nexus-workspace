<?php

namespace App\Shared\Infrastructure\Console;

use App\Shared\MultiTenancy\TenantRunner;
use Closure;
use Illuminate\Console\Command;
use InvalidArgumentException;
use LogicException;

/**
 * For console commands that do work once per tenant. The command adds ForEachTenantOptions::SIGNATURE to its signature and
 * calls runForEachTenant() from handle():
 *
 *     protected $signature = 'reports:build '.ForEachTenantOptions::SIGNATURE;
 *
 *     public function handle(): int
 *     {
 *         return $this->runForEachTenant(fn (string $tenantId) => ...);
 *     }
 *
 * Every tenant runs in its own context (TenantRunner). The exit code is non-zero when any tenant failed or was named
 * but is not active, so a scheduler or a deployment notices.
 *
 * @phpstan-require-extends Command
 */
trait RunsForEachTenant
{
    /**
     * @param  Closure(string): mixed  $callback
     */
    protected function runForEachTenant(Closure $callback): int
    {
        /** @var list<string> $only */
        $only = array_values(array_filter((array) $this->option('tenant'), 'is_string'));

        try {
            $result = app(TenantRunner::class)->runForEach($callback, (bool) $this->option('fail-fast'), $only === [] ? null : $only);
        } catch (InvalidArgumentException|LogicException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Tenants: %d succeeded, %d failed, %d skipped%s.',
            count($result->succeeded),
            count($result->failed),
            count($result->skipped),
            $result->stoppedEarly ? ' (stopped at the first failure)' : '',
        ));

        foreach ($result->failed as $tenantId => $error) {
            $this->components->error("Tenant {$tenantId}: ".$error::class.': '.$error->getMessage());
        }

        return $result->hasFailures() ? self::FAILURE : self::SUCCESS;
    }
}
