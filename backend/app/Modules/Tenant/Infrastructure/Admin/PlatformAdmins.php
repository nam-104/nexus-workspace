<?php

namespace App\Modules\Tenant\Infrastructure\Admin;

use App\Shared\Contracts\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * The platform administrators: who they are (read as the application role) and who is made or stops being one (written
 * as the super-admin role, the only role allowed to; each change leaves an audit entry in the same transaction).
 * Only the artisan commands platform-admin:grant and :revoke change it; no request does.
 */
class PlatformAdmins
{
    /** The super-admin connection: this folder is the only place of the application that names it. */
    private const string ADMIN_CONNECTION = 'pgsql_admin';

    public function __construct(private readonly AuditLogger $audit) {}

    public function isAdmin(string $userId): bool
    {
        return DB::table('platform_admins')->where('user_id', $userId)->exists();
    }

    /**
     * @return bool false when the user already was one
     */
    public function grant(string $userId, string $email): bool
    {
        return DB::connection(self::ADMIN_CONNECTION)->transaction(function () use ($userId, $email): bool {
            $added = DB::connection(self::ADMIN_CONNECTION)->table('platform_admins')->insertOrIgnore(['user_id' => $userId]) === 1;

            if ($added) {
                $this->audit->record('platform_admin.granted', 'user', $userId, newValues: ['email' => $email], connection: self::ADMIN_CONNECTION);
            }

            return $added;
        });
    }

    /**
     * @return bool false when the user was not one
     */
    public function revoke(string $userId, string $email): bool
    {
        return DB::connection(self::ADMIN_CONNECTION)->transaction(function () use ($userId, $email): bool {
            $removed = DB::connection(self::ADMIN_CONNECTION)->table('platform_admins')->where('user_id', $userId)->delete() === 1;

            if ($removed) {
                $this->audit->record('platform_admin.revoked', 'user', $userId, oldValues: ['email' => $email], connection: self::ADMIN_CONNECTION);
            }

            return $removed;
        });
    }
}
