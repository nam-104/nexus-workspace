<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\RoleInspector;

// Through PgBouncer (transaction pooling) every connection must still run as the expected role, with the same
// attributes as a direct connection. Set NEXUS_REQUIRE_POOL=1 (CI does) to fail instead of skip when the pooler is down.

/**
 * Registers and returns a connection that uses the credentials of a direct connection but goes through PgBouncer.
 */
function pooledConnectionFor(string $directConnection): string
{
    $name = 'pooled_'.$directConnection;
    $direct = config('database.connections.'.$directConnection);
    $pooler = config('database.connections.pgsql_pooled');

    config(['database.connections.'.$name => [...$direct, 'port' => $pooler['port']]]);

    return $name;
}

it('keeps each role through the pooler', function (string $directConnection, string $expectedRole) {
    $connection = pooledConnectionFor($directConnection);

    try {
        $role = RoleInspector::currentRole($connection);
    } catch (QueryException $e) {
        if (getenv('NEXUS_REQUIRE_POOL')) {
            throw $e;
        }

        Assert::markTestSkipped('PgBouncer is not reachable: '.$e->getMessage());
    }

    expect($role)->toBe($expectedRole)
        ->and(RoleInspector::violations($connection))
        ->toEqual(RoleInspector::violations($directConnection));
})->with([
    'application' => ['pgsql', 'nexus_app'],
    'migration' => ['pgsql_migrate', 'nexus_owner'],
    'admin' => ['pgsql_admin', 'nexus_rls_bypass'],
])->group('db');

it('refuses roles that are not one of the three application roles', function () {
    $connection = pooledConnectionFor('pgsql');
    config(['database.connections.'.$connection.'.username' => 'postgres', 'database.connections.'.$connection.'.password' => 'not-the-password']);
    DB::purge($connection);

    expect(fn () => DB::connection($connection)->selectOne('select 1'))->toThrow(QueryException::class);
})->group('db', 'sec');
