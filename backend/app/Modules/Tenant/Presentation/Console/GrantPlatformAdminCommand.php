<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Admin\PlatformAdmins;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Console\Command;

/**
 * Makes an existing, active account a platform administrator. This command is the only way to become one.
 */
final class GrantPlatformAdminCommand extends Command
{
    protected $signature = 'platform-admin:grant {email : The email of an active account}';

    protected $description = 'Make an account a platform administrator (may use /admin)';

    public function handle(PlatformAdmins $admins, UserDirectory $users): int
    {
        $user = $users->findByEmail((string) $this->argument('email'));

        if ($user === null || $user['status'] !== 'ACTIVE') {
            $this->components->error('No active account has this email.');

            return self::FAILURE;
        }

        $this->components->info($admins->grant($user['id'], $user['email']) ? "{$user['email']} is now a platform administrator." : "{$user['email']} already is a platform administrator.");

        return self::SUCCESS;
    }
}
