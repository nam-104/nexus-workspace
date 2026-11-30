<?php

use App\Shared\Security\Encryption\EncryptionException;
use App\Shared\Security\Hashing\BlindIndex;
use App\Shared\Support\Normalizers\EmailNormalizer;

// Task P2-03, step 1: the blind index that lets an encrypted column be found by exact value.

const INDEX_TENANT_A = '0198a1c2-0000-7000-8000-00000000000a';
const INDEX_TENANT_B = '0198a1c2-0000-7000-8000-00000000000b';

it('gives the same index for the same input', function () {
    $index = new BlindIndex([1 => str_pad('one', 32, '!')], 1);

    expect($index->compute('employees.national_id', INDEX_TENANT_A, '079201003456'))
        ->toBe($index->compute('employees.national_id', INDEX_TENANT_A, '079201003456'))
        ->toStartWith('v1:');
})->group('sec');

it('gives another index for another workspace, another label or another value', function () {
    $index = new BlindIndex([1 => str_pad('one', 32, '!')], 1);
    $base = $index->compute('employees.national_id', INDEX_TENANT_A, '079201003456');

    expect($index->compute('employees.national_id', INDEX_TENANT_B, '079201003456'))->not->toBe($base)
        ->and($index->compute('employees.passport', INDEX_TENANT_A, '079201003456'))->not->toBe($base)
        ->and($index->compute('employees.national_id', INDEX_TENANT_A, '079201003457'))->not->toBe($base);
})->group('sec');

it('does not confuse where one part ends and the next begins', function () {
    $index = new BlindIndex([1 => str_pad('one', 32, '!')], 1);

    expect($index->compute('ab', 'c', 'd'))->not->toBe($index->compute('a', 'bc', 'd'));
})->group('sec');

it('lists the index of every key version, the current one first', function () {
    $keys = [1 => str_pad('one', 32, '!'), 2 => str_pad('two', 32, '!')];
    $old = (new BlindIndex([1 => $keys[1]], 1))->compute('employees.national_id', INDEX_TENANT_A, '079201003456');
    $index = new BlindIndex($keys, 2);

    $candidates = $index->candidates('employees.national_id', INDEX_TENANT_A, '079201003456');

    expect($candidates)->toHaveCount(2)
        ->and($candidates[0])->toBe($index->compute('employees.national_id', INDEX_TENANT_A, '079201003456'))
        ->and($candidates[0])->toStartWith('v2:')
        ->and($candidates)->toContain($old);
})->group('sec');

it('refuses to exist without the current key', function () {
    new BlindIndex([1 => str_pad('one', 32, '!')], 2);
})->group('sec')->throws(EncryptionException::class);

it('normalizes an email to trimmed lower case', function () {
    expect(EmailNormalizer::normalize(' Jane@Example.TEST '))->toBe('jane@example.test');
})->group('sec');
