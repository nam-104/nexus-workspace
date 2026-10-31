<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Carbon;

// Task P1-04: relations return the right data, and none of them reaches into another module's models.

it('relates a tenant to its memberships and a membership back to its tenant', function () {
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $context = app(TenantContext::class);

    $context->run($tenant->id, fn () => TenantUser::factory()->count(2)->create());
    $context->run($other->id, fn () => TenantUser::factory()->create());

    $members = $context->run($tenant->id, fn () => $tenant->tenantUsers()->get());
    $back = $context->run($tenant->id, fn () => TenantUser::first()?->tenant);

    expect($members)->toHaveCount(2)
        ->and($members->pluck('tenant_id')->unique()->all())->toBe([$tenant->id])
        ->and($back?->is($tenant))->toBeTrue();
})->group('db', 'tenant');

it('fails closed when the memberships of a tenant are read without a context', function () {
    $tenant = Tenant::factory()->create();

    expect(fn () => $tenant->tenantUsers()->get())->toThrow(TenantContextNotFoundException::class);
})->group('db', 'tenant', 'sec');

it('relates departments to their parent and children inside a tenant', function () {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () {
        $root = Department::factory()->create();
        $child = Department::factory()->childOf($root)->create();
        Department::factory()->childOf($root)->create();

        expect($root->children)->toHaveCount(2)
            ->and($child->parent?->is($root))->toBeTrue()
            ->and($root->parent)->toBeNull();
    });
})->group('db', 'tenant');

it('casts attributes to useful types', function () {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () {
        $employee = Employee::factory()->create(['joined_date' => '2026-01-15'])->refresh();
        $membership = TenantUser::factory()->owner()->create()->refresh();

        expect($employee->joined_date)->toBeInstanceOf(Carbon::class)
            ->and($employee->joined_date?->toDateString())->toBe('2026-01-15')
            ->and($membership->is_owner)->toBeTrue();
    });
})->group('db');
