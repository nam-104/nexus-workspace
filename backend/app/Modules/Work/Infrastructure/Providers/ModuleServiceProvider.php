<?php

namespace App\Modules\Work\Infrastructure\Providers;

use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Application\Activities\RecordActivity;
use App\Modules\Work\Events\CommentActivityRecorded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Listeners of the Work module.
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(ProjectActivityRecorded::class, [RecordActivity::class, 'ofProject']);
        Event::listen(CommentActivityRecorded::class, [RecordActivity::class, 'ofComment']);
    }
}
