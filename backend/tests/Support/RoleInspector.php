<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Inspects the PostgreSQL role behind a Laravel connection. Used by the guard tests that make sure the
 * application never runs as a superuser, an owner or a BYPASSRLS role (docs/database/provisioning.md).
 */
final class RoleInspector
{
    public static function currentRole(string $connection): string
    {
        return (string) DB::connection($connection)->selectOne('select current_user as role')->role;
    }

    /**
     * Reasons why the role of this connection is too powerful for the running application.
     *
     * @return list<string>
     */
    public static function violations(string $connection): array
    {
        $row = DB::connection($connection)->selectOne(<<<'SQL'
            select
                r.rolsuper, r.rolbypassrls, r.rolcreaterole, r.rolcreatedb, r.rolreplication,
                exists (select 1 from pg_database d where d.datname = current_database() and d.datdba = r.oid) as owns_database,
                exists (select 1 from pg_namespace n where n.nspname = 'public' and n.nspowner = r.oid) as owns_schema,
                exists (
                    select 1 from pg_class c join pg_namespace n on n.oid = c.relnamespace
                    where n.nspname = 'public' and c.relowner = r.oid
                ) as owns_objects
            from pg_roles r
            where r.rolname = current_user
            SQL);

        $checks = [
            'rolsuper' => 'superuser',
            'rolbypassrls' => 'BYPASSRLS',
            'rolcreaterole' => 'CREATEROLE',
            'rolcreatedb' => 'CREATEDB',
            'rolreplication' => 'REPLICATION',
            'owns_database' => 'owns the database',
            'owns_schema' => 'owns schema public',
            'owns_objects' => 'owns objects in schema public',
        ];

        $violations = [];

        foreach ($checks as $column => $label) {
            if ($row->{$column}) {
                $violations[] = $label;
            }
        }

        return $violations;
    }
}
