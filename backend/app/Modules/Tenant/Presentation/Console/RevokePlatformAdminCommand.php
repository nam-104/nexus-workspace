<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Admin\PlatformAdmins;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Console\Command;

/**
 * Takes platform administration away from an account. The account itself stays.
 */
final class RevokePlatformAdminCommand extends Command
{
    protected $signature = 'platform-admin:revoke {email : The email of a platform administrator}';

    protected $description = 'Stop an account from being a platform administrator';

    public function handle(PlatformAdmins $admins, UserDirectory $users): int
    {
        $user = $users->findByEmail((string) $this->argument('email'));

        if ($user === null || ! $admins->revoke($user['id'], $user['email'])) {
            $this->components->error('No platform administrator has this email.');

            return self::FAILURE;
        }

        $this->components->info("{$user['email']} is no longer a platform administrator.");

        return self::SUCCESS;
    }
}
