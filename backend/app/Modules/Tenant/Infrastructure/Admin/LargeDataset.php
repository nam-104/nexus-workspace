<?php

namespace App\Modules\Tenant\Infrastructure\Admin;

use App\Shared\Contracts\DataScope;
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

    /** The two roles of the large workspace that let a person see employees by the TEAM and by the DEPARTMENT scope. */
    public const string TEAM_SCOPE_ROLE = 'perf_scope_team';

    public const string DEPARTMENT_SCOPE_ROLE = 'perf_scope_dept';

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
     * The data of Phase 2 on top of the workspaces that are there: positions held by the employees, teams in every
     * department with every employee in two of them, invitations in every state, a history of imports and, in the large
     * workspace, two people who see employees by the TEAM and by the DEPARTMENT scope. It can be run again: a workspace
     * that already has teams is left as it is, and the roles of the large workspace are only given when they are not held.
     *
     * @param  callable(string): void  $progress  told what is being written
     * @return list<array{slug: string, skipped: bool, positions: int, teams: int, team_members: int, invitations: int, import_jobs: int}>
     */
    public function organization(callable $progress): array
    {
        $db = $this->admin();
        $summary = [];

        foreach ($db->table('tenants')->where('slug', 'like', self::SLUG_PREFIX.'%')->orderBy('slug')->get(['id', 'slug']) as $row) {
            $tenant = (string) $row->id;
            $slug = (string) $row->slug;
            $large = $slug === self::SLUG_PREFIX.'001';
            $skipped = $db->table('teams')->where('tenant_id', $tenant)->exists();

            if (! $skipped) {
                $progress($large ? "{$slug} (the large workspace): positions, teams, invitations, imports" : $slug);
                $db->transaction(fn () => $this->organizationRows($db, $tenant, $slug, $large));
            }

            if ($large) {
                $this->scopeRoles($slug);
            }

            $summary[] = [
                'slug' => $slug, 'skipped' => $skipped,
                'positions' => $db->table('positions')->where('tenant_id', $tenant)->count(),
                'teams' => $db->table('teams')->where('tenant_id', $tenant)->count(),
                'team_members' => $db->table('team_members')->where('tenant_id', $tenant)->count(),
                'invitations' => $db->table('invitations')->where('tenant_id', $tenant)->count(),
                'import_jobs' => $db->table('import_jobs')->where('tenant_id', $tenant)->count(),
            ];
        }

        $progress('ANALYZE');
        DB::connection('pgsql_migrate')->statement('ANALYZE positions, employees, teams, team_members, tenant_users, invitations, invitation_roles, import_jobs');

        return $summary;
    }

    private function organizationRows(ConnectionInterface $db, string $tenant, string $slug, bool $large): void
    {
        $positions = $large ? 30 : 4;
        $teamsPerDepartment = $large ? 2 : 1;
        $invitations = $large ? 1500 : 8;
        $imports = $large ? 20 : 1;
        $owner = 'm1.'.$slug.'@'.self::EMAIL_DOMAIN;

        $positionIds = $this->ids($db->select(
            "INSERT INTO positions (tenant_id, name, code, level) SELECT ?, 'Position ' || g, 'POS-' || g, 1 + (g % 9) FROM generate_series(1, ?) g RETURNING id",
            [$tenant, $positions],
        ));
        $db->update(
            'UPDATE employees e SET position_id = (?::uuid[])[1 + (n.rn % ?)]
             FROM (SELECT id, row_number() OVER (ORDER BY id) AS rn FROM employees WHERE tenant_id = ?) n
             WHERE e.id = n.id AND e.tenant_id = ?',
            [$this->literal($positionIds), count($positionIds), $tenant, $tenant],
        );

        $teamIds = $this->ids($db->select(
            "INSERT INTO teams (tenant_id, department_id, name)
             SELECT ?, d.id, 'Team ' || t FROM departments d CROSS JOIN generate_series(1, ?) t
             WHERE d.tenant_id = ? AND d.deleted_at IS NULL RETURNING id",
            [$tenant, $teamsPerDepartment, $tenant],
        ));
        // Every employee is in the first team of their own department and in one more, picked from the whole workspace.
        $db->insert(
            'WITH emp AS (SELECT id, department_id, row_number() OVER (ORDER BY id) AS rn FROM employees WHERE tenant_id = ? AND deleted_at IS NULL),
                  own AS (SELECT DISTINCT ON (department_id) department_id, id FROM teams WHERE tenant_id = ? AND deleted_at IS NULL ORDER BY department_id, id)
             INSERT INTO team_members (tenant_id, team_id, employee_id)
             SELECT ?, x.team_id, x.employee_id FROM (
                 SELECT own.id AS team_id, emp.id AS employee_id FROM emp JOIN own ON own.department_id = emp.department_id
                 UNION
                 SELECT (?::uuid[])[1 + ((emp.rn * 13 + 5) % ?)], emp.id FROM emp
             ) x',
            [$tenant, $tenant, $tenant, $this->literal($teamIds), count($teamIds)],
        );

        // Invitations in four states (open, expired, accepted, revoked), each for an account made for it.
        $db->insert(
            // An account that waits for its invitation has no password yet: the hash is one that nothing verifies.
            "INSERT INTO users (email, password_hash, full_name) SELECT 'inv' || g || '.' || ? || '@' || ?, '!', 'Invited ' || g FROM generate_series(1, ?) g",
            [$slug, self::EMAIL_DOMAIN, $invitations],
        );
        $like = 'inv%.'.$slug.'@'.self::EMAIL_DOMAIN;
        $db->insert(
            "INSERT INTO tenant_users (tenant_id, user_id, status)
             SELECT ?, u.id, CASE WHEN substring(u.full_name from 9)::int % 4 = 2 THEN 'ACTIVE' ELSE 'INVITED' END FROM users u WHERE u.email LIKE ?",
            [$tenant, $like],
        );
        $db->insert(
            "INSERT INTO invitations (tenant_id, tenant_user_id, email, token_hash, expires_at, accepted_at, revoked_at, invited_by_user_id, created_at)
             SELECT ?, tu.id, lower(u.email), encode(sha256((gen_random_uuid()::text || u.id::text)::bytea), 'hex'),
                    CASE WHEN s.state = 1 THEN now() - interval '2 days' ELSE now() + interval '5 days' END,
                    CASE WHEN s.state = 2 THEN now() - interval '1 day' END,
                    CASE WHEN s.state = 3 THEN now() - interval '1 day' END,
                    (SELECT o.id FROM users o WHERE o.email = ?),
                    now() - (s.state || ' days')::interval
             FROM tenant_users tu JOIN users u ON u.id = tu.user_id
             CROSS JOIN LATERAL (SELECT substring(u.full_name from 9)::int % 4 AS state) s
             WHERE tu.tenant_id = ? AND u.email LIKE ?",
            [$tenant, $owner, $tenant, $like],
        );
        $db->insert(
            "INSERT INTO invitation_roles (tenant_id, invitation_id, role_id)
             SELECT i.tenant_id, i.id, r.id FROM invitations i JOIN roles r ON r.tenant_id = i.tenant_id AND r.code = 'member' WHERE i.tenant_id = ?",
            [$tenant],
        );

        $db->insert(
            "INSERT INTO import_jobs (tenant_id, kind, mode, status, total_rows, created_count, error_count, errors, created_by_user_id, started_at, finished_at, created_at)
             SELECT ?, 'EMPLOYEES', CASE WHEN g % 2 = 0 THEN 'COMMIT' ELSE 'DRY_RUN' END, CASE WHEN g % 5 = 0 THEN 'FAILED' ELSE 'SUCCEEDED' END,
                    100 * g, CASE WHEN g % 5 = 0 OR g % 2 = 1 THEN 0 ELSE 100 * g END, CASE WHEN g % 5 = 0 THEN 1 ELSE 0 END,
                    CASE WHEN g % 5 = 0 THEN '[{\"row\": 2, \"column\": \"salary\", \"code\": \"invalid_format\"}]'::jsonb ELSE '[]'::jsonb END,
                    (SELECT o.id FROM users o WHERE o.email = ?),
                    now() - (g || ' days')::interval, now() - (g || ' days')::interval + interval '1 minute', now() - (g || ' days')::interval
             FROM generate_series(1, ?) g",
            [$tenant, $owner, $imports],
        );
    }

    /**
     * Member 2 of the large workspace sees employees by the TEAM scope, member 3 by the DEPARTMENT scope (of a department
     * high in the tree, whose subtree holds about a quarter of the employees); member 4 keeps the built-in role, which
     * is the OWN scope. Both roles go through the Authorization module, and a second run changes nothing (not even the audit trail).
     */
    private function scopeRoles(string $slug): void
    {
        $db = $this->admin();
        $tenant = (string) $db->table('tenants')->where('slug', $slug)->value('id');
        $user = fn (int $n): string => (string) $db->table('users')->where('email', 'm'.$n.'.'.$slug.'@'.self::EMAIL_DOMAIN)->value('id');

        $this->context->run($tenant, function () use ($user, $db, $tenant): void {
            $owner = $user(1);
            $this->seeding->ensureRole($owner, self::TEAM_SCOPE_ROLE, 'Perf team scope', [
                'employee.view' => DataScope::Team, 'team.view' => DataScope::Team, 'employee.export' => DataScope::Tenant,
            ]);
            $this->seeding->ensureRole($owner, self::DEPARTMENT_SCOPE_ROLE, 'Perf department scope', [
                'employee.view' => DataScope::Department, 'team.view' => DataScope::Department, 'employee.export' => DataScope::Tenant,
            ]);
            // Giving a role that is held already would write an audit entry for nothing.
            foreach ([[2, self::TEAM_SCOPE_ROLE], [3, self::DEPARTMENT_SCOPE_ROLE]] as [$n, $code]) {
                $held = $db->table('user_roles as ur')
                    ->join('roles as r', fn ($join) => $join->on('r.tenant_id', 'ur.tenant_id')->on('r.id', 'ur.role_id'))
                    ->where('ur.tenant_id', $tenant)->where('ur.user_id', $user($n))->where('r.code', $code)->exists();

                if (! $held) {
                    $this->seeding->give($owner, $user($n), $code);
                }
            }
        });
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
