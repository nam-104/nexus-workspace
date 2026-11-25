<?php

use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\SchemaFixtures as Fx;

// The two commands that prepare workspaces for the browser tests that run against the real backend
// (frontend/tests/e2e-real): e2e:seed and e2e:revoke-membership. They are tools of a development or test machine.

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    app()['env'] = 'testing';
});

/**
 * Runs a command the way `php artisan` does, then the deferred work it queued (the mails go out when a command finishes
 * successfully; Artisan::call does not fire that event).
 *
 * @param  array<string, mixed>  $arguments
 */
function runCommand(string $command, array $arguments): int
{
    $code = Artisan::call($command, $arguments);

    if ($code === 0) {
        app(DeferredCallbackCollection::class)->invoke();
    }

    return $code;
}

function memberships(string $slug): int
{
    $tenant = Fx::db()->table('tenants')->where('slug', $slug)->value('id');

    return Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->whereNull('deleted_at')->count();
}

it('creates the workspaces for one owner, mails the new account once, and changes nothing when run again', function () {
    $code = runCommand('e2e:seed', ['email' => 'Owner@E2E.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]);

    expect($code)->toBe(0)
        ->and(Fx::db()->table('tenants')->whereIn('slug', ['e2e-alpha', 'e2e-beta'])->count())->toBe(2)
        ->and(Fx::db()->table('users')->where('email', 'owner@e2e.test')->count())->toBe(1)
        ->and(memberships('e2e-alpha'))->toBe(1)
        ->and(Artisan::output())->toContain('e2e-alpha: created')->toContain('e2e-beta: created');

    // The owner is the flag on the membership, on both workspaces, for the one account.
    $owner = Fx::db()->table('users')->where('email', 'owner@e2e.test')->value('id');
    expect(Fx::db()->table('tenant_users')->where('user_id', $owner)->where('is_owner', true)->count())->toBe(2);

    // The first workspace invites the new account; the second only tells the existing owner.
    expect(Mailbox::sent())->toHaveCount(2);

    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]))->toBe(0)
        ->and(Artisan::output())->toContain('e2e-alpha: exists')
        ->and(Fx::db()->table('tenants')->whereIn('slug', ['e2e-alpha', 'e2e-beta'])->count())->toBe(2)
        ->and(Mailbox::sent())->toHaveCount(2);
})->group('auth', 'admin', 'tenant');

it('leaves no password behind: the account cannot sign in until it chooses one from the mail', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha']]);

    Http::send('POST', '/api/v1/auth/tokens', [], ['email' => 'owner@e2e.test', 'password' => 'password', 'device_name' => 'x'])->assertUnprocessable();
    expect(Mailbox::body(Mailbox::sent()[0]))->toContain(config('app.frontend_url').'/reset-password?token=');
})->group('auth', 'tenant');

it('takes an account out of one workspace and leaves its other workspaces alone', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]);

    expect(Artisan::call('e2e:revoke-membership', ['email' => 'OWNER@e2e.test', 'slug' => 'e2e-alpha']))->toBe(0)
        ->and(memberships('e2e-alpha'))->toBe(0)
        ->and(memberships('e2e-beta'))->toBe(1);
})->group('auth', 'tenant');

it('refuses to end a membership that does not exist, or of an unknown account or workspace', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha']]);
    Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']);

    expect(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'nobody@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-unknown']))->toBe(1);
})->group('auth', 'tenant');

it('refuses to run anywhere but a local or test machine', function (string $environment) {
    app()['env'] = $environment;

    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], '--member' => ['hr@e2e.test:hr_manager']]))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Fx::db()->table('tenants')->where('slug', 'e2e-alpha')->count())->toBe(0)
        ->and(Fx::db()->table('users')->where('email', 'owner@e2e.test')->count())->toBe(0)
        ->and(Fx::db()->table('users')->where('email', 'hr@e2e.test')->count())->toBe(0);
})->with(['production', 'staging'])->group('auth', 'tenant');

const TEAM = ['--member' => [
    'admin@e2e.test:admin',
    'member@e2e.test:member',
    'hr@e2e.test:hr_manager',
    'accountant@e2e.test:accountant',
]];

/** @return list<string> the role codes the account holds in the workspace */
function seededRoleCodes(string $slug, string $email): array
{
    $codes = Fx::db()->table('user_roles')
        ->join('roles', fn ($join) => $join->on('roles.id', '=', 'user_roles.role_id')->on('roles.tenant_id', '=', 'user_roles.tenant_id'))
        ->join('users', 'users.id', '=', 'user_roles.user_id')
        ->join('tenants', 'tenants.id', '=', 'user_roles.tenant_id')
        ->where('tenants.slug', $slug)->where('users.email', $email)
        ->pluck('roles.code')->map(fn ($code) => (string) $code)->all();
    sort($codes);

    return $codes;
}

/** @return list<string> the permission codes a role of the workspace grants */
function seededGrants(string $slug, string $code): array
{
    $codes = Fx::db()->table('role_permissions')
        ->join('roles', fn ($join) => $join->on('roles.id', '=', 'role_permissions.role_id')->on('roles.tenant_id', '=', 'role_permissions.tenant_id'))
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->join('tenants', 'tenants.id', '=', 'roles.tenant_id')
        ->where('tenants.slug', $slug)->where('roles.code', $code)
        ->pluck('permissions.action')->map(fn ($action) => (string) $action)->all();
    sort($codes);

    return $codes;
}

it('adds members holding the built-in and the custom roles, each mailed once as a new account', function () {
    $code = runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], ...TEAM]);

    expect($code)->toBe(0)
        ->and(memberships('e2e-alpha'))->toBe(5)
        ->and(seededRoleCodes('e2e-alpha', 'admin@e2e.test'))->toBe(['admin'])
        ->and(seededRoleCodes('e2e-alpha', 'member@e2e.test'))->toBe(['member'])
        ->and(seededRoleCodes('e2e-alpha', 'hr@e2e.test'))->toBe(['hr_manager'])
        ->and(seededRoleCodes('e2e-alpha', 'accountant@e2e.test'))->toBe(['accountant'])
        ->and(seededRoleCodes('e2e-alpha', 'owner@e2e.test'))->toBe([])
        ->and(Artisan::output())->toContain('e2e-alpha: hr@e2e.test holds hr_manager');

    // The owner and the four new accounts each get the link to choose a password.
    expect(Mailbox::sent())->toHaveCount(5);

    // The name on the member list comes from the address: the browser tests find a person by it (support.ts, TEAM).
    expect(Fx::db()->table('users')->where('email', 'hr@e2e.test')->value('full_name'))->toBe('Hr')
        ->and(Fx::db()->table('users')->where('email', 'accountant@e2e.test')->value('full_name'))->toBe('Accountant');

    // Nobody but the owner owns the workspace, and every member is active.
    $workspace = Fx::db()->table('tenants')->where('slug', 'e2e-alpha')->value('id');
    expect(Fx::db()->table('tenant_users')->where('tenant_id', $workspace)->where('is_owner', true)->count())->toBe(1)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $workspace)->where('status', 'ACTIVE')->count())->toBe(5);
})->group('auth', 'tenant', 'rbac');

it('creates the custom roles with exactly the permissions they are meant to hold', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], ...TEAM]);

    expect(seededGrants('e2e-alpha', 'hr_manager'))->toBe(['department.create', 'department.update', 'department.view', 'employee.create', 'employee.update', 'employee.view', 'member.view', 'workspace.view'])
        ->and(seededGrants('e2e-alpha', 'accountant'))->toBe(['employee.salary.update', 'employee.salary.view', 'employee.view', 'workspace.view'])
        ->and(seededGrants('e2e-alpha', 'accountant'))->not->toContain('member.view');

    // One role, named in Vietnamese, and a custom one (not a built-in).
    expect(Fx::db()->table('roles')->where('code', 'hr_manager')->count())->toBe(1)
        ->and(Fx::db()->table('roles')->where('code', 'hr_manager')->where('name', 'Quản lý nhân sự')->where('is_system', false)->count())->toBe(1);
})->group('auth', 'tenant', 'rbac');

it('adds the same members to every workspace named, with their own roles in each', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha', 'e2e-beta'], '--member' => ['hr@e2e.test:hr_manager']]);

    expect(seededRoleCodes('e2e-alpha', 'hr@e2e.test'))->toBe(['hr_manager'])
        ->and(seededRoleCodes('e2e-beta', 'hr@e2e.test'))->toBe(['hr_manager'])
        ->and(Fx::db()->table('users')->where('email', 'hr@e2e.test')->count())->toBe(1)
        // The owner, then the new member once: the second workspace only adds the existing account.
        ->and(Mailbox::sent())->toHaveCount(3);
})->group('auth', 'tenant');

it('changes nothing when run again, and gives one account several roles', function () {
    $arguments = ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], '--member' => ['hr@e2e.test:member,hr_manager', 'hr@e2e.test:member']];
    runCommand('e2e:seed', $arguments);

    expect(seededRoleCodes('e2e-alpha', 'hr@e2e.test'))->toBe(['hr_manager', 'member']);
    $mails = count(Mailbox::sent());

    expect(runCommand('e2e:seed', $arguments))->toBe(0)
        ->and(seededRoleCodes('e2e-alpha', 'hr@e2e.test'))->toBe(['hr_manager', 'member'])
        ->and(memberships('e2e-alpha'))->toBe(2)
        ->and(Fx::db()->table('roles')->where('code', 'hr_manager')->count())->toBe(1)
        ->and(Mailbox::sent())->toHaveCount($mails);
})->group('auth', 'tenant');

it('brings back a member whose membership was ended, without a second mail', function () {
    $arguments = ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], '--member' => ['member@e2e.test:member']];
    runCommand('e2e:seed', $arguments);
    Artisan::call('e2e:revoke-membership', ['email' => 'member@e2e.test', 'slug' => 'e2e-alpha']);
    expect(memberships('e2e-alpha'))->toBe(1);
    $mails = count(Mailbox::sent());

    expect(runCommand('e2e:seed', $arguments))->toBe(0)
        ->and(memberships('e2e-alpha'))->toBe(2)
        ->and(Fx::db()->table('tenant_users')->whereNotNull('deleted_at')->count())->toBe(0)
        ->and(Mailbox::sent())->toHaveCount($mails);
})->group('auth', 'tenant');

it('refuses a wrong --member before it creates anything', function (string $spec) {
    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], '--member' => [$spec]]))->toBe(1)
        ->and(Fx::db()->table('tenants')->where('slug', 'e2e-alpha')->count())->toBe(0)
        ->and(Fx::db()->table('users')->where('email', 'owner@e2e.test')->count())->toBe(0);
})->with(['no roles' => 'hr@e2e.test', 'empty roles' => 'hr@e2e.test:', 'no email' => ':member', 'unknown role' => 'hr@e2e.test:owner'])->group('auth', 'tenant');

it('refuses to make a member of an account that is not active', function () {
    $user = Fx::user('BLOCKED');
    $email = Fx::db()->table('users')->where('id', $user)->value('email');

    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha'], '--member' => ["{$email}:member"]]))->toBe(1)
        ->and(memberships('e2e-alpha'))->toBe(1);
})->group('auth', 'tenant');
