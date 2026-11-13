<?php

namespace App\Modules\Tenant\Application\Tenants;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\OwnerInvitations;
use App\Shared\Contracts\RoleProvisioner;
use App\Shared\Contracts\UserDirectory;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Creates a workspace for a platform administrator: the tenant, its built-in roles, its first owner (an account that
 * exists, or a new one) and the audit entry, all in one transaction inside the new tenant's own context, as the
 * application role. If any step fails nothing is left behind.
 *
 * The owner is the membership flag tenant_users.is_owner, not a role row. The mail to the owner goes out only after the
 * transaction has been committed (and after the response), so a failed creation sends nothing.
 */
final class CreateTenant
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly RoleProvisioner $roles,
        private readonly UserDirectory $users,
        private readonly OwnerInvitations $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws BusinessException slug_taken (409), owner_not_active (422)
     */
    public function __invoke(string $name, string $slug, string $ownerEmail, string $ownerName): CreatedTenant
    {
        if (Tenant::query()->where('slug', $slug)->exists()) {
            throw new BusinessException('slug_taken', "The slug [{$slug}] is already used by another workspace.", 409);
        }

        $id = (string) Str::uuid7();

        $created = $this->context->run($id, function () use ($id, $name, $slug, $ownerEmail, $ownerName): array {
            $tenant = new Tenant(['name' => $name, 'slug' => $slug]);
            $tenant->id = $id;
            $tenant->save();
            $tenant->refresh();

            $this->roles->provisionSystemRoles();

            $existing = $this->users->findByEmail($ownerEmail);
            if ($existing !== null && $existing['status'] !== 'ACTIVE') {
                throw new BusinessException('owner_not_active', 'The account with this email is not active, so it cannot own a workspace.', 422);
            }
            $owner = $existing ?? $this->users->register($ownerEmail, $ownerName);

            $membership = new TenantUser(['user_id' => $owner['id']]);
            $membership->status = 'ACTIVE';
            $membership->is_owner = true;
            $membership->save();

            $this->audit->record('tenant.created', 'tenant', $id, newValues: [
                'name' => $name,
                'slug' => $slug,
                'owner_id' => $owner['id'],
                'owner_email' => $owner['email'],
                'owner_is_new' => $existing === null,
            ]);

            return [new CreatedTenant($id, $tenant->name, $tenant->slug, $tenant->status, $tenant->plan_code, $tenant->created_at->toIso8601String(), $owner['email'], $existing === null), $owner['id']];
        });

        [$tenant, $ownerId] = $created;

        if ($tenant->ownerIsNew) {
            $this->invitations->inviteNewOwner($ownerId, $tenant->ownerEmail, $tenant->name);
        } else {
            $this->invitations->notifyExistingOwner($tenant->ownerEmail, $tenant->name);
        }

        return $tenant;
    }
}
