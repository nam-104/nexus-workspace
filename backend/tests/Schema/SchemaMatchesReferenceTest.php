<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaCatalog;

// Task P1-03: docs/database/schema_core_identity.sql is the readable reference of the schema. It is executed into
// a scratch schema and compared, object by object, with what the migration built, so the two cannot drift apart.

it('builds the same schema as docs/database/schema_core_identity.sql', function () {
    $reference = file_get_contents(base_path('../docs/database/schema_core_identity.sql'));
    expect($reference)->toBeString();

    $db = DB::connection('pgsql_migrate');
    $db->statement('drop schema if exists p103_ref cascade');
    $db->statement('create schema p103_ref');
    // The reference hands list_user_tenants to nexus_rls_bypass, which then needs CREATE on its schema.
    $db->statement('grant create on schema p103_ref to nexus_rls_bypass');

    try {
        $db->statement("select set_config('search_path', 'p103_ref, public', false)");
        // The file holds many statements; the PDO simple-query protocol runs them in one call.
        $db->getPdo()->exec((string) $reference);

        $migrated = SchemaCatalog::describe('public');
        $documented = SchemaCatalog::describe('p103_ref');
    } finally {
        $db->statement("select set_config('search_path', 'public', false)");
        $db->statement('drop schema if exists p103_ref cascade');
    }

    // Both directions, so a difference is reported whichever side has it.
    expect(array_values(array_diff($migrated, $documented)))->toBe([], 'in the migration but not in the SQL reference')
        ->and(array_values(array_diff($documented, $migrated)))->toBe([], 'in the SQL reference but not in the migration')
        ->and(count($migrated))->toBeGreaterThan(100);
})->group('db');
