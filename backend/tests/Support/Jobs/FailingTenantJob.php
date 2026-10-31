<?php

namespace Tests\Support\Jobs;

use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Throws while JobLog::$failTimes is above zero; records its failed() hook too.
 */
final class FailingTenantJob implements ShouldQueue, TenantScopedJob
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public int $backoff = 0;

    public function __construct(public string $label) {}

    public function handle(): void
    {
        JobLog::record($this->label, 'handle');

        if (JobLog::$failTimes > 0) {
            JobLog::$failTimes--;

            throw new RuntimeException('the job failed on purpose');
        }
    }

    public function failed(Throwable $e): void
    {
        JobLog::record($this->label, 'failed');
    }
}
