<?php

namespace App\Modules\Tenant\Infrastructure\Admin;

use App\Shared\Contracts\RoleProvisioner;
use App\Shared\Contracts\RoleSeeding;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The standard large data set of docs/architecture/performance-guidelines.md (mục 1), for EXPLAIN and load tests: many
 * workspaces and one large one with a deep department tree, thousands of employees and members and a long audit trail.
 * It is written with set-based SQL as the super-admin role (this folder is the only place that names it), a workspace
 * after another, and it is meant only for a development database: the artisan command that runs it refuses elsewhere.
 */
class LargeDataset
{
    /** The super-admin connection: this folder is the only place of the application that names it. */
    private const string ADMIN_CONNECTION = 'pgsql_admin';

    /** Slugs and e-mail addresses are recognisable, so the data is easy to find and to remove by hand. */
    public const string SLUG_PREFIX = 'perf-';

    public const string EMAIL_DOMAIN = 'perf.example.test';

    private const array AUDIT_ACTIONS = ['role.created', 'role.updated', 'role.permissions_replaced', 'member.roles_replaced', 'integration_token.created'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly RoleProvisioner $roles,
        private readonly RoleSeeding $seeding,
    ) {}

    /** Whether data of an earlier run is still there. */
    public function exists(): bool
    {
        return $this->admin()->table('tenants')->where('slug', 'like', self::SLUG_PREFIX.'%')->exists();
    }

    /**
     * @param  callable(string): void  $progress  told what is being written
     * @return array{tenants: int, large: array{slug: string, owner: string, members: int, employees: int, departments: int, audit: int}}
     */
    public function build(int $tenants, int $largeMembers, int $largeEmployees, int $largeAudit, int $smallMembers, int $depth, int $fanOut, string $passwordHash, callable $progress): array
    {
        $large = null;

        for ($n = 1; $n <= $tenants; $n++) {
            $isLarge = $n === 1;
            $slug = sprintf('%s%03d', self::SLUG_PREFIX, $n);
            $progress($isLarge ? "{$slug} (the large workspace)" : $slug);

            $result = $this->workspace(
                $slug,
                members: $isLarge ? $largeMembers : $smallMembers,
                employees: $isLarge ? $largeEmployees : $smallMembers,
                audit: $isLarge ? $largeAudit : 0,
                depth: $isLarge ? $depth : 2,
                fanOut: $isLarge ? $fanOut : 3,
                passwordHash: $passwordHash,
            );

            if ($isLarge) {
                $large = $result;
            }
        }

        $progress('ANALYZE');
        // Without statistics the planner works from guesses (measured at P1-11: 0.8 s instead of 8 ms); the owner role
        // is the one that may analyze, the super-admin role skips it silently.
        DB::connection('pgsql_migrate')->statement('ANALYZE tenants, users, tenant_users, departments, employees, roles, role_permissions, user_roles, audit_logs');

        return ['tenants' => $tenants, 'large' => $large ?? throw new \LogicException('Ask for at least one workspace.')];
    }

    /**
     * @return array{slug: string, owner: string, members: int, employees: int, departments: int, audit: int}
     */
    private function workspace(string $slug, int $members, int $employees, int $audit, int $depth, int $fanOut, string $passwordHash): array
    {
        $db = $this->admin();
        $tenant = (string) $db->selectOne('INSERT INTO tenants (name, slug) VALUES (?, ?) RETURNING id', ['Perf '.$slug, $slug])->id;

        $departments = $this->departments($db, $tenant, $depth, $fanOut);
        $employeeIds = $this->ids($db->select(
            "INSERT INTO employees (tenant_id, department_id, employee_code, full_name, email, joined_date)
             SELECT ?, (?::uuid[])[1 + (g % ?)], 'E-' || g, 'Employee ' || g, 'e' || g || '@' || ? || '.' || ?, CURRENT_DATE - (g % 3000)
             FROM generate_series(1, ?) g RETURNING id",
            [$tenant, $this->literal($departments), count($departments), $slug, self::EMAIL_DOMAIN, $employees],
        ));

        $owner = 'm1.'.$slug.'@'.self::EMAIL_DOMAIN;
        $users = $this->ids($db->select(
            "INSERT INTO users (email, password_hash, full_name, password_set_at)
             SELECT 'm' || g || '.' || ? || '@' || ?, ?, 'Member ' || g, CURRENT_TIMESTAMP FROM generate_series(1, ?) g RETURNING id",
            [$slug, self::EMAIL_DOMAIN, $passwordHash, $members],
        ));

        // Member k is linked to employee k while there are employees left; the first member owns the workspace.
        $db->insert(
            "INSERT INTO tenant_users (tenant_id, user_id, employee_id, status, is_owner)
             SELECT ?, u.id, e.id, 'ACTIVE', u.ord = 1
             FROM unnest(?::uuid[]) WITH ORDINALITY AS u(id, ord)
             LEFT JOIN unnest(?::uuid[]) WITH ORDINALITY AS e(id, ord) ON e.ord = u.ord",
            [$tenant, $this->literal($users), $this->literal($employeeIds)],
        );
        // The link is two-way: employees.user_id mirrors tenant_users.employee_id.
        $db->update(
            'UPDATE employees e SET user_id = tu.user_id FROM tenant_users tu WHERE tu.tenant_id = e.tenant_id AND tu.employee_id = e.id AND e.tenant_id = ?',
            [$tenant],
        );

        $this->context->run($tenant, function () use ($users): void {
            $this->roles->provisionSystemRoles();
            $this->rolesOfMembers($users);
        });

        if ($audit > 0) {
            $actions = $this->literal(self::AUDIT_ACTIONS);
            $db->insert(
                "INSERT INTO audit_logs (tenant_id, actor_id, action, resource_type, resource_id, new_values, created_at)
                 SELECT ?, ?::uuid, (?::text[])[1 + (g % ?)], 'role', g::text, jsonb_build_object('n', g), now() - (g || ' seconds')::interval
                 FROM generate_series(1, ?) g",
                [$tenant, $users[0], $actions, count(self::AUDIT_ACTIONS), $audit],
            );
        }

        return ['slug' => $slug, 'owner' => $owner, 'members' => $members, 'employees' => $employees, 'departments' => count($departments), 'audit' => $audit];
    }

    /**
     * A tree of $depth levels in which every department has $fanOut children.
     *
     * @return list<string> the ids of every department
     */
    private function departments(ConnectionInterface $db, string $tenant, int $depth, int $fanOut): array
    {
        $level = $this->ids($db->select("INSERT INTO departments (tenant_id, name, code) VALUES (?, 'Root', 'L1-1') RETURNING id", [$tenant]));
        $all = $level;

        for ($l = 2; $l <= $depth; $l++) {
            $level = $this->ids($db->select(
                "INSERT INTO departments (tenant_id, parent_id, name, code)
                 SELECT ?, p.id, 'Dept L{$l}-' || p.ord || '-' || g, 'L{$l}-' || p.ord || '-' || g
                 FROM unnest(?::uuid[]) WITH ORDINALITY AS p(id, ord) CROSS JOIN generate_series(1, ?) g RETURNING id",
                [$tenant, $this->literal($level), $fanOut],
            ));
            $all = [...$all, ...$level];
        }

        return $all;
    }

    /**
     * Everyone but the owner holds the built-in member role; every tenth person also holds a role of the workspace's own,
     * so that filtering a list of members by role has something to find. The roles are given the way a screen gives them,
     * as the owner (the first member) through the Authorization module, so each one is audited and the permission cache
     * hears of it: a rule of the architecture tests keeps SQL away from the role tables.
     *
     * @param  list<string>  $users
     */
    private function rolesOfMembers(array $users): void
    {
        $owner = $users[0];
        $this->seeding->ensureRole($owner, 'perf_lead', 'Perf lead');

        foreach ($users as $index => $user) {
            if ($index === 0) {
                continue;
            }

            $this->seeding->give($owner, $user, 'member');

            if (($index + 1) % 10 === 0) {
                $this->seeding->give($owner, $user, 'perf_lead');
            }
        }
    }

    /**
     * @param  array<array-key, \stdClass>  $rows
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_values(array_map(fn (\stdClass $row): string => (string) $row->id, $rows));
    }

    /**
     * A PostgreSQL array literal, bound as one parameter.
     *
     * @param  list<string>  $values
     */
    private function literal(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $value): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"', $values)).'}';
    }

    private function admin(): ConnectionInterface
    {
        return DB::connection(self::ADMIN_CONNECTION);
    }
}
