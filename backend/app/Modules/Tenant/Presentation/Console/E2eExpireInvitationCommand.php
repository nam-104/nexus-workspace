<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Lets the open invitation of an address lapse at once, as seven days would, so a browser test can look at what the invited person
 * and the people who invite see of an invitation whose time is over. Only for a development or test machine.
 */
final class E2eExpireInvitationCommand extends Command
{
    use RefusesOutsideTestMachines;

    protected $signature = 'e2e:expire-invitation {email : The address that was invited} {slug : The workspace}';

    protected $description = 'Make the open invitation of an address expire now (development and test machines only)';

    public function handle(TenantContext $context): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        $tenant = Tenant::query()->where('slug', (string) $this->argument('slug'))->first();

        if ($tenant === null) {
            $this->components->error('Unknown workspace.');

            return self::FAILURE;
        }

        $email = mb_strtolower((string) $this->argument('email'));
        $moment = now()->subMinute();

        $expired = $context->run($tenant->id, fn (): int => Invitation::query()
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => $moment]));

        if ($expired === 0) {
            $this->components->error('The address has no open invitation in this workspace.');

            return self::FAILURE;
        }

        $this->line('invitation expired');

        return self::SUCCESS;
    }
}
