<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\WorkspaceMembership;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-01, step 1.2: the PARTICIPANT data scope reaches the project workspaces a person is an active member of, and
// the other four scopes still work next to it. The permission is a stand-in made here ("project_workspace.view"): the
// scope is tested on its own, the catalog gets its workspace permissions in the same step but the evaluator does not
// depend on their names. Expectations are typed in, not computed from the code.

/**
 * A tenant with workspaces alpha (ann, bob), beta (bob), gamma (nobody) and delta (ann; soft-deleted). cid is a member of
 * alpha whose tenant membership is suspended, dee is a member of beta whose tenant membership is soft-deleted, and eve
 * is in no workspace.
 *
 * @return array{tenant: string, ws: array<string, string>, people: array<string, User>, members: array<string, string>}
 */
function participantWorld(): array
{
    $tenant = Fx::tenant();
    $ws = [];
    foreach (['alpha', 'beta', 'gamma', 'delta'] as $code) {
        $ws[$code] = Fx::workspace($tenant, $code);
    }

    $people = [];
    $members = [];
    foreach (['ann', 'bob', 'cid', 'dee', 'eve'] as $name) {
        $people[$name] = User::factory()->state(['password_hash' => 'password'])->create();
        $members[$name] = Fx::membership($tenant, (string) $people[$name]->id, match ($name) {
            'cid' => 'SUSPENDED',
            default => 'ACTIVE',
        }, deleted: $name === 'dee');
    }

    foreach ([['alpha', 'ann'], ['alpha', 'bob'], ['beta', 'bob'], ['alpha', 'cid'], ['beta', 'dee'], ['delta', 'ann']] as [$workspace, $person]) {
        Fx::workspaceMember($tenant, $ws[$workspace], $members[$person]);
    }
    Fx::db()->table('workspaces')->where('id', $ws['delta'])->update(['deleted_at' => now()]);

    return compact('tenant', 'ws', 'people', 'members');
}

/** A permission of this test, held by the person at the given scope (written by hand, like the tests of the other scopes). */
function participantGrant(string $tenant, User $person, string $scope, string $permission = 'project_workspace.view'): void
{
    $id = Fx::db()->table('permissions')->where('action', $permission)->value('id')
        ?? Fx::db()->table('permissions')->insertGetId(['action' => $permission, 'module' => 'participant_probe', 'description' => 'Test probe']);
    $role = Fx::role($tenant, 'probe_'.substr(md5($person->id.$scope), 0, 8));
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope, 'permission_id' => $id]);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $person->id, 'role_id' => $role]);
}

function participantRequest(?User $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $caller);

    return $request;
}

/**
 * The codes of the workspaces a request reaches with the probe permission, by the filtered query and by asking about every
 * workspace one by one (live and deleted alike, so the two are compared on the same rows). Both must be the same list.
 *
 * @return array{query: list<string>, records: list<string>}
 */
function participantReached(string $tenant, Request $request): array
{
    return TenantRun::as($tenant, function () use ($request) {
        $filter = app(DataScopeFilter::class);
        $query = Workspace::query();
        $filter->apply($query, $request, 'project_workspace.view', ScopeColumns::workspaces());
        $covered = Workspace::query()->get()->filter(fn ($workspace) => $filter->covers($request, 'project_workspace.view', $workspace));

        return [
            'query' => array_values(array_map('strval', $query->orderBy('code')->pluck('code')->all())),
            'records' => array_values(array_map('strval', $covered->pluck('code')->sort()->values()->all())),
        ];
    });
}

/**
 * @param  array<int, string>  $names
 * @return array{query: list<string>, records: list<string>}
 */
function participantCodes(array $names): array
{
    $names = array_values($names);

    return ['query' => $names, 'records' => $names];
}

it('reaches the live workspaces a person is an active member of, and nothing else', function (string $name, array $codes) {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people'][$name], 'PARTICIPANT');

    expect(participantReached($world['tenant'], participantRequest($world['people'][$name])))->toBe(participantCodes($codes));
})->with([
    'in one' => ['ann', ['alpha']],
    'in two' => ['bob', ['alpha', 'beta']],
    'suspended member' => ['cid', []],
    'soft-deleted member' => ['dee', []],
    'in none' => ['eve', []],
])->group('db', 'scope', 'rbac');

it('stops reaching a workspace on the next request after the person is taken out of it', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['bob'], 'PARTICIPANT');
    expect(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe(participantCodes(['alpha', 'beta']));

    Fx::db()->table('workspace_members')->where('workspace_id', $world['ws']['alpha'])->where('tenant_user_id', $world['members']['bob'])->delete();
    expect(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe(participantCodes(['beta']));

    // Suspending the membership has the same effect without touching workspace_members; reactivating gives it back.
    Fx::db()->table('tenant_users')->where('id', $world['members']['bob'])->update(['status' => 'SUSPENDED']);
    expect(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe(participantCodes([]));
    Fx::db()->table('tenant_users')->where('id', $world['members']['bob'])->update(['status' => 'ACTIVE']);
    expect(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe(participantCodes(['beta']));
})->group('db', 'scope', 'rbac');

it('does not hand a workspace of an earlier membership to a person who left and came back', function () {
    $world = participantWorld();
    $bob = $world['people']['bob'];
    participantGrant($world['tenant'], $bob, 'PARTICIPANT');

    // bob leaves (soft delete) and is taken in again: a new tenant_users row, which belongs to no workspace yet.
    Fx::db()->table('tenant_users')->where('id', $world['members']['bob'])->update(['deleted_at' => now()]);
    Fx::membership($world['tenant'], (string) $bob->id);

    expect(participantReached($world['tenant'], participantRequest($bob)))->toBe(participantCodes([]));
})->group('db', 'scope', 'rbac');

it('reaches every workspace with TENANT, and the wider of two roles when a person holds PARTICIPANT and TENANT', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['ann'], 'TENANT');
    participantGrant($world['tenant'], $world['people']['bob'], 'PARTICIPANT');
    participantGrant($world['tenant'], $world['people']['bob'], 'TENANT');

    // delta is soft-deleted, so the model query leaves it out; TENANT lets every other row through.
    $visible = participantCodes(['alpha', 'beta', 'gamma']);

    expect(participantReached($world['tenant'], participantRequest($world['people']['ann'])))->toBe($visible)
        ->and(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe($visible);
})->group('db', 'scope', 'rbac');

it('keeps the widest scope in a mix of PARTICIPANT, TEAM, DEPARTMENT and TENANT', function () {
    expect(DataScope::widest(DataScope::Participant, DataScope::Own))->toBe(DataScope::Participant)
        ->and(DataScope::widest(DataScope::Participant, DataScope::Team))->toBe(DataScope::Team)
        ->and(DataScope::widest(DataScope::Participant, DataScope::Department))->toBe(DataScope::Department)
        ->and(DataScope::widest(DataScope::Participant, DataScope::Tenant, DataScope::Team))->toBe(DataScope::Tenant);
})->group('scope', 'rbac');

it('gives the scope the checker names when a person holds the same permission at several scopes', function (array $scopes, string $expected) {
    $world = participantWorld();
    foreach ($scopes as $scope) {
        participantGrant($world['tenant'], $world['people']['ann'], $scope);
    }

    $scope = TenantRun::as($world['tenant'], fn () => app(PermissionChecker::class)->scope((string) $world['people']['ann']->id, 'project_workspace.view'));

    expect($scope?->value)->toBe($expected);
})->with([
    'participant and team' => [['PARTICIPANT', 'TEAM'], 'TEAM'],
    'participant and department' => [['PARTICIPANT', 'DEPARTMENT'], 'DEPARTMENT'],
    'participant and tenant' => [['PARTICIPANT', 'TENANT'], 'TENANT'],
    'participant and own' => [['PARTICIPANT', 'OWN'], 'PARTICIPANT'],
])->group('db', 'scope', 'rbac');

it('reaches nothing for a table that has no workspace column, and says so in the log', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['ann'], 'PARTICIPANT');
    $request = participantRequest($world['people']['ann']);
    $logger = Log::spy();

    TenantRun::as($world['tenant'], function () use ($request) {
        $query = DB::table('departments');
        app(DataScopeFilter::class)->apply($query, $request, 'project_workspace.view', ScopeColumns::departments());

        expect($query->count())->toBe(0);
    });

    $logger->shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'data_scope_participant_not_applicable') && str_contains($message, 'project_workspace.view'))->atLeast()->once();
})->group('db', 'scope', 'rbac');

it('narrows a table that has a workspace column by it', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['bob'], 'PARTICIPANT');
    // The rows of workspace_members have a workspace column too: bob reaches the rows of alpha and beta (5 of the 6).
    $rows = TenantRun::as($world['tenant'], function () use ($world) {
        $query = DB::table('workspace_members');
        app(DataScopeFilter::class)->apply($query, participantRequest($world['people']['bob']), 'project_workspace.view', new ScopeColumns(null, null, null, 'workspace_members.workspace_id'));

        return $query->count();
    });

    expect($rows)->toBe(5);
})->group('db', 'scope', 'rbac');

it('reaches nothing for a caller that is not a person, and for someone who does not hold the permission', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['ann'], 'PARTICIPANT');

    expect(participantReached($world['tenant'], participantRequest(null)))->toBe(participantCodes([]))
        ->and(participantReached($world['tenant'], participantRequest($world['people']['bob'])))->toBe(participantCodes([]));
})->group('db', 'scope', 'rbac');

it('does not see the workspaces of another tenant', function () {
    $world = participantWorld();
    $other = participantWorld();
    // The same person belongs to both tenants: only the members of the tenant in context count.
    $ann = $world['people']['ann'];
    $otherMember = Fx::membership($other['tenant'], (string) $ann->id);
    Fx::workspaceMember($other['tenant'], $other['ws']['gamma'], $otherMember);
    participantGrant($world['tenant'], $ann, 'PARTICIPANT');
    participantGrant($other['tenant'], $ann, 'PARTICIPANT');

    expect(participantReached($world['tenant'], participantRequest($ann)))->toBe(participantCodes(['alpha']))
        ->and(participantReached($other['tenant'], participantRequest($ann)))->toBe(participantCodes(['gamma']))
        ->and(TenantRun::as($world['tenant'], fn () => app(WorkspaceMembership::class)->workspaceIdsOf((string) $ann->id)))->toBe([$world['ws']['alpha']])
        ->and(app(WorkspaceMembership::class)->workspaceIdsOf((string) $ann->id))->toBe([]);
})->group('db', 'scope', 'rbac', 'tenant');

it('asks a fixed number of statements, however many workspaces it checks', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['bob'], 'PARTICIPANT');
    foreach (range(1, 20) as $i) {
        Fx::workspaceMember($world['tenant'], Fx::workspace($world['tenant'], 'extra'.$i), $world['members']['bob']);
    }
    $request = participantRequest($world['people']['bob']);

    $statements = 0;
    TenantRun::as($world['tenant'], function () use ($request, &$statements) {
        $filter = app(DataScopeFilter::class);
        $records = Workspace::query()->get();
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements++;
        });
        foreach ($records as $workspace) {
            $filter->covers($request, 'project_workspace.view', $workspace);
        }
    });

    // One lookup of the permission scope and one of the workspaces; the 23 rows add none.
    expect($statements)->toBeLessThanOrEqual(6);
})->group('db', 'scope', 'rbac');

it('can be asked for a person who is not the caller', function () {
    $world = participantWorld();
    participantGrant($world['tenant'], $world['people']['bob'], 'PARTICIPANT');
    $answers = TenantRun::as($world['tenant'], fn () => array_map(
        fn (string $code) => app(DataScopeFilter::class)->coversForUser((string) $world['people']['bob']->id, 'project_workspace.view', Workspace::query()->where('code', $code)->firstOrFail()),
        ['alpha', 'beta', 'gamma'],
    ));

    expect($answers)->toBe([true, true, false]);
})->group('db', 'scope', 'rbac');
