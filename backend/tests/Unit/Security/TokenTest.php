<?php

use App\Shared\Security\Token;

// Task P2-05, step 5.1: the secret of an invitation link. Only its SHA-256 is ever stored.

it('makes a token of 64 lower-case hex characters, and the hash of it', function () {
    $token = Token::make();

    expect($token['plain'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($token['hash'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($token['hash'])->toBe(hash('sha256', $token['plain']))
        ->and($token['hash'])->not->toBe($token['plain'])
        ->and(array_keys($token))->toBe(['plain', 'hash']);
})->group('sec');

it('never makes the same token twice', function () {
    $plains = [];
    $hashes = [];
    foreach (range(1, 2000) as $_) {
        $token = Token::make();
        $plains[$token['plain']] = true;
        $hashes[$token['hash']] = true;
    }

    expect($plains)->toHaveCount(2000)->and($hashes)->toHaveCount(2000);
})->group('sec');

it('draws every one of its 32 bytes from the random source: each position takes almost every value', function () {
    $values = array_fill(0, 32, []);
    foreach (range(1, 3000) as $_) {
        foreach (str_split(Token::make()['plain'], 2) as $position => $byte) {
            $values[$position][$byte] = true;
        }
    }

    // 3000 draws of one byte from 256 values leave about 256 distinct ones; a padded, repeated or truncated token would
    // show a position stuck on a few values (the bound is far below the expectation, so a good source never falls under).
    expect(array_map('count', $values))->each->toBeGreaterThan(200);
})->group('sec');

it('hashes the same token to the same value, and another token to another value', function () {
    $a = Token::make()['plain'];
    $b = Token::make()['plain'];

    expect(Token::hash($a))->toBe(Token::hash($a))
        ->and(Token::hash($a))->not->toBe(Token::hash($b))
        // A known answer, so a change of the algorithm is noticed: SHA-256 of "abc".
        ->and(Token::hash('abc'))->toBe('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
})->group('sec');

it('knows what a token looks like, and nothing else', function (string $value, bool $expected) {
    expect(Token::isWellFormed($value))->toBe($expected);
})->with([
    'a real token' => [str_repeat('a1', 32), true],
    'the hash of one' => [hash('sha256', 'x'), true],
    'empty' => ['', false],
    '63 characters' => [str_repeat('a', 63), false],
    '65 characters' => [str_repeat('a', 65), false],
    'upper case' => [str_repeat('A', 64), false],
    'not hex' => [str_repeat('g', 64), false],
    'a newline at the end' => [str_repeat('a', 64)."\n", false],
    'a newline in front' => ["\n".str_repeat('a', 64), false],
    'a space' => [' '.str_repeat('a', 63), false],
    'a null byte' => [str_repeat('a', 63)."\0", false],
    'SQL' => ["' OR '1'='1", false],
    'two tokens' => [str_repeat('a', 64).str_repeat('b', 64), false],
])->group('sec');

it('compares hashes for equality', function () {
    $hash = Token::make()['hash'];

    expect(Token::equals($hash, $hash))->toBeTrue()
        ->and(Token::equals($hash, Token::make()['hash']))->toBeFalse()
        ->and(Token::equals($hash, ''))->toBeFalse()
        ->and(Token::equals($hash, $hash.'0'))->toBeFalse();
})->group('sec');
