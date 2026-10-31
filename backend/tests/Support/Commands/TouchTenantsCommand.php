<?php

namespace Tests\Support\Commands;

use App\Shared\Infrastructure\Console\ForEachTenantOptions;
use App\Shared\Infrastructure\Console\RunsForEachTenant;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Jobs\JobLog;

/**
 * Test command: records the context each tenant ran in, writes a department, and can be told to fail for some tenants.
 */
final class TouchTenantsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'test:touch-tenants '.ForEachTenantOptions::SIGNATURE;

    protected $description = 'Test command that visits every tenant';

    /** @var list<string> tenants for which the command throws after writing */
    public static array $failFor = [];

    public function handle(): int
    {
        return $this->runForEachTenant(function (string $tenantId): void {
            JobLog::record($tenantId, 'visit');
            Log::info('visiting tenant');

            DB::table('departments')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => app(TenantContext::class)->current(),
                'name' => 'Touched',
                'code' => 'TOUCH',
            ]);

            if (in_array($tenantId, self::$failFor, true)) {
                throw new RuntimeException('this tenant failed on purpose');
            }
        });
    }
}
