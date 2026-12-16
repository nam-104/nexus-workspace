<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\AuditLogger;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-12, step 12.1: the audit log is append-only for everyone, its rows are read only inside their tenant, a row is
// written only for the current tenant (or for none when there is none), and an entry lives and dies with its action.

/**
 * One entry, written past the logger with the owner's rights (BYPASSRLS), as set-up.
 */
function auditRow(?string $tenant, string $action = 'role.created'): string
{
    $id = (string) Str::uuid7();
    Fx::db()->table('audit_logs')->insert(['id' => $id, 'tenant_id' => $tenant, 'action' => $action]);

    return $id;
}

/** The SQLSTATE a statement fails with, or null. */
function auditFails(Closure $statement): ?string
{
    return Fx::sqlState($statement);
}

it('refuses to change, remove or empty the log, for the application, the super-admin and the owner alike', function (string $connection) {
    $tenant = Fx::tenant();
    $id = auditRow($tenant);
    $db = DB::connection($connection);

    $inTenant = fn (Closure $statement) => auditFails(fn () => $db->transaction(function () use ($db, $tenant, $statement) {
        $db->statement("select set_config('app.current_tenant_id', ?, true)", [$tenant]);
        $statement();
    }));

    expect($inTenant(fn () => $db->table('audit_logs')->where('id', $id)->update(['action' => 'nothing.happened'])))->toBe('42501')
        ->and($inTenant(fn () => $db->table('audit_logs')->where('id', $id)->delete()))->toBe('42501')
        ->and($inTenant(fn () => $db->statement('truncate audit_logs')))->toBe('42501')
        ->and(Fx::db()->table('audit_logs')->where('id', $id)->value('action'))->toBe('role.created');
})->with(['application' => 'pgsql', 'super-admin' => 'pgsql_admin'])->group('audit', 'rls', 'db');

it('stops the owner too: no row to change under row-level security, and the trigger once that is switched off', function () {
    $tenant = Fx::tenant();
    $id = auditRow($tenant);
    $owner = DB::connection('pgsql_migrate');
    $asOwner = fn (Closure $statement) => Fx::sqlState(fn () => $owner->transaction(function () use ($owner, $tenant, $statement) {
        $owner->statement("select set_config('app.current_tenant_id', ?, true)", [$tenant]);
        $statement();
    }));

    // FORCE ROW LEVEL SECURITY binds the owner, and there is no UPDATE or DELETE policy: nothing to change.
    $changed = $owner->transaction(function () use ($owner, $tenant, $id) {
        $owner->statement("select set_config('app.current_tenant_id', ?, true)", [$tenant]);

        return $owner->table('audit_logs')->where('id', $id)->update(['action' => 'nothing.happened']);
    });

    expect($changed)->toBe(0)
        ->and($asOwner(fn () => $owner->statement('truncate audit_logs')))->toBe('42501')
        // The owner may switch row-level security off; the trigger still refuses.
        ->and($asOwner(function () use ($owner, $id) {
            $owner->statement('alter table audit_logs disable row level security');
            $owner->table('audit_logs')->where('id', $id)->update(['action' => 'nothing.happened']);
        }))->toBe('42501')
        ->and($asOwner(function () use ($owner, $id) {
            $owner->statement('alter table audit_logs disable row level security');
            $owner->table('audit_logs')->where('id', $id)->delete();
        }))->toBe('42501')
        ->and(Fx::db()->table('audit_logs')->where('id', $id)->value('action'))->toBe('role.created');
})->group('audit', 'rls', 'db');

it('shows a tenant its own entries only, and the entries of no tenant to nobody', function () {
    $mine = Fx::tenant();
    $theirs = Fx::tenant();
    $own = auditRow($mine);
    auditRow($theirs);
    auditRow(null, 'auth.lockout');

    $seen = TenantRun::as($mine, fn () => DB::table('audit_logs')->pluck('id')->all());
    $outside = DB::table('audit_logs')->count();

    expect($seen)->toBe([$own])
        ->and($outside)->toBe(0)
        ->and(Fx::db()->table('audit_logs')->count())->toBe(3);
})->group('audit', 'rls', 'tenant');

it('writes an entry only for the current tenant, or for no tenant when there is none', function () {
    $mine = Fx::tenant();
    $theirs = Fx::tenant();
    $write = fn (?string $tenant) => DB::table('audit_logs')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'action' => 'x']);

    expect(Fx::sqlState(fn () => TenantRun::as($mine, fn () => $write($mine))))->toBeNull()
        ->and(Fx::sqlState(fn () => TenantRun::as($mine, fn () => $write(null))))->toBe('42501')
        ->and(Fx::sqlState(fn () => TenantRun::as($mine, fn () => $write($theirs))))->toBe('42501')
        ->and(Fx::sqlState(fn () => $write(null)))->toBeNull()
        ->and(Fx::sqlState(fn () => $write($mine)))->toBe('42501');
})->group('audit', 'rls');

it('records the tenant, the person, the address and the browser of the request, and hides secrets', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();
    $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Phone/1.0']);
    // Bound first: binding a request makes the auth manager install its own user resolver on it.
    app()->instance('request', $request);
    $request->setUserResolver(fn () => User::query()->find($user));

    TenantRun::as($tenant, fn () => app(AuditLogger::class)->record(
        'role.updated',
        'role',
        'r-1',
        ['name' => 'Old', 'password' => 'p4ss'],
        ['name' => 'New', 'nested' => ['api_token' => 't0k3n', 'kept' => 1]],
    ));

    $row = Fx::db()->table('audit_logs')->sole();

    expect($row->tenant_id)->toBe($tenant)
        ->and($row->actor_id)->toBe($user)
        ->and($row->action)->toBe('role.updated')
        ->and($row->resource_type)->toBe('role')
        ->and($row->resource_id)->toBe('r-1')
        ->and(json_decode($row->old_values, true))->toBe(['name' => 'Old', 'password' => '[hidden]'])
        // JSONB keeps its own key order.
        ->and(json_decode($row->new_values, true))->toEqual(['name' => 'New', 'nested' => ['api_token' => '[hidden]', 'kept' => 1]])
        ->and($row->ip_address)->toBe('203.0.113.9')
        ->and($row->user_agent)->toBe('Phone/1.0');
})->group('audit');

it('records no actor for an integration token, and no tenant outside a workspace', function () {
    $request = Request::create('/');
    app()->instance('request', $request);
    $request->setUserResolver(fn () => new class
    {
        public function getAuthIdentifier(): string
        {
            return 'a-workspace';
        }
    });

    app(AuditLogger::class)->record('auth.lockout', newValues: ['email' => 'someone@example.test']);

    $row = Fx::db()->table('audit_logs')->sole();
    expect($row->actor_id)->toBeNull()->and($row->tenant_id)->toBeNull()->and($row->old_values)->toBeNull();
})->group('audit');

it('keeps an entry only if the action that wrote it is kept', function () {
    $tenant = Fx::tenant();

    try {
        TenantRun::as($tenant, function () {
            app(AuditLogger::class)->record('role.created', 'role', 'r-1');

            throw new RuntimeException('the action failed after logging');
        });
    } catch (RuntimeException) {
    }
    TenantRun::as($tenant, fn () => app(AuditLogger::class)->record('role.created', 'role', 'r-2'));

    expect(Fx::db()->table('audit_logs')->pluck('resource_id')->all())->toBe(['r-2']);
})->group('audit');

it('writes on the connection of the action, inside its transaction', function () {
    $tenant = Fx::tenant();
    /** @var Connection $admin */
    $admin = DB::connection('pgsql_admin');

    $admin->beginTransaction();
    app(AuditLogger::class)->record('tenant.created', 'tenant', $tenant, connection: 'pgsql_admin');
    $inside = $admin->table('audit_logs')->count();
    $admin->rollBack();

    expect($inside)->toBe(1)->and(Fx::db()->table('audit_logs')->count())->toBe(0);
})->group('audit');

it('records the actor it is given over the caller of the request, and the caller when none is given', function () {
    $tenant = Fx::tenant();
    [$caller, $onBehalfOf] = [Fx::user(), Fx::user()];
    $request = Request::create('/', 'POST');
    app()->instance('request', $request);
    $request->setUserResolver(fn () => User::query()->find($caller));

    TenantRun::as($tenant, function () use ($onBehalfOf) {
        app(AuditLogger::class)->record('employee.imported', 'import_job', 'j-1');
        app(AuditLogger::class)->record('employee.imported', 'import_job', 'j-2', actorId: $onBehalfOf);
    });
    // Work in the queue has no caller at all: the actor it names is the only one there is.
    $request->setUserResolver(fn () => null);
    TenantRun::as($tenant, fn () => app(AuditLogger::class)->record('employee.imported', 'import_job', 'j-3', actorId: $onBehalfOf));
    TenantRun::as($tenant, fn () => app(AuditLogger::class)->record('employee.imported', 'import_job', 'j-4'));

    $actors = Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->orderBy('resource_id')->pluck('actor_id', 'resource_id')->all();
    expect($actors)->toBe(['j-1' => $caller, 'j-2' => $onBehalfOf, 'j-3' => $onBehalfOf, 'j-4' => null]);
})->group('audit');
