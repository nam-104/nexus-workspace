<?php

use App\Modules\Authorization\Infrastructure\Providers\ModuleServiceProvider as AuthorizationProvider;
use App\Modules\Identity\Infrastructure\Providers\ModuleServiceProvider as IdentityProvider;
use App\Modules\Tenant\Infrastructure\Providers\ModuleServiceProvider as TenantProvider;

use function Pest\Laravel\get;

it('boots the application and answers the health check', function () {
    get('/up')->assertOk();
})->group('smoke');

it('loads every module provider automatically', function (string $provider) {
    expect(app()->getProvider($provider))->not->toBeNull();
})->with([
    'Identity' => IdentityProvider::class,
    'Tenant' => TenantProvider::class,
    'Authorization' => AuthorizationProvider::class,
])->group('smoke');
