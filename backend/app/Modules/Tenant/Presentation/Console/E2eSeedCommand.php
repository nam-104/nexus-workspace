<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Application\Tenants\CreateTenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\OwnerInvitations;
use App\Shared\Contracts\RoleSeeding;
use App\Shared\Contracts\UserDirectory;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Workspaces for the browser tests that run against the real backend (frontend/tests/e2e-real). Each slug that is not
 * taken becomes a workspace owned by the given account, through the same use case as POST /admin/tenants; the account
 * is created (and mailed its invitation) the first time, and keeps a password nobody knows until the test sets one
 * through the reset link, so no password is written anywhere here. Running it again changes nothing that exists.
 *
 * --member=email:role[,role] adds an active member to every workspace named, holding those roles: the built-in ones
 * (admin, member) or one of the custom roles below, which is created in the workspace the first time. The roles are given
 * as the owner (the account of the command) would give them, through the use cases of the role screens. A member made here
 * is mailed the same link as an owner (that mail is the only way to a first password), so the test can choose one.
 *
 * Only for a development or test machine: it refuses to run anywhere else.
 */
final class E2eSeedCommand extends Command
{
    use RefusesOutsideTestMachines;

    /**
     * The custom roles the tests can ask for: code => [name, permission code => scope]. They stand alone (a person who
     * holds one holds nothing else), so what each may do is exactly what is listed.
     *
     * @var array<string, array{0: string, 1: array<string, DataScope>}>
     */
    public const CUSTOM_ROLES = [
        'hr_manager' => ['Quản lý nhân sự', [
            'workspace.view' => DataScope::Tenant,
            'member.view' => DataScope::Tenant,
            'department.view' => DataScope::Tenant,
            'department.create' => DataScope::Tenant,
            'department.update' => DataScope::Tenant,
            'employee.view' => DataScope::Tenant,
            'employee.create' => DataScope::Tenant,
            'employee.update' => DataScope::Tenant,
        ]],
        'accountant' => ['Kế toán', [
            'workspace.view' => DataScope::Tenant,
            'employee.view' => DataScope::Tenant,
            'employee.salary.view' => DataScope::Tenant,
            'employee.salary.update' => DataScope::Tenant,
        ]],
    ];

    private const BUILT_IN_ROLES = ['admin', 'member'];

    protected $signature = 'e2e:seed
        {email : The account that owns the workspaces}
        {slugs* : Slugs of the workspaces to create}
        {--member=* : A member to add to every workspace, as email:role[,role] (roles: admin, member, hr_manager, accountant)}';

    protected $description = 'Create workspaces, and members holding roles, for the end-to-end browser tests (development and test machines only)';

    public function handle(CreateTenant $createTenant, TenantContext $context, UserDirectory $users, RoleSeeding $roles, OwnerInvitations $invitations): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        $members = $this->parseMembers();
        if ($members === null) {
            return self::FAILURE;
        }

        $email = (string) $this->argument('email');

        foreach ((array) $this->argument('slugs') as $slug) {
            $slug = (string) $slug;

            if (Tenant::query()->where('slug', $slug)->exists()) {
                $this->line("{$slug}: exists");
            } else {
                $createTenant('E2E '.$slug, $slug, $email, 'E2E User');
                $this->line("{$slug}: created");
            }

            foreach ($members as $memberEmail => $codes) {
                if (! $this->seedMember($context, $users, $roles, $invitations, $slug, $email, $memberEmail, $codes)) {
                    return self::FAILURE;
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, list<string>>|null email => role codes, or null (and a message) when an option is wrong
     */
    private function parseMembers(): ?array
    {
        $members = [];

        foreach ((array) $this->option('member') as $spec) {
            [$memberEmail, $list] = array_pad(explode(':', (string) $spec, 2), 2, '');
            $memberEmail = strtolower(trim($memberEmail));
            $codes = array_values(array_filter(array_map('trim', explode(',', $list))));

            if ($memberEmail === '' || $codes === []) {
                $this->components->error("--member wants email:role[,role], got [{$spec}].");

                return null;
            }

            foreach ($codes as $code) {
                if (! in_array($code, self::BUILT_IN_ROLES, true) && ! isset(self::CUSTOM_ROLES[$code])) {
                    $this->components->error("Unknown role [{$code}]. Known: ".implode(', ', [...self::BUILT_IN_ROLES, ...array_keys(self::CUSTOM_ROLES)]).'.');

                    return null;
                }
            }

            $members[$memberEmail] = array_values(array_unique([...($members[$memberEmail] ?? []), ...$codes]));
        }

        return $members;
    }

    /**
     * @param  list<string>  $codes
     */
    private function seedMember(TenantContext $context, UserDirectory $users, RoleSeeding $roles, OwnerInvitations $invitations, string $slug, string $ownerEmail, string $email, array $codes): bool
    {
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();

        try {
            $seeded = $context->run($tenant->id, function () use ($users, $roles, $ownerEmail, $email, $codes): ?array {
                $existing = $users->findByEmail($email);
                if ($existing !== null && $existing['status'] !== 'ACTIVE') {
                    return null;
                }
                $user = $existing ?? $users->register($email, ucfirst(explode('@', $email)[0]));

                $membership = TenantUser::query()->withTrashed()->where('user_id', $user['id'])->first();
                if ($membership === null) {
                    $membership = new TenantUser(['user_id' => $user['id']]);
                    $membership->is_owner = false;
                }
                if ($membership->trashed()) {
                    $membership->restore();
                }
                $membership->status = 'ACTIVE';
                $membership->save();

                // The roles are given as the owner of the workspace would give them, through the same use cases.
                $owner = $users->findByEmail($ownerEmail);
                if ($owner === null) {
                    throw new InvalidArgumentException("No account [{$ownerEmail}] owns this workspace.");
                }

                foreach ($codes as $code) {
                    if (isset(self::CUSTOM_ROLES[$code])) {
                        $roles->ensureRole($owner['id'], $code, self::CUSTOM_ROLES[$code][0], self::CUSTOM_ROLES[$code][1]);
                    }
                    $roles->give($owner['id'], $user['id'], $code);
                }

                return ['id' => $user['id'], 'new' => $existing === null];
            });
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return false;
        }

        if ($seeded === null) {
            $this->components->error("The account [{$email}] is not active, so it cannot be a member.");

            return false;
        }

        if ($seeded['new']) {
            $invitations->inviteNewOwner($seeded['id'], $email, $tenant->name);
        }
        $this->line("{$slug}: {$email} holds ".implode(', ', $codes));

        return true;
    }
}
