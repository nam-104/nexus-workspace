<?php

namespace App\Modules\Notification\Infrastructure\Providers;

use App\Modules\Notification\Application\Activities\AnnounceActivity;
use App\Modules\Notification\Application\Notifications\NotifyPeople;
use App\Modules\Notification\Infrastructure\Services\ChannelMoves;
use App\Modules\Notification\Presentation\Console\RemindOfDueTasksCommand;
use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Events\AttachmentActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Http\Middleware\RequireHumanUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Throwable;

/**
 * Realtime channels, and the notifications people get.
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    /** Characters. scripts/ensure-env.ps1 makes 48. */
    private const int MIN_SECRET_LENGTH = 32;

    public function register(): void
    {
        $this->app->singleton(ChannelMoves::class);
        $this->app->bind(RealtimeAccess::class, ChannelMoves::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RemindOfDueTasksCommand::class]);
        }

        // The outermost transaction of the connection tenants work on; savepoints say neither.
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event): void {
            if ($event->connectionName === DB::getDefaultConnection()) {
                $this->moveChannels($event->connection);
            }
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($event->connectionName === DB::getDefaultConnection() && $event->connection->transactionLevel() === 0) {
                $this->app->make(ChannelMoves::class)->forget();
            }
        });

        Event::listen(ProjectActivityRecorded::class, [AnnounceActivity::class, 'ofProject']);
        Event::listen(CommentActivityRecorded::class, [AnnounceActivity::class, 'ofComment']);
        Event::listen(AttachmentActivityRecorded::class, [AnnounceActivity::class, 'ofAttachment']);

        Event::listen(ProjectActivityRecorded::class, [NotifyPeople::class, 'ofProject']);
        Event::listen(CommentActivityRecorded::class, [NotifyPeople::class, 'ofComment']);

        // Runs before the route refuses a token of an integration, whose caller is no person and has no id to count by.
        RateLimiter::for('realtime-subscriptions', fn (Request $request) => Limit::perMinute((int) config('realtime.subscriptions_per_minute'))
            ->by(RequireHumanUser::personId($request) ?? (string) $request->ip()));

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'reverb:start') {
                $this->requireSecret();
            }
        });
    }

    /** Laravel leaves the transaction open in the database when something fails this late, so it is ended here. */
    private function moveChannels(Connection $connection): void
    {
        try {
            $this->app->make(ChannelMoves::class)->committing();
        } catch (Throwable $e) {
            if ($connection->getPdo()->inTransaction()) {
                $connection->getPdo()->rollBack();
            }
            throw $e;
        }
    }

    /** Whoever guesses the secret can sign themselves in to every channel of every tenant. */
    private function requireSecret(): void
    {
        if (strlen((string) config('reverb.apps.apps.0.secret')) < self::MIN_SECRET_LENGTH) {
            throw new RuntimeException('REVERB_APP_SECRET is missing or shorter than '.self::MIN_SECRET_LENGTH.' characters (scripts/ensure-env.ps1 makes one).');
        }
    }
}
