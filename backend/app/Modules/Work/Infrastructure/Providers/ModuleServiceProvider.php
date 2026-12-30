<?php

namespace App\Modules\Work\Infrastructure\Providers;

use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Application\Activities\RecordActivity;
use App\Modules\Work\Contracts\LiveComments;
use App\Modules\Work\Events\AttachmentActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Modules\Work\Infrastructure\Services\EloquentLiveComments;
use App\Modules\Work\Presentation\Console\PurgeOrphanFilesCommand;
use App\Shared\Http\Middleware\RequireHumanUser;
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
    public function register(): void
    {
        $this->app->bind(LiveComments::class, EloquentLiveComments::class);
    }

    public function boot(): void
    {
        Event::listen(ProjectActivityRecorded::class, [RecordActivity::class, 'ofProject']);
        Event::listen(CommentActivityRecorded::class, [RecordActivity::class, 'ofComment']);
        Event::listen(AttachmentActivityRecorded::class, [RecordActivity::class, 'ofAttachment']);

        // One person's uploads, wherever they go. This runs before the route refuses a token of an integration, whose caller
        // is no person and has no id to count by.
        RateLimiter::for('attachment-uploads', fn (Request $request) => Limit::perMinute((int) config('attachments.uploads_per_minute'))
            ->by(RequireHumanUser::personId($request) ?? (string) $request->ip()));

        // Downloads carry no sign-in, so they are counted by address.
        RateLimiter::for('attachment-downloads', fn (Request $request) => Limit::perMinute((int) config('attachments.downloads_per_minute'))
            ->by((string) $request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeOrphanFilesCommand::class]);
        }
    }
}
