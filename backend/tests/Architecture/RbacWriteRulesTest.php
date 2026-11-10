<?php

use Tests\Architecture\SourceScanner;

// Rule of docs/plan/p1-10-rbac-ke-hoach.md (section 8): the cache of permissions is refreshed by the events of the
// models Role, RolePermission and UserRole. A write that skips those events leaves people with their old permissions
// for up to the cache's time to live, so such writes are kept out of the application code.

const RBAC_MODELS = 'app/Modules/Authorization/Infrastructure/Persistence/Models/';

/** The one place that writes these tables by SQL: it announces the change itself (PermissionCacheVersion::bumpGlobal). */
const RBAC_SYNC = 'app/Modules/Authorization/Application/Catalog/SyncPermissions.php';

/** The only places that change the permissions of a role through the relation, which sends no model events. */
const RBAC_PIVOT_WRITERS = [
    'app/Modules/Authorization/Application/Roles/ManageRoles.php',
    'app/Modules/Authorization/Application/Roles/ProvisionSystemRoles.php',
];

/**
 * Writes to roles, role_permissions or user_roles that do not go through the model events.
 *
 * @return list<string>
 */
function rbacWritesWithoutEvents(string $path, string $source): array
{
    if (str_starts_with($path, RBAC_MODELS)) {
        return [];
    }

    $code = SourceScanner::code($source);
    $found = [];
    $tables = '(?:roles|role_permissions|user_roles)';

    if ($path !== RBAC_SYNC && preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+(?:ONLY\s+)?'.$tables.'\b/i', $code) === 1) {
        $found[] = 'writes a role table with raw SQL';
    }

    $write = 'insert|insertOrIgnore|insertGetId|insertUsing|upsert|update|updateOrInsert|delete|truncate|increment|decrement';

    foreach (explode(';', $code) as $statement) {
        // Query builder on a role table, with or without an alias ("user_roles as ur"), that changes rows.
        if ($path !== RBAC_SYNC
            && preg_match('/table\s*\(\s*[\'"]'.$tables.'(?:\s+as\s+\w+)?[\'"]/i', $statement) === 1
            && preg_match('/->(?:'.$write.')\s*\(/', $statement) === 1) {
            $found[] = 'writes a role table through the query builder';
        }

        // Statements that name one of the models and then change many rows at once, or silence the events.
        if (preg_match('/\b(?:Role|RolePermission|UserRole)::/', $statement) !== 1) {
            continue;
        }
        if (preg_match('/->(?:update|delete|forceDelete|insert|upsert|insertOrIgnore|increment|decrement|truncate)\s*\(|::(?:insert|insertOrIgnore|upsert|destroy|truncate|withoutEvents|unguarded)\s*\(|Quietly\s*\(/', $statement) === 1) {
            $found[] = 'changes role rows in bulk or without events: '.trim((string) preg_replace('/\s+/', ' ', $statement));
        }
    }

    // On an instance there is no class name to see; the authorization module has no business silencing events at all.
    if (str_starts_with($path, 'app/Modules/Authorization/') && preg_match('/Quietly\s*\(|::withoutEvents\s*\(/', $code) === 1) {
        $found[] = 'silences model events';
    }

    if (! in_array($path, RBAC_PIVOT_WRITERS, true)
        && preg_match('/->permissions\s*\(\s*\)\s*->(?:attach|detach|sync|syncWithoutDetaching|toggle|updateExistingPivot)\s*\(/', $code) === 1) {
        $found[] = 'changes the permissions of a role through the relation (ManageRoles does it and announces the change)';
    }

    return $found;
}

it('keeps every write to roles, role grants and role assignments on the model events', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        foreach (rbacWritesWithoutEvents($path, $source) as $problem) {
            $violations[] = "$path $problem";
        }
    }

    expect($violations)->toBe([]);
});

it('catches a write that skips the model events, and only that', function (string $path, string $source, int $problems) {
    expect(rbacWritesWithoutEvents($path, "<?php\n".$source))->toHaveCount($problems);
})->with([
    'query builder insert' => ['app/Modules/X/A.php', "DB::table('user_roles')->insert(['a' => 1]);", 1],
    'connection builder delete' => ['app/Modules/X/A.php', "\$db->table(\"role_permissions\")->where('a', 1)->delete();", 1],
    'raw sql' => ['app/Modules/X/A.php', "DB::statement('DELETE FROM user_roles WHERE role_id = ?', [1]);", 1],
    'raw sql update, lower case' => ['app/Modules/X/A.php', "DB::statement('update roles set name = ?');", 1],
    'mass delete through the model' => ['app/Modules/X/A.php', "UserRole::query()\n    ->where('user_id', 1)\n    ->delete();", 1],
    'mass update through the model' => ['app/Modules/X/A.php', "Role::query()->where('id', 1)->update(['name' => 'x']);", 1],
    'destroy by id' => ['app/Modules/X/A.php', 'Role::destroy(1);', 1],
    'events switched off' => ['app/Modules/X/A.php', 'Role::withoutEvents(fn () => 1);', 1],
    'quiet save' => ['app/Modules/X/A.php', 'UserRole::query()->first()->saveQuietly();', 1],
    'query builder insert with an alias' => ['app/Modules/X/A.php', "DB::table('user_roles as ur')->insert([]);", 1],
    'quiet save on an instance in the module' => ['app/Modules/Authorization/Application/Roles/X.php', '$role->saveQuietly();', 1],
    'quiet save outside the module' => ['app/Modules/Hrm/X.php', '$employee->saveQuietly();', 0],
    'pivot attach elsewhere' => ['app/Modules/X/A.php', '$role->permissions()->attach([1]);', 1],
    'pivot detach in ManageRoles' => ['app/Modules/Authorization/Application/Roles/ManageRoles.php', '$role->permissions()->detach([1]);', 0],
    'the sync command writes by SQL' => ['app/Modules/Authorization/Application/Catalog/SyncPermissions.php', "DB::statement('INSERT INTO role_permissions (a) VALUES (1)');", 0],
    'the sync file may not delete in bulk through a model' => ['app/Modules/Authorization/Application/Catalog/SyncPermissions.php', 'Role::query()->delete();', 1],
    'inside the models' => ['app/Modules/Authorization/Infrastructure/Persistence/Models/UserRole.php', "DB::table('user_roles')->insert([]);", 0],
    'reads are fine' => ['app/Modules/X/A.php', "DB::table('roles')->get();\nDB::table('user_roles as ur')->join('x', 'a', 'b')->get();\nUserRole::query()->where('a', 1)->exists();\n\$assignment->delete();\n\$role->save();", 0],
    'a comment that names it' => ['app/Modules/X/A.php', "// DB::table('user_roles')->insert([]);\nreturn 1;", 0],
    'another table' => ['app/Modules/X/A.php', "DB::table('tenant_users')->update(['a' => 1]);\nDB::table('permissions')->insert([]);", 0],
]);
