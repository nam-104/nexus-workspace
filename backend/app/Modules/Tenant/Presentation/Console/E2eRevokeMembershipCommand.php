<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\UserDirectory;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes an account out of a workspace, as an administrator would, so a browser test can watch what a person sees when
 * the workspace they are working in is taken away from them. Only for a development or test machine.
 */
final class E2eRevokeMembershipCommand extends Command
{
    use RefusesOutsideTestMachines;

    protected $signature = 'e2e:revoke-membership {email : The account} {slug : The workspace}';

    protected $description = 'End an account\'s membership of a workspace (development and test machines only)';

    public function handle(TenantContext $context, UserDirectory $users): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        $user = $users->findByEmail((string) $this->argument('email'));
        $tenant = Tenant::query()->where('slug', (string) $this->argument('slug'))->first();

        if ($user === null || $tenant === null) {
            $this->components->error('Unknown account or workspace.');

            return self::FAILURE;
        }

        // One by one, in a transaction: removing a member also lets go of their employee (a query delete would skip that).
        $ended = $context->run($tenant->id, fn (): int => DB::transaction(fn (): int => TenantUser::query()->where('user_id', $user['id'])->get()->each->delete()->count()));

        if ($ended === 0) {
            $this->components->error('The account is not a member of this workspace.');

            return self::FAILURE;
        }

        $this->line('membership ended');

        return self::SUCCESS;
    }
}
