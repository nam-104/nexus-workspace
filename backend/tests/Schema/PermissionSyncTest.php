<?php

use App\Modules\Authorization\Application\Catalog\PermissionSyncResult;
use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-10 (step 10.1): the permissions table is a copy of PermissionCatalog, kept in step after every migration,
// and the application role cannot change it.

/** @return array<string, array{module: string, description: string|null, deprecated: bool}> */
function permissionRows(): array
{
    $rows = [];
    foreach (Fx::db()->table('permissions')->orderBy('action')->get() as $row) {
        $rows[(string) $row->action] = ['module' => (string) $row->module, 'description' => $row->description, 'deprecated' => $row->deprecated_at !== null];
    }

    return $rows;
}

/**
 * The catalog with some codes left out and others added, as a later version of the code would have it.
 *
 * @param  list<string>  $codes
 * @return list<PermissionDefinition>
 */
function catalogWithout(array $codes, PermissionDefinition ...$extra): array
{
    return [...array_values(array_filter(PermissionCatalog::all(), fn (PermissionDefinition $d) => ! in_array($d->code, $codes, true))), ...array_values($extra)];
}

/**
 * @param  list<PermissionDefinition>  $definitions
 */
function sync(array $definitions): PermissionSyncResult
{
    return app(SyncPermissions::class)($definitions);
}

it('fills the permissions table with the catalog when the database is migrated', function () {
    $expected = [];
    foreach (PermissionCatalog::all() as $d) {
        $expected[$d->code] = ['module' => $d->module(), 'description' => $d->description, 'deprecated' => false];
    }
    ksort($expected);

    expect(permissionRows())->toBe($expected);
})->group('db', 'rbac');

it('changes nothing when the catalog did not change', function () {
    $before = Fx::db()->table('permissions')->orderBy('action')->get(['id', 'action', 'created_at', DB::raw('xmin::text as version')])->all();

    $result = sync(PermissionCatalog::all());

    expect($result->changedNothing())->toBeTrue()
        ->and(Fx::db()->table('permissions')->orderBy('action')->get(['id', 'action', 'created_at', DB::raw('xmin::text as version')])->all())
        ->toEqual($before, 'no row rewritten');
})->group('db', 'rbac');

it('marks a permission that left the catalog as deprecated, keeping the row and the roles that hold it', function () {
    $tenant = Fx::tenant();
    $role = Fx::role($tenant);
    $id = Fx::db()->table('permissions')->where('action', 'audit.view')->value('id');
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenant, 'role_id' => $role, 'permission_id' => $id, 'data_scope' => 'TENANT']);

    $result = sync(catalogWithout(['audit.view']));

    expect($result->deprecated)->toBe(['audit.view'])
        ->and($result->created)->toBe([])
        ->and(permissionRows()['audit.view']['deprecated'])->toBeTrue()
        ->and(collect(permissionRows())->where('deprecated', true)->keys()->all())->toBe(['audit.view'])
        ->and(Fx::db()->table('role_permissions')->where('permission_id', $id)->count())->toBe(1);

    expect(sync(catalogWithout(['audit.view']))->changedNothing())->toBeTrue('already deprecated');
})->group('db', 'rbac');

it('brings a deprecated permission back, under the same id, when it returns to the catalog', function () {
    $id = Fx::db()->table('permissions')->where('action', 'audit.view')->value('id');
    sync(catalogWithout(['audit.view']));

    $result = sync(PermissionCatalog::all());

    expect($result->restored)->toBe(['audit.view'])
        ->and($result->updated)->toBe([])
        ->and(permissionRows()['audit.view']['deprecated'])->toBeFalse()
        ->and(Fx::db()->table('permissions')->where('action', 'audit.view')->value('id'))->toBe($id);
})->group('db', 'rbac');

it('adds a new permission and reports it, so built-in roles can receive their defaults', function () {
    $result = sync(catalogWithout([], new PermissionDefinition('project.view', 'View projects', true)));

    expect($result->created)->toBe(['project.view'])
        ->and($result->deprecated)->toBe([])
        ->and(permissionRows()['project.view'])->toBe(['module' => 'project', 'description' => 'View projects', 'deprecated' => false]);
})->group('db', 'rbac');

it('updates the description of a permission without changing its id', function () {
    $id = Fx::db()->table('permissions')->where('action', 'role.view')->value('id');

    $result = sync(catalogWithout(['role.view'], new PermissionDefinition('role.view', 'See roles')));

    expect($result->updated)->toBe(['role.view'])
        ->and(permissionRows()['role.view']['description'])->toBe('See roles')
        ->and(Fx::db()->table('permissions')->where('action', 'role.view')->value('id'))->toBe($id);
})->group('db', 'rbac');

it('deprecates rows that never came from the catalog', function () {
    Fx::db()->table('permissions')->insert(['module' => 'employee', 'action' => 'employee.teleport']);

    expect(sync(PermissionCatalog::all())->deprecated)->toBe(['employee.teleport']);
})->group('db', 'rbac');

it('refuses an empty catalog instead of deprecating everything', function () {
    expect(fn () => sync([]))->toThrow(LogicException::class)
        ->and(collect(permissionRows())->where('deprecated', true)->all())->toBe([]);
})->group('db', 'rbac');

it('lets the application role read the permissions but not write them', function () {
    $app = DB::connection('pgsql');

    expect($app->table('permissions')->count())->toBe(count(PermissionCatalog::all()))
        ->and(Fx::sqlState(fn () => $app->table('permissions')->insert(['module' => 'role', 'action' => 'role.everything'])))->toBe('42501')
        ->and(Fx::sqlState(fn () => $app->table('permissions')->where('action', 'role.view')->update(['description' => 'x'])))->toBe('42501')
        ->and(Fx::sqlState(fn () => $app->table('permissions')->where('action', 'role.view')->delete()))->toBe('42501')
        ->and(Fx::sqlState(fn () => $app->statement('TRUNCATE permissions CASCADE')))->toBe('42501')
        ->and(Fx::sqlState(fn () => app(SyncPermissions::class)(PermissionCatalog::all(), 'pgsql')))->toBe('42501', 'nor sync on its connection');
})->group('db', 'rbac', 'sec');

it('syncs from the command line and says when nothing changed', function () {
    Fx::db()->table('permissions')->where('action', 'audit.view')->delete();

    expect(Artisan::call('authorization:sync-permissions'))->toBe(0)
        ->and(Artisan::output())->toContain('audit.view')->toContain('created');

    expect(Artisan::call('authorization:sync-permissions'))->toBe(0)
        ->and(Artisan::output())->toContain('Permissions are up to date ('.count(PermissionCatalog::all()).')');
})->group('db', 'rbac');

it('syncs after migrations run forwards, not on a rollback or a dry run', function () {
    $missing = fn () => ! array_key_exists('audit.view', permissionRows());
    $migrator = app(Migrator::class);
    $previous = $migrator->getConnection();
    $migrator->setConnection('pgsql_migrate');

    try {
        Fx::db()->table('permissions')->where('action', 'audit.view')->delete();

        event(new MigrationsEnded('down'));
        expect($missing())->toBeTrue('not on a rollback');

        event(new MigrationsEnded('up', ['pretend' => true]));
        expect($missing())->toBeTrue('not on a dry run');

        event(new MigrationsEnded('up'));
        expect($missing())->toBeFalse('after migrating');
    } finally {
        $migrator->setConnection($previous);
    }
})->group('db', 'rbac');

it('leaves a database without the catalog column alone', function () {
    $migrator = app(Migrator::class);
    $previous = $migrator->getConnection();

    try {
        // Back to just before the migration that adds the column, however many came after it.
        $steps = count(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $file) => basename($file) >= '2026_11_04_000001'));
        expect(Artisan::call('migrate:rollback', ['--database' => 'pgsql_migrate', '--step' => $steps, '--force' => true]))->toBe(0);
        $migrator->setConnection('pgsql_migrate');

        event(new MigrationsEnded('up'));

        expect(DB::connection('pgsql_migrate')->getSchemaBuilder()->hasColumn('permissions', 'deprecated_at'))->toBeFalse();
    } finally {
        $migrator->setConnection($previous);
    }
})->group('db', 'rbac');
