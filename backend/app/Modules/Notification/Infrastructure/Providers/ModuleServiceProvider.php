<?php

namespace App\Modules\Notification\Infrastructure\Providers;

use App\Shared\Http\Middleware\RequireHumanUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Realtime channels, and later the notifications (P3-10).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    /** Characters. scripts/ensure-env.ps1 makes 48. */
    private const int MIN_SECRET_LENGTH = 32;

    public function boot(): void
    {
        // Runs before the route refuses a token of an integration, whose caller is no person and has no id to count by.
        RateLimiter::for('realtime-subscriptions', fn (Request $request) => Limit::perMinute((int) config('realtime.subscriptions_per_minute'))
            ->by(RequireHumanUser::personId($request) ?? (string) $request->ip()));

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'reverb:start') {
                $this->requireSecret();
            }
        });
    }

    /** Whoever guesses the secret can sign themselves in to every channel of every tenant. */
    private function requireSecret(): void
    {
        if (strlen((string) config('reverb.apps.apps.0.secret')) < self::MIN_SECRET_LENGTH) {
            throw new RuntimeException('REVERB_APP_SECRET is missing or shorter than '.self::MIN_SECRET_LENGTH.' characters (scripts/ensure-env.ps1 makes one).');
        }
    }
}
