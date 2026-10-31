<?php

use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use Tests\Support\TenantProbe;

beforeEach(function () {
    app()->forgetInstance('current_tenant_id');
});

it('filters every query by the current tenant', function () {
    $tenantId = '0198a1c2-0000-7000-8000-000000000001';
    app()->instance('current_tenant_id', $tenantId);

    $query = TenantProbe::query();

    expect($query->toSql())->toContain('"tenant_probes"."tenant_id" = ?')
        ->and($query->getBindings())->toBe([$tenantId]);
})->group('tenant');

it('fails closed when a query runs without a tenant context', function () {
    TenantProbe::query()->toSql();
})->group('tenant')->throws(TenantContextNotFoundException::class);

it('refuses to create a record without a tenant context', function () {
    (new TenantProbe(['name' => 'x']))->save();
})->group('tenant')->throws(TenantContextNotFoundException::class, 'Cannot create');

it('does not allow tenant_id to be mass assigned', function () {
    $probe = new TenantProbe(['name' => 'x', 'tenant_id' => 'another-tenant']);

    expect($probe->getAttribute('tenant_id'))->toBeNull();
})->group('tenant', 'sec');

it('forbids changing the tenant of an existing record', function () {
    app()->instance('current_tenant_id', '0198a1c2-0000-7000-8000-000000000001');

    $probe = new TenantProbe;
    $probe->setRawAttributes(['id' => 1, 'tenant_id' => 'tenant-a'], true);
    $probe->exists = true;
    $probe->setAttribute('tenant_id', 'tenant-b');

    $probe->save();
})->group('tenant', 'sec')->throws(DomainException::class, 'tenant_id');
