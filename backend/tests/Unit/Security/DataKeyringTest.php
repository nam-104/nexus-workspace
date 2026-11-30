<?php

use App\Shared\Security\Encryption\DataKeyring;
use App\Shared\Security\Encryption\EncryptionException;

// Task P2-03, step 1: the keyring that encrypts the confidential columns (docs/security/security-policy.md, mục 4).

function ringKey(string $seed): string
{
    return str_pad($seed, 32, '!');
}

it('encrypts and decrypts', function () {
    $ring = new DataKeyring([1 => ringKey('one')], 1);

    $payload = $ring->encrypt('079201003456', 'employees.national_id');

    expect($ring->decrypt($payload, 'employees.national_id'))->toBe('079201003456')
        ->and($payload)->not->toContain('079201003456');
})->group('sec');

it('writes the key version in front and a fresh nonce every time', function () {
    $ring = new DataKeyring([1 => ringKey('one')], 1);

    $a = $ring->encrypt('same', 'employees.address');
    $b = $ring->encrypt('same', 'employees.address');

    expect($a)->toStartWith('v1:')
        ->and($a)->not->toBe($b);
})->group('sec');

it('refuses a payload that was changed', function () {
    $ring = new DataKeyring([1 => ringKey('one')], 1);
    $payload = $ring->encrypt('secret', 'employees.address');
    $at = strlen($payload) - 8;
    $tampered = substr($payload, 0, $at).($payload[$at] === 'A' ? 'B' : 'A').substr($payload, $at + 1);

    $ring->decrypt($tampered, 'employees.address');
})->group('sec')->throws(EncryptionException::class);

it('refuses a payload read for another column', function () {
    $ring = new DataKeyring([1 => ringKey('one')], 1);
    $payload = $ring->encrypt('1234567', 'employees.bank_account');

    $ring->decrypt($payload, 'employees.salary');
})->group('sec')->throws(EncryptionException::class);

it('still reads what an older key version wrote after the current version moved on', function () {
    $old = new DataKeyring([1 => ringKey('one')], 1);
    $payload = $old->encrypt('before the rotation', 'employees.address');

    $rotated = new DataKeyring([1 => ringKey('one'), 2 => ringKey('two')], 2);

    expect($rotated->decrypt($payload, 'employees.address'))->toBe('before the rotation')
        ->and($rotated->encrypt('after', 'employees.address'))->toStartWith('v2:');
})->group('sec');

it('refuses a key version it does not have', function () {
    $ring = new DataKeyring([2 => ringKey('two')], 2);

    $ring->decrypt('v1:AAAA', 'employees.address');
})->group('sec')->throws(EncryptionException::class);

it('refuses to exist without the current key or with a key of the wrong size', function (array $keys, int $current) {
    new DataKeyring($keys, $current);
})->group('sec')->throws(EncryptionException::class)->with([
    'no keys' => [[], 1],
    'current version missing' => [[1 => 'x'], 2],
    'key too short' => [[1 => 'short'], 1],
]);

it('refuses a payload that is not one', function (string $payload) {
    (new DataKeyring([1 => ringKey('one')], 1))->decrypt($payload, 'employees.address');
})->group('sec')->throws(EncryptionException::class)->with(['no version' => ['abc'], 'bad version' => ['vx:AAAA'], 'bad base64' => ['v1:***'], 'too short' => ['v1:AAAA']]);
