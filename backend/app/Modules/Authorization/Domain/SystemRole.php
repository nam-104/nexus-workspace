<?php

namespace App\Modules\Authorization\Domain;

/**
 * The built-in roles of every workspace (roles.is_system). Their codes never change.
 *
 * Owner is not granted through role_permissions or user_roles: whoever has tenant_users.is_owner holds every
 * permission at the TENANT scope (docs/plan/p1-10-rbac-ke-hoach.md). The Owner row only names the role for the UI.
 */
enum SystemRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';

    /** Name shown until the workspace renames the role. */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::Member => 'Member',
        };
    }
}
