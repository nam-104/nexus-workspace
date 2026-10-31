<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\Scopes\TenantScope;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-04: BelongsToTenant, TenantScope and row-level security working together on the real models.

/**
 * @template T
 *
 * @param  Closure(string): T  $callback
 * @return T
 */
function asTenant(string $tenantId, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenantId, $callback);
}

/**
 * @param  Closure(): Factory<Model>  $factory
 */
function createRecordsAs(string $tenantId, Closure $factory, int $count = 1): Model
{
    $created = asTenant($tenantId, fn () => $factory()->count($count)->create());
    $first = $created->first();

    if (! $first instanceof Model) {
        throw new UnexpectedValueException('The factory did not create a model.');
    }

    return $first;
}

/**
 * @param  class-string<Model>  $model
 */
function countAs(string $tenantId, string $model): int
{
    return asTenant($tenantId, fn () => $model::count());
}

/**
 * @param  class-string<Model>  $model
 * @return list<string>
 */
function tenantIdsSeenAs(string $tenantId, string $model): array
{
    return asTenant($tenantId, fn () => array_values($model::pluck('tenant_id')->unique()->all()));
}

/**
 * Narrows a dataset value to a model class name, which is what static analysis needs for `$model::count()`.
 *
 * @return class-string<Model>
 */
function modelClass(string $class): string
{
    if (! is_a($class, Model::class, true)) {
        throw new InvalidArgumentException("$class is not an Eloquent model.");
    }

    return $class;
}

dataset('tenant-bound models', function () {
    return [
        'Department' => [Department::class, fn () => Department::factory()],
        'Employee' => [Employee::class, fn () => Employee::factory()],
        'Role' => [Role::class, fn () => Role::factory()],
        'TenantUser' => [TenantUser::class, fn () => TenantUser::factory()],
    ];
});

it('assigns the tenant of the context when a record is created', function (string $model, Closure $factory) {
    $tenant = Fx::tenant();

    $record = createRecordsAs($tenant, $factory);

    expect($record->getAttribute('tenant_id'))->toBe($tenant)
        ->and(Fx::db()->table($record->getTable())->where('id', $record->getKey())->value('tenant_id'))->toBe($tenant);
})->with('tenant-bound models')->group('tenant');

it('keeps each tenant\'s records invisible to the other tenants', function (string $model, Closure $factory) {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $model = modelClass($model);

    createRecordsAs($a, $factory, 2);
    createRecordsAs($b, $factory);

    expect(countAs($a, $model))->toBe(2)
        ->and(countAs($b, $model))->toBe(1)
        ->and(tenantIdsSeenAs($a, $model))->toBe([$a]);
})->with('tenant-bound models')->group('tenant', 'rls', 'sec');

it('fails closed when a model is queried or created without a tenant context', function (string $model, Closure $factory) {
    $model = modelClass($model);

    expect(fn () => $model::count())->toThrow(TenantContextNotFoundException::class)
        ->and(fn () => $factory()->create())->toThrow(TenantContextNotFoundException::class);
})->with('tenant-bound models')->group('tenant', 'sec');
it('still hides other tenants when the global scope is removed, because row-level security applies', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    asTenant($a, fn () => Department::factory()->count(2)->create());
    asTenant($b, fn () => Department::factory()->count(3)->create());

    // Inside tenant A, without TenantScope: PostgreSQL still returns only A's rows.
    expect(asTenant($a, fn () => Department::query()->withoutGlobalScopes()->count()))->toBe(2);

    // Without any context: nothing at all.
    expect(Department::query()->withoutGlobalScopes()->count())->toBe(0);
})->group('tenant', 'rls', 'sec');

it('blocks writing a record for another tenant even when the model is forced', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $attempt = fn () => asTenant($a, function () use ($b) {
        $department = new Department(['name' => 'x', 'code' => 'X']);
        $department->forceFill(['tenant_id' => $b]);
        $department->save();
    });

    expect($attempt)->toThrow(QueryException::class);
    expect(Fx::db()->table('departments')->where('tenant_id', $b)->count())->toBe(0);
})->group('tenant', 'rls', 'sec');

it('refuses to move a record to another tenant', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    expect(fn () => asTenant($a, function () use ($b) {
        $department = Department::factory()->create();
        $department->tenant_id = $b;
        $department->save();
    }))->toThrow(DomainException::class);
})->group('tenant', 'sec');

it('does not accept tenant_id or other protected columns through mass assignment', function () {
    $department = new Department(['name' => 'x', 'code' => 'X', 'tenant_id' => 'another', 'id' => 'forced']);
    $employee = new Employee(['full_name' => 'x', 'status' => 'TERMINATED', 'tenant_id' => 'another']);
    $role = new Role(['name' => 'x', 'code' => 'x', 'is_system' => true]);
    $membership = new TenantUser(['user_id' => 'u', 'status' => 'ACTIVE', 'is_owner' => true]);

    expect($department->tenant_id)->toBeNull()
        ->and($employee->tenant_id)->toBeNull()
        ->and($employee->status)->toBeNull()
        ->and($role->is_system)->toBeNull()
        ->and($membership->is_owner)->toBeNull()
        ->and($membership->status)->toBeNull();
})->group('tenant', 'sec');

it('soft-deletes records and hides them from normal queries', function () {
    $tenant = Fx::tenant();

    asTenant($tenant, function () {
        $department = Department::factory()->create();
        $department->delete();

        expect(Department::count())->toBe(0)
            ->and(Department::withTrashed()->count())->toBe(1)
            ->and(Department::onlyTrashed()->first()?->deleted_at)->not->toBeNull();
    });
})->group('db', 'tenant');

it('declares every tenant-bound model with the tenant guard', function () {
    foreach ([new Department, new Employee, new Role, new TenantUser] as $instance) {
        expect(array_keys($instance->getGlobalScopes()))->toContain(TenantScope::class);
    }
})->group('tenant');
