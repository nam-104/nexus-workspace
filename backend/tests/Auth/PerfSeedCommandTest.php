<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Support\SchemaFixtures as Fx;

// perf:seed writes the standard large data set (docs/architecture/performance-guidelines.md). The tests run it small, and
// remove what it wrote, because the command refuses to run on a database that already holds its data.

const PERF_SMALL = ['--tenants' => 3, '--members' => 12, '--employees' => 15, '--audit' => 0, '--small-members' => 4, '--depth' => 3, '--fan-out' => 2, '--password' => 'perf-test-only'];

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
