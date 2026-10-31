<?php

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-04: TenantContext::run() is the one correct way to act as a tenant outside an HTTP request.

function tenantContext(): TenantContext
{
    return app(TenantContext::class);
}

function databaseTenant(string $connection = 'pgsql'): ?string
{
    $value = DB::connection($connection)->selectOne("select current_setting('app.current_tenant_id', true) as v")->v;

    return $value === '' ? null : $value;
}

it('sets the tenant for the container and for PostgreSQL while it runs, and clears both afterwards', function () {
    $tenant = Fx::tenant();

    $seen = tenantContext()->run($tenant, fn (string $id) => [
        'argument' => $id,
        'container' => tenantContext()->current(),
        'database' => databaseTenant(),
    ]);

    expect($seen)->toBe(['argument' => $tenant, 'container' => $tenant, 'database' => $tenant])
        ->and(tenantContext()->current())->toBeNull()
        ->and(app()->bound(TenantContext::CONTAINER_KEY))->toBeFalse()
        ->and(databaseTenant())->toBeNull();
})->group('tenant', 'rls');

it('returns what the callback returns', function () {
    expect(tenantContext()->run(Fx::tenant(), fn () => 42))->toBe(42);
})->group('tenant');

it('rolls back and clears the context when the callback fails', function () {
    $tenant = Fx::tenant();

    expect(fn () => tenantContext()->run($tenant, function () {
        Department::factory()->create();

        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect(tenantContext()->current())->toBeNull()
        ->and(databaseTenant())->toBeNull()
        ->and(Fx::db()->table('departments')->where('tenant_id', $tenant)->count())->toBe(0);
})->group('tenant', 'sec');

it('lets a run nest for the same tenant, and keeps the context after the inner run', function () {
    $tenant = Fx::tenant();

    $result = tenantContext()->run($tenant, function () use ($tenant) {
        $inner = tenantContext()->run($tenant, fn () => 'inner');

        return [$inner, tenantContext()->current(), databaseTenant()];
    });

    expect($result)->toBe(['inner', $tenant, $tenant]);
})->group('tenant');

it('refuses to switch to another tenant inside a run', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    expect(fn () => tenantContext()->run($a, fn () => tenantContext()->run($b, fn () => 'never')))
        ->toThrow(LogicException::class);

    expect(tenantContext()->current())->toBeNull();
})->group('tenant', 'sec');

it('rejects a tenant id that is not a UUID before touching the database', function () {
    expect(fn () => tenantContext()->run("x'; drop table tenants; --", fn () => 'never'))
        ->toThrow(InvalidArgumentException::class);

    expect(tenantContext()->current())->toBeNull();
})->group('tenant', 'sec');

it('works on another connection, for example the migration role', function () {
    $tenant = Fx::tenant();
    Fx::department($tenant);

    $count = tenantContext()->run($tenant, fn () => DB::connection('pgsql_migrate')->table('departments')->count(), 'pgsql_migrate');

    expect($count)->toBe(1);
})->group('tenant', 'rls');
