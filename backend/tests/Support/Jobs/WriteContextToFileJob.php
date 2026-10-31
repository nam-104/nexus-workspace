<?php

namespace Tests\Support\Jobs;

use App\Shared\Infrastructure\Queue\TenantScopedJob;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Writes the context it ran in to a file, so a test can see what a separate worker process did.
 */
final class WriteContextToFileJob implements ShouldQueue, TenantScopedJob
{
    use Dispatchable, Queueable;

    public function __construct(public string $file) {}

    public function handle(): void
    {
        $session = DB::selectOne("select coalesce(current_setting('app.current_tenant_id', true), '') as tenant")?->tenant;

        file_put_contents($this->file, json_encode([
            'container' => app(TenantContext::class)->current(),
            'session' => $session,
            'pid' => getmypid(),
        ], JSON_THROW_ON_ERROR));
    }
}
