<?php

namespace Tests\Support\Jobs;

use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A tenant job that only records where it ran. The public `tenant_id` property is an attempt by the job itself to
 * name a tenant; it must have no effect.
 */
final class RecordingTenantJob implements ShouldQueue, TenantScopedJob
{
    use Dispatchable, Queueable;

    public function __construct(public string $label, public ?string $tenant_id = null) {}

    public function handle(): void
    {
        JobLog::record($this->label, 'handle');
    }
}
