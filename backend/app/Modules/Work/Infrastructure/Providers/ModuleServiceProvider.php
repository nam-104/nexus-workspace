<?php

namespace App\Modules\Work\Infrastructure\Providers;

use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Application\Activities\RecordActivity;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Modules\Work\Presentation\Console\PurgeOrphanFilesCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Listeners, rate limits and commands of the Work module.
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(ProjectActivityRecorded::class, [RecordActivity::class, 'ofProject']);
        Event::listen(CommentActivityRecorded::class, [RecordActivity::class, 'ofComment']);

        // One person's uploads, wherever they go.
        RateLimiter::for('attachment-uploads', fn (Request $request) => Limit::perMinute((int) config('attachments.uploads_per_minute'))
            ->by((string) $request->user()?->getAuthIdentifier()));

        // Downloads carry no sign-in, so they are counted by address.
        RateLimiter::for('attachment-downloads', fn (Request $request) => Limit::perMinute((int) config('attachments.downloads_per_minute'))
            ->by((string) $request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeOrphanFilesCommand::class]);
        }
    }
}
