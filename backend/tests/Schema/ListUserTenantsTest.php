<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-03: list_user_tenants lets the application list a user's workspaces before any tenant context exists
// (tenant_users is under FORCE RLS, so a plain SELECT returns nothing at that point).

it('lists the tenants of a user with live memberships, before any tenant context is set', function () {
    $user = Fx::user();
    $other = Fx::user();

    $active = Fx::tenant();
    $invited = Fx::tenant();
    $suspended = Fx::tenant();
    $removed = Fx::tenant();
    $foreign = Fx::tenant();

    Fx::membership($active, $user, 'ACTIVE');
    Fx::membership($invited, $user, 'INVITED');
    Fx::membership($suspended, $user, 'SUSPENDED');
    Fx::membership($removed, $user, 'ACTIVE', deleted: true);
    Fx::membership($foreign, $other, 'ACTIVE');

    // Contrast: the plain table is empty for the application role without a context ...
    expect(DB::connection('pgsql')->table('tenant_users')->count())->toBe(0);

    // ... while the function returns exactly the live memberships of this user.
    $rows = DB::connection('pgsql')->select('select * from list_user_tenants(?)', [$user]);
    $byTenant = collect($rows)->keyBy('tenant_id');

    expect($byTenant->keys()->all())->toEqualCanonicalizing([$active, $invited])
        ->and($byTenant[$active]->membership_status)->toBe('ACTIVE')
        ->and($byTenant[$invited]->membership_status)->toBe('INVITED')
        ->and($byTenant[$active]->tenant_status)->toBe('ACTIVE')
        ->and(array_keys((array) $byTenant[$active]))->toBe(['tenant_id', 'name', 'slug', 'tenant_status', 'membership_status', 'is_owner']);
})->group('db', 'rls', 'sec');

it('returns nothing for a user without memberships', function () {
    expect(DB::connection('pgsql')->select('select * from list_user_tenants(?)', [Fx::user()]))->toBe([]);
})->group('db', 'rls');

it('is executable by the application role only, not by the migration role or the public', function () {
    $user = Fx::user();

    expect(Fx::sqlState(fn () => DB::connection('pgsql')->select('select * from list_user_tenants(?)', [$user])))->toBeNull()
        ->and(Fx::sqlState(fn () => DB::connection('pgsql_migrate')->select('select * from list_user_tenants(?)', [$user])))->toBe('42501');
})->group('db', 'sec');

it('is a SECURITY DEFINER function owned by the BYPASSRLS role with a pinned search_path', function () {
    $fn = DB::connection('pgsql_migrate')->selectOne(<<<'SQL'
        select pg_get_userbyid(p.proowner) as owner, p.prosecdef as secdef, p.proconfig::text as config, r.rolbypassrls as bypass
        from pg_proc p join pg_roles r on r.oid = p.proowner
        where p.proname = 'list_user_tenants'
        SQL);

    expect($fn->owner)->toBe('nexus_rls_bypass')
        ->and((bool) $fn->secdef)->toBeTrue()
        ->and((bool) $fn->bypass)->toBeTrue()
        ->and($fn->config)->toContain('search_path=public, pg_temp');
})->group('db', 'sec');
