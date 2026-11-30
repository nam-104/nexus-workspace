<?php

use App\Shared\Security\Encryption\DataKeyring;
use App\Shared\Security\Encryption\EncryptedAttribute;
use App\Shared\Security\Encryption\EncryptionException;
use App\Shared\Security\Hashing\BlindIndex;
use Illuminate\Database\Eloquent\Model;

// Task P2-03, step 1: the cast that keeps a column encrypted, and the keys the application reads from its config.

function castModel(): Model
{
    return new class extends Model {};
}

beforeEach(function () {
    app()->instance(DataKeyring::class, new DataKeyring([1 => str_pad('one', 32, '!')], 1));
});

it('stores null and an empty string as null', function (mixed $value) {
    $cast = new EncryptedAttribute('employees.address');

    expect($cast->set(castModel(), 'address', $value, []))->toBeNull()
        ->and($cast->get(castModel(), 'address', null, []))->toBeNull();
})->group('sec')->with([null, '']);

it('round-trips a string and keeps the plain text out of what is stored', function () {
    $cast = new EncryptedAttribute('employees.address');

    $stored = $cast->set(castModel(), 'address', '12 Nguyen Hue, Ho Chi Minh City', []);

    expect($stored)->not->toContain('Nguyen Hue')
        ->and($cast->get(castModel(), 'address', $stored, []))->toBe('12 Nguyen Hue, Ho Chi Minh City');
})->group('sec');

it('round-trips an array as json', function () {
    $cast = new EncryptedAttribute('employees.salary', 'json');
    $salary = ['amount' => 15000000, 'currency' => 'VND'];

    $stored = $cast->set(castModel(), 'salary', $salary, []);

    expect($stored)->not->toContain('15000000')
        ->and($cast->get(castModel(), 'salary', $stored, []))->toBe($salary);
})->group('sec');

it('reads the keys from the config, and never from APP_KEY', function () {
    config(['security.encryption' => ['current' => 1, 'versions' => [1 => base64_encode(str_pad('cfg', 32, '!'))]]]);
    $payload = DataKeyring::fromConfig()->encrypt('x', 'employees.address');

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

    expect(DataKeyring::fromConfig()->decrypt($payload, 'employees.address'))->toBe('x');
})->group('sec');

it('fails closed when the current key is missing or is not 32 bytes', function (array $encryption) {
    config(['security.encryption' => $encryption, 'security.blind_index' => $encryption]);

    expect(fn () => DataKeyring::fromConfig())->toThrow(EncryptionException::class)
        ->and(fn () => BlindIndex::fromConfig())->toThrow(EncryptionException::class);
})->group('sec')->with([
    'no keys' => [['current' => 1, 'versions' => []]],
    'current not set' => [['current' => 0, 'versions' => [1 => 'AAAA']]],
    'not base64' => [['current' => 1, 'versions' => [1 => '***']]],
    'wrong size' => [['current' => 1, 'versions' => [1 => base64_encode('short')]]],
]);

it('has test keys in the environment of the suite', function () {
    app()->forgetInstance(DataKeyring::class);

    expect(DataKeyring::fromConfig()->encrypt('x', 'employees.address'))->toStartWith('v1:')
        ->and(BlindIndex::fromConfig()->compute('employees.national_id', '0198a1c2-0000-7000-8000-00000000000a', '1'))->toStartWith('v1:');
})->group('sec');
