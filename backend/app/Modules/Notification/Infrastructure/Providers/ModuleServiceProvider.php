<?php

namespace App\Modules\Notification\Infrastructure\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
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
