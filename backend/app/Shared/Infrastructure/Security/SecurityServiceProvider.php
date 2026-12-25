<?php

namespace App\Shared\Infrastructure\Security;

use App\Shared\Security\Encryption\DataKeyring;
use App\Shared\Security\Hashing\BlindIndex;
use App\Shared\Security\Sanitization\SafeMarkdown;
use Illuminate\Support\ServiceProvider;

/**
 * SafeMarkdown, once for all the texts of a page. The data keyring and the blind index, built from config/security.php
 * the first time something needs them: a missing or malformed key stops the code that needs it (fail closed) and leaves
 * the routes that do not touch it running.
 */
class SecurityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DataKeyring::class, fn (): DataKeyring => DataKeyring::fromConfig());
        $this->app->singleton(BlindIndex::class, fn (): BlindIndex => BlindIndex::fromConfig());
        $this->app->singleton(SafeMarkdown::class);
    }
}
