<?php

use Tests\Support\SchemaFixtures as Fx;

// Task P2-08, step 8.1: the table of imports. One import at a time for a workspace, a report that stays small, and a file
// path that can be cleared once the file has been dealt with.

const IMPORT_UNIQUE = '23505';
const IMPORT_CHECK = '23514';

/** @param  array<string, mixed>  $values */
function importJobInsert(string $tenant, array $values = []): ?string
{
    return Fx::sqlState(fn () => Fx::db()->table('import_jobs')->insert($values + ['tenant_id' => $tenant, 'kind' => 'EMPLOYEES', 'mode' => 'COMMIT']));
}

it('lets a workspace have one import that has not ended, and no second until the first has', function (string $status) {
    $tenant = Fx::tenant();
    $first = Fx::importJob($tenant, $status);

    expect(importJobInsert($tenant))->toBe(IMPORT_UNIQUE)
        ->and(importJobInsert($tenant, ['mode' => 'DRY_RUN', 'status' => 'RUNNING']))->toBe(IMPORT_UNIQUE);

    Fx::db()->table('import_jobs')->where('id', $first)->update(['status' => 'SUCCEEDED', 'finished_at' => now()]);

    expect(importJobInsert($tenant))->toBeNull();
})->with(['pending' => ['PENDING'], 'running' => ['RUNNING']])->group('db');

it('does not count the imports that have ended, nor those of another workspace', function () {
    $tenant = Fx::tenant();
    Fx::importJob($tenant, 'SUCCEEDED');
    Fx::importJob($tenant, 'FAILED');
    Fx::importJob($tenant, 'SUCCEEDED', 'DRY_RUN');

    expect(importJobInsert($tenant))->toBeNull()
        ->and(importJobInsert(Fx::tenant()))->toBeNull();
})->group('db');

it('refuses a kind, a mode and a status that are not ours, and a count below zero', function (array $values) {
    expect(importJobInsert(Fx::tenant(), $values))->toBe(IMPORT_CHECK);
})->with([
    'another kind' => [['kind' => 'DEPARTMENTS']],
    'another mode' => [['mode' => 'PREVIEW']],
    'another status' => [['status' => 'DONE']],
    'a negative number of rows' => [['total_rows' => -1]],
    'a negative number created' => [['created_count' => -1]],
    'a negative number of errors' => [['error_count' => -1]],
])->group('db');

it('keeps the end of an import in step with its status: only an import that ended has an end', function () {
    $tenant = Fx::tenant();

    expect(importJobInsert($tenant, ['status' => 'SUCCEEDED']))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'FAILED']))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'PENDING', 'finished_at' => now()]))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'RUNNING', 'finished_at' => now()]))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'SUCCEEDED', 'finished_at' => now()]))->toBeNull();
})->group('db');

it('keeps the report to a list of at most 500 entries', function () {
    $tenant = Fx::tenant();
    $entries = fn (int $n) => json_encode(array_map(fn (int $row) => ['row' => $row, 'column' => 'email', 'code' => 'invalid'], range(1, $n)));

    expect(importJobInsert($tenant, ['status' => 'FAILED', 'finished_at' => now(), 'errors' => $entries(501)]))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'FAILED', 'finished_at' => now(), 'errors' => json_encode(['row' => 1])]))->toBe(IMPORT_CHECK)
        ->and(importJobInsert($tenant, ['status' => 'FAILED', 'finished_at' => now(), 'errors' => $entries(500), 'error_count' => 4000]))->toBeNull();
})->group('db');

it('lets the path of the file be cleared, and the person who asked be forgotten with their account', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();
    $job = Fx::importJob($tenant, 'PENDING', 'COMMIT', $user);
    Fx::db()->table('import_jobs')->where('id', $job)->update(['file_path' => 'imports/'.$job.'.csv']);

    Fx::db()->table('import_jobs')->where('id', $job)->update(['file_path' => null, 'status' => 'SUCCEEDED', 'finished_at' => now()]);
    expect(Fx::db()->table('import_jobs')->where('id', $job)->value('file_path'))->toBeNull();

    Fx::db()->table('users')->where('id', $user)->delete();
    expect(Fx::db()->table('import_jobs')->where('id', $job)->exists())->toBeTrue()
        ->and(Fx::db()->table('import_jobs')->where('id', $job)->value('created_by_user_id'))->toBeNull();
})->group('db');

it('goes away with its workspace', function () {
    $tenant = Fx::tenant();
    Fx::importJob($tenant, 'SUCCEEDED');

    Fx::db()->table('tenants')->where('id', $tenant)->delete();

    expect(Fx::db()->table('import_jobs')->where('tenant_id', $tenant)->exists())->toBeFalse();
})->group('db');
