<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaCatalog;

// Task P1-03: PostgreSQL indexes the referenced side of a foreign key but not the referencing side. This test
// reads the catalog, so it also catches foreign keys added in later phases.

it('has an index leading with the columns of every foreign key', function () {
    expect(SchemaCatalog::foreignKeyCount())->toBeGreaterThan(10)
        ->and(SchemaCatalog::unindexedForeignKeys())->toBe([]);
})->group('db');

it('would notice a foreign key without a supporting index', function () {
    $db = DB::connection('pgsql_migrate');
    $db->statement('create table p103_parent (id int primary key)');
    $db->statement('create table p103_child (id int primary key, parent_id int references p103_parent (id))');

    try {
        $unindexed = SchemaCatalog::unindexedForeignKeys();

        expect(implode("\n", $unindexed))->toContain('p103_child (parent_id)');

        $db->statement('create index p103_child_parent on p103_child (parent_id)');
        expect(implode("\n", SchemaCatalog::unindexedForeignKeys()))->not->toContain('p103_child');
    } finally {
        $db->statement('drop table if exists p103_child');
        $db->statement('drop table if exists p103_parent');
    }
})->group('db');
