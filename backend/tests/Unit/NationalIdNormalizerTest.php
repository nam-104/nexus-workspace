<?php

use App\Modules\HRM\Domain\NationalIdNormalizer;

// Task P2-03: the one form a national id is stored, indexed and searched in. 9 digits (CMND) or 12 digits (CCCD).

it('keeps only the digits of a 9 or 12 digit id and drops spaces, dots and dashes', function (string $raw, string $expected) {
    expect(NationalIdNormalizer::normalize($raw))->toBe($expected);
})->group('sec')->with([
    'plain 12' => ['079201003456', '079201003456'],
    'plain 9' => ['123456789', '123456789'],
    'spaces dots dashes' => ['079 201.003-456', '079201003456'],
    'padding' => ['  079201003456 ', '079201003456'],
]);

it('refuses anything that is not 9 or 12 digits', function (string $raw) {
    expect(NationalIdNormalizer::normalize($raw))->toBeNull();
})->group('sec')->with([
    'empty' => [''],
    'letters' => ['07920100345A'],
    '11 digits' => ['07920100345'],
    '10 digits' => ['0792010034'],
    '13 digits' => ['0792010034567'],
    'fullwidth digits' => ['０７９２０１００３４５６'],
    'newline inside' => ["07920100\n3456"],
    'plus sign' => ['+79201003456'],
]);
