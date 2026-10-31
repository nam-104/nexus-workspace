<?php

namespace Tests\Support\Jobs;

use App\Shared\Infrastructure\Queue\PlatformJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

final class RecordingPlatformJob implements PlatformJob, ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $label) {}

    public function handle(): void
    {
        JobLog::record($this->label, 'handle');
    }
}
