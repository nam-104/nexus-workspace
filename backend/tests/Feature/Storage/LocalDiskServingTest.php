<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\Http;

// Task P1-16 (step 16.5): the framework can publish the local disk at /storage/{path}, outside the API group, for any
// valid signed URL and with no workspace check. Nothing stores files yet, so the setting is off unless an operator turns
// it on (FILESYSTEM_LOCAL_SERVE).

it('does not publish the local disk by default', function () {
    expect(config('filesystems.disks.local.serve'))->toBeFalse()
        ->and(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
})->group('sec');

it('answers 404 to a read or an upload at /storage, signed or not', function (string $method) {
    Http::send($method, '/storage/tenants/any/secret.txt')->assertNotFound();
    Http::send($method, '/storage/tenants/any/secret.txt?expires=4102444800&signature=forged')->assertNotFound();
})->with(['GET', 'PUT'])->group('sec');
