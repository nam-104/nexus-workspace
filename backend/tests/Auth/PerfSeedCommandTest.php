<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Support\SchemaFixtures as Fx;

// perf:seed writes the standard large data set (docs/architecture/performance-guidelines.md). The tests run it small, and
// remove what it wrote, because the command refuses to run on a database that already holds its data.

const PERF_SMALL = ['--tenants' => 3, '--members' => 12, '--employees' => 15, '--audit' => 0, '--small-members' => 4, '--depth' => 3, '--fan-out' => 2, '--skip-organization' => true, '--password' => 'perf-test-only'];

/**
 * Retires what an earlier run wrote. It cannot be deleted: giving the roles left audit entries, and the audit trail is
 * append-only, so its workspaces stay. They are renamed, which is all that perf:seed looks at.
 */
function perfCleanup(): void
{
    Fx::db()->statement("UPDATE tenants SET slug = 'retired-' || id WHERE slug LIKE 'perf-%'");
    Fx::db()->statement("UPDATE users SET email = 'retired-' || id || '@perf.old.test' WHERE email LIKE '%@perf.example.test'");
}

function perfTenant(string $slug): string
{
    return (string) Fx::db()->table('tenants')->where('slug', $slug)->value('id');
}

beforeEach(function () {
    perfCleanup();
});

afterEach(function () {
    app()['env'] = 'testing';
    perfCleanup();
});

it('writes the large workspace and the small ones with the shape that was asked for', function () {
    expect(Artisan::call('perf:seed', PERF_SMALL))->toBe(0);

    $large = perfTenant('perf-001');
    $small = perfTenant('perf-002');
    expect(Fx::db()->table('tenants')->where('slug', 'like', 'perf-%')->count())->toBe(3)
        // a tree of three levels with two children each: 1 + 2 + 4
        ->and(Fx::db()->table('departments')->where('tenant_id', $large)->count())->toBe(7)
        ->and(Fx::db()->table('departments')->where('tenant_id', $large)->whereNull('parent_id')->count())->toBe(1)
        ->and(Fx::db()->table('employees')->where('tenant_id', $large)->count())->toBe(15)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $large)->count())->toBe(12)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $large)->where('is_owner', true)->count())->toBe(1)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $small)->count())->toBe(4)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $small)->where('status', '!=', 'ACTIVE')->count())->toBe(0);
});

it('links members to employees and gives everyone but the owner a role, some of them a second one', function () {
    Artisan::call('perf:seed', PERF_SMALL);
    $large = perfTenant('perf-001');

    $role = fn (string $code) => Fx::db()->table('user_roles')
        ->where('tenant_id', $large)
        ->whereIn('role_id', Fx::db()->table('roles')->where('tenant_id', $large)->where('code', $code)->pluck('id'))
        ->count();

    expect(Fx::db()->table('tenant_users')->where('tenant_id', $large)->whereNull('employee_id')->count())->toBe(0)
        // the link is two-way: every employee of a member points back at that member
        ->and(Fx::db()->table('employees as e')->join('tenant_users as t', fn ($j) => $j->on('t.tenant_id', 'e.tenant_id')->on('t.employee_id', 'e.id')->on('t.user_id', 'e.user_id'))->where('e.tenant_id', $large)->count())->toBe(12)
        ->and(Fx::db()->table('employees')->where('tenant_id', $large)->whereNotNull('user_id')->count())->toBe(12)
        ->and($role('member'))->toBe(11)
        // every tenth member (the tenth of twelve) also holds a role of the workspace's own
        ->and($role('perf_lead'))->toBe(1)
        ->and(Fx::db()->table('roles')->where('tenant_id', $large)->whereIn('code', ['owner', 'admin', 'member'])->count())->toBe(3);
});

it('writes the audit trail of the large workspace only', function () {
    Artisan::call('perf:seed', [...PERF_SMALL, '--audit' => 20]);

    // The rows it makes carry a number in their new values; the entries that giving roles leaves are not counted.
    $written = fn (string $slug) => Fx::db()->table('audit_logs')->where('tenant_id', perfTenant($slug))->whereRaw("jsonb_exists(new_values, 'n')")->count();

    expect($written('perf-001'))->toBe(20)
        ->and($written('perf-002'))->toBe(0);
});

it('leaves the e-mail addresses and the slugs recognisable, and hashes one password for everyone', function () {
    Artisan::call('perf:seed', PERF_SMALL);

    $users = Fx::db()->table('users')->where('email', 'like', '%@perf.example.test')->get();
    expect($users)->toHaveCount(12 + 4 + 4)
        ->and($users->pluck('password_hash')->unique())->toHaveCount(1)
        ->and($users->pluck('password_hash')->first())->not->toContain('perf-test-only');
});

it('does not run twice on the same database', function () {
    expect(Artisan::call('perf:seed', PERF_SMALL))->toBe(0);
    $before = Fx::db()->table('users')->count();

    expect(Artisan::call('perf:seed', PERF_SMALL))->toBe(1)
        ->and(Fx::db()->table('users')->count())->toBe($before);
});

it('needs a password and writes nothing without one', function () {
    $before = Fx::db()->table('tenants')->count();

    expect(Artisan::call('perf:seed', [...PERF_SMALL, '--password' => '']))->toBe(1)
        ->and(Fx::db()->table('tenants')->count())->toBe($before);
});

it('refuses to run outside a development or test machine', function () {
    app()['env'] = 'production';
    $before = Fx::db()->table('tenants')->count();

    expect(Artisan::call('perf:seed', PERF_SMALL))->toBe(1)
        ->and(Fx::db()->table('tenants')->count())->toBe($before);
});

// --- The data of Phase 2 --------------------------------------------------------------------------------------------

const PERF_ORGANIZATION = ['--tenants' => 3, '--members' => 12, '--employees' => 15, '--audit' => 0, '--small-members' => 4, '--depth' => 3, '--fan-out' => 2, '--password' => 'perf-test-only'];

/** @return array<string, int> what the workspace holds of the Phase 2 tables */
function perfOrganization(string $slug): array
{
    $tenant = perfTenant($slug);
    $count = fn (string $table): int => Fx::db()->table($table)->where('tenant_id', $tenant)->count();

    return [
        'positions' => $count('positions'), 'teams' => $count('teams'), 'team_members' => $count('team_members'), 'invitations' => $count('invitations'),
        'invitation_roles' => $count('invitation_roles'), 'import_jobs' => $count('import_jobs'), 'users' => Fx::db()->table('users')->where('email', 'like', '%.'.$slug.'@perf.example.test')->count(),
        'user_roles' => $count('user_roles'), 'roles' => $count('roles'),
    ];
}

it('writes positions, teams with their people, invitations in every state and imports, with perf:seed or after it', function (bool $afterwards) {
    expect(Artisan::call('perf:seed', $afterwards ? PERF_ORGANIZATION + ['--skip-organization' => true] : PERF_ORGANIZATION))->toBe(0);
    if ($afterwards) {
        expect(Fx::db()->table('teams')->count())->toBe(0)
            ->and(Artisan::call('perf:seed-organization'))->toBe(0);
    }

    $large = perfTenant('perf-001');
    $small = perfTenant('perf-002');
    $db = Fx::db();
    $invitations = fn (string $tenant) => $db->table('invitations')->where('tenant_id', $tenant);
    $state = fn (string $tenant, string $which): int => match ($which) {
        'accepted' => $invitations($tenant)->whereNotNull('accepted_at')->count(),
        'revoked' => $invitations($tenant)->whereNotNull('revoked_at')->count(),
        'expired' => $invitations($tenant)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '<=', now())->count(),
        default => $invitations($tenant)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->count(),
    };

    expect(perfOrganization('perf-001'))->toMatchArray(['positions' => 30, 'teams' => 14, 'invitations' => 1500, 'invitation_roles' => 1500, 'import_jobs' => 20])
        // a team of the department and one more for everybody: the 15 employees are all in a team, some in two
        ->and($db->table('team_members')->where('tenant_id', $large)->distinct()->count('employee_id'))->toBe(15)
        ->and($db->table('team_members')->where('tenant_id', $large)->count())->toBeGreaterThan(15)->toBeLessThanOrEqual(30)
        ->and($db->table('employees')->where('tenant_id', $large)->whereNull('position_id')->count())->toBe(0)
        ->and([$state($large, 'open'), $state($large, 'expired'), $state($large, 'accepted'), $state($large, 'revoked')])->toBe([375, 375, 375, 375])
        // the invited are members that wait, except the ones who accepted
        ->and($db->table('tenant_users')->where('tenant_id', $large)->where('status', 'INVITED')->count())->toBe(1125)
        ->and($db->table('import_jobs')->where('tenant_id', $large)->whereIn('status', ['PENDING', 'RUNNING'])->count())->toBe(0)
        ->and(perfOrganization('perf-002'))->toMatchArray(['positions' => 4, 'teams' => 4, 'invitations' => 8, 'import_jobs' => 1]);

    // member 2 is seen by the TEAM scope and member 3 by the DEPARTMENT scope; nobody else of the workspace got these roles
    $holders = fn (string $code) => $db->table('user_roles as ur')->join('roles as r', fn ($j) => $j->on('r.tenant_id', 'ur.tenant_id')->on('r.id', 'ur.role_id'))
        ->join('users as u', 'u.id', 'ur.user_id')->where('ur.tenant_id', $large)->where('r.code', $code)->pluck('u.email')->all();
    expect($holders('perf_scope_team'))->toBe(['m2.perf-001@perf.example.test'])
        ->and($holders('perf_scope_dept'))->toBe(['m3.perf-001@perf.example.test']);
})->with(['with perf:seed' => [false], 'added afterwards' => [true]]);

it('can be run again: what is there is left as it is', function () {
    Artisan::call('perf:seed', PERF_ORGANIZATION);
    $before = [perfOrganization('perf-001'), perfOrganization('perf-002'), Fx::db()->table('users')->count(), Fx::db()->table('audit_logs')->count()];

    expect(Artisan::call('perf:seed-organization'))->toBe(0);
    $after = [perfOrganization('perf-001'), perfOrganization('perf-002'), Fx::db()->table('users')->count(), Fx::db()->table('audit_logs')->count()];

    // Not a row more, the audit trail included (the roles are only given when they are missing).
    expect($after)->toBe($before);
});

it('needs the data set of perf:seed to add to, and refuses outside a development or test machine', function () {
    expect(Artisan::call('perf:seed-organization'))->toBe(1);

    Artisan::call('perf:seed', PERF_ORGANIZATION + ['--skip-organization' => true]);
    app()['env'] = 'production';

    expect(Artisan::call('perf:seed-organization'))->toBe(1)
        ->and(Fx::db()->table('teams')->count())->toBe(0);
});
