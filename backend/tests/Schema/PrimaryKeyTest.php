<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-04 decision: primary keys are UUIDv7 (time ordered) both when the application generates them
// (HasUuids) and when the database does (DEFAULT uuidv7(), PostgreSQL 18). docs/architecture/shared-foundation.md, mục 7.

function uuidVersion(string $uuid): string
{
    return $uuid[14];
}

/** The first 48 bits of a UUIDv7 are a millisecond timestamp. */
function uuidTimestamp(string $uuid): string
{
    return substr(str_replace('-', '', $uuid), 0, 12);
}

it('generates time-ordered UUIDv7 keys in the application', function () {
    $ids = [];

    foreach (range(1, 5) as $_) {
        $ids[] = Tenant::factory()->create()->id;
        usleep(2000);
    }

    $ids[] = User::factory()->create()->id;

    foreach ($ids as $id) {
        expect(Str::isUuid($id))->toBeTrue()
            ->and(uuidVersion($id))->toBe('7');
    }

    $timestamps = array_map(uuidTimestamp(...), $ids);
    $sorted = $timestamps;
    sort($sorted);

    expect($timestamps)->toBe($sorted);
})->group('db');

it('lets the database generate UUIDv7 keys when a row is inserted without an id', function () {
    $ids = [];

    foreach (range(1, 3) as $n) {
        $ids[] = (string) Fx::db()->table('tenants')->insertGetId(['name' => 'T'.$n, 'slug' => 'raw-'.$n.'-'.Str::lower(Str::random(6))]);
    }

    foreach ($ids as $id) {
        expect(Str::isUuid($id))->toBeTrue()
            ->and(uuidVersion($id))->toBe('7');
    }

    // PostgreSQL keeps uuidv7() increasing within a session, so insert order equals key order.
    $sorted = $ids;
    sort($sorted);

    expect($ids)->toBe($sorted);
})->group('db');

it('no longer uses uuid-ossp functions as column defaults', function () {
    // Independent of leftovers in a long-lived database: an extension created by an older migration stays installed.
    $defaults = Fx::db()->select("select pg_get_expr(adbin, adrelid) as def from pg_attrdef where pg_get_expr(adbin, adrelid) like '%uuid_generate%'");

    expect($defaults)->toBe([]);
})->group('db');
