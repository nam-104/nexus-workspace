<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ProjectMembership;
use App\Shared\Contracts\ScopeColumns;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-02, step 2.2: PARTICIPANT on projects reaches the projects a person is an active member of, and every project
// of a workspace they are an active OWNER of; nothing through being a plain member or viewer of the workspace. The
// permission is the real project.view of the catalog. Expectations are typed in, not computed.

/** project.view held by the person at the given scope, in a role of its own (written by hand, like the other scope tests). */
function projectScopeGrant(string $tenant, User $person, string $scope, string $permission = 'project.view'): void
{
    $role = Fx::role($tenant, 'probe_'.substr(md5($person->id.$scope), 0, 8));
    Fx::db()->table('role_permissions')->insert([
        'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
        'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
    ]);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $person->id, 'role_id' => $role]);
}

function projectScopeRequest(?User $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $caller);

    return $request;
}

/**
 * @param  array<int, string>  $codes
 * @return array{query: list<string>, records: list<string>}
 */
function projectScopeCodes(array $codes): array
{
    $codes = array_values($codes);

    return ['query' => $codes, 'records' => $codes];
}

/**
 * Workspaces alpha (projects A1, A2, and A3 soft-deleted), beta (B1), and gone (soft-deleted, with a live project G1).
 *
 * - own: OWNER of alpha.                      - mem: MEMBER of alpha, in A1.
 * - vie: VIEWER of alpha, in no project.      - both: OWNER of alpha, in B1.
 * - dup: OWNER of alpha and in A1 as well.    - sus: OWNER of alpha and in B1, tenant membership suspended.
 * - left: in A1, tenant membership soft-deleted.
 * - ghost: OWNER of gone and in G1.            - eve: in nothing.
 *
 * @return array{tenant: string, ws: array<string, string>, projects: array<string, string>, people: array<string, User>, members: array<string, string>}
 */
function projectScopeWorld(): array
{
    $tenant = Fx::tenant();
    $ws = [];
    foreach (['alpha', 'beta', 'gone'] as $code) {
        $ws[$code] = Fx::workspace($tenant, $code);
    }
    $projects = [];
    foreach (['A1' => 'alpha', 'A2' => 'alpha', 'A3' => 'alpha', 'B1' => 'beta', 'G1' => 'gone'] as $code => $workspace) {
        $projects[$code] = Fx::project($tenant, $ws[$workspace], $code);
    }
    Fx::db()->table('projects')->where('id', $projects['A3'])->update(['deleted_at' => now()]);

    $people = [];
    $members = [];
    foreach (['own', 'mem', 'vie', 'both', 'dup', 'sus', 'left', 'ghost', 'eve'] as $name) {
        $people[$name] = User::factory()->state(['password_hash' => 'password'])->create();
        $members[$name] = Fx::membership($tenant, (string) $people[$name]->id, $name === 'sus' ? 'SUSPENDED' : 'ACTIVE', deleted: $name === 'left');
    }

    foreach ([['own', 'alpha', 'OWNER'], ['mem', 'alpha', 'MEMBER'], ['vie', 'alpha', 'VIEWER'], ['both', 'alpha', 'OWNER'], ['dup', 'alpha', 'OWNER'], ['sus', 'alpha', 'OWNER'], ['ghost', 'gone', 'OWNER']] as [$person, $workspace, $role]) {
        Fx::workspaceMember($tenant, $ws[$workspace], $members[$person], $role);
    }
    foreach ([['mem', 'A1'], ['both', 'B1'], ['dup', 'A1'], ['sus', 'B1'], ['left', 'A1'], ['ghost', 'G1']] as [$person, $project]) {
        Fx::projectMember($tenant, $projects[$project], $members[$person]);
    }
    // A project member in another tenant, with the same codes: never reached from this one.
    $other = Fx::tenant();
    $otherMember = Fx::membership($other, (string) $people['mem']->id);
    Fx::projectMember($other, Fx::project($other, Fx::workspace($other, 'alpha'), 'A2'), $otherMember);
    Fx::workspaceMember($other, Fx::workspace($other, 'beta'), $otherMember, 'OWNER');

    Fx::db()->table('workspaces')->where('id', $ws['gone'])->update(['deleted_at' => now()]);

    return compact('tenant', 'ws', 'projects', 'people', 'members');
}

/**
 * The codes of the projects a person reaches with project.view, by the filtered query and by asking about every live
 * project one by one (the rows a route can load). Both must be the same list.
 *
 * @return array{query: list<string>, records: list<string>}
 */
function projectScopeReached(string $tenant, ?User $person): array
{
    $request = projectScopeRequest($person);

    return TenantRun::as($tenant, function () use ($request) {
        $filter = app(DataScopeFilter::class);
        $query = Project::query();
        $filter->apply($query, $request, 'project.view', ScopeColumns::projects());
        $covered = Project::query()->get()->filter(fn ($project) => $filter->covers($request, 'project.view', $project));

        return [
            'query' => array_values(array_map('strval', $query->orderBy('code')->pluck('code')->all())),
            'records' => array_values(array_map('strval', $covered->pluck('code')->sort()->values()->all())),
        ];
    });
}

it('reaches the live projects a person is in, and every live project of a workspace they own, and nothing else', function (string $name, array $codes) {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people'][$name], 'PARTICIPANT', 'project.view');

    expect(projectScopeReached($world['tenant'], $world['people'][$name]))->toBe(projectScopeCodes($codes));
})->with([
    'owner of the workspace: its live projects' => ['own', ['A1', 'A2']],
    'member of the workspace: only the project they are in' => ['mem', ['A1']],
    'viewer of the workspace, in no project' => ['vie', []],
    'owner of one workspace, in a project of another' => ['both', ['A1', 'A2', 'B1']],
    'owner and in a project of the same workspace: each once' => ['dup', ['A1', 'A2']],
    'suspended in the tenant' => ['sus', []],
    'left the tenant' => ['left', []],
    'owner of a deleted workspace, in its project' => ['ghost', []],
    'in nothing' => ['eve', []],
])->group('db', 'scope', 'rbac');

it('answers projectIdsOf in one statement, with no project twice', function () {
    $world = projectScopeWorld();
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count) {
        $count++;
    });

    $ids = TenantRun::as($world['tenant'], function () use ($world, &$count) {
        $count = 0;

        return app(ProjectMembership::class)->projectIdsOf((string) $world['people']['dup']->id);
    });

    expect($count)->toBe(1)
        ->and($ids)->toHaveCount(2)
        ->and($ids)->toEqualCanonicalizing([$world['projects']['A1'], $world['projects']['A2']])
        ->and(app(ProjectMembership::class)->projectIdsOf((string) $world['people']['own']->id))->toBe([]); // no tenant context
})->group('db', 'scope');

// Asked of the contract itself: the permission check already turns a suspended or departed person away, so the scope tests
// above could not tell whether the contract skips them too.
it('gives nothing to a suspended or departed member, nor through a deleted workspace, in the contract itself', function (string $name) {
    $world = projectScopeWorld();

    $ids = TenantRun::as($world['tenant'], fn () => app(ProjectMembership::class)->projectIdsOf((string) $world['people'][$name]->id));

    expect($ids)->toBe([]);
})->with(['sus', 'left', 'ghost'])->group('db', 'scope');

it('stops reaching a project on the next request after the person is taken out of it, or out of the owners', function () {
    $world = projectScopeWorld();
    foreach (['mem', 'own'] as $name) {
        projectScopeGrant($world['tenant'], $world['people'][$name], 'PARTICIPANT', 'project.view');
    }

    Fx::db()->table('project_members')->where('project_id', $world['projects']['A1'])->where('tenant_user_id', $world['members']['mem'])->delete();
    Fx::db()->table('workspace_members')->where('tenant_user_id', $world['members']['own'])->update(['role' => 'MEMBER']);

    expect(projectScopeReached($world['tenant'], $world['people']['mem']))->toBe(projectScopeCodes([]))
        ->and(projectScopeReached($world['tenant'], $world['people']['own']))->toBe(projectScopeCodes([]));
})->group('db', 'scope');

it('reaches every live project with TENANT, and the wider of two roles when a person holds PARTICIPANT and TENANT', function () {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people']['eve'], 'TENANT', 'project.view');
    projectScopeGrant($world['tenant'], $world['people']['mem'], 'PARTICIPANT', 'project.view');
    projectScopeGrant($world['tenant'], $world['people']['mem'], 'TENANT', 'project.view');

    // TENANT does not filter: the project of the deleted workspace is a live row, so it is there.
    expect(projectScopeReached($world['tenant'], $world['people']['eve']))->toBe(projectScopeCodes(['A1', 'A2', 'B1', 'G1']))
        ->and(projectScopeReached($world['tenant'], $world['people']['mem']))->toBe(projectScopeCodes(['A1', 'A2', 'B1', 'G1']));
})->group('db', 'scope', 'rbac');

it('narrows a table with a project column by the project only, never by its workspace column', function () {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people']['mem'], 'PARTICIPANT', 'project.view');

    // project_members of alpha: mem is a member of the workspace, yet reaches only the rows of A1, the project they are in.
    $rows = TenantRun::as($world['tenant'], function () use ($world) {
        $query = DB::table('project_members')->join('projects', 'projects.id', '=', 'project_members.project_id');
        app(DataScopeFilter::class)->apply($query, projectScopeRequest($world['people']['mem']), 'project.view', new ScopeColumns(null, null, null, 'projects.workspace_id', 'project_members.project_id'));

        return array_values(array_unique(array_map('strval', $query->pluck('projects.code')->all())));
    });

    expect($rows)->toBe(['A1']);
})->group('db', 'scope');

it('asks only for what a table narrows by: workspaces for a table of workspaces, projects for a table of projects', function () {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people']['own'], 'PARTICIPANT', 'project.view');
    $request = projectScopeRequest($world['people']['own']);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $asked = function (Closure $run) use (&$log): array {
        $before = count($log);
        $run();
        $sql = implode("\n", array_slice($log, $before));

        return ['projects' => str_contains($sql, 'from "project_members"'), 'workspaces' => str_contains($sql, 'select "workspace_members"."workspace_id"')];
    };

    TenantRun::as($world['tenant'], function () use ($request, $asked, &$onWorkspaces, &$onProjects, &$again) {
        $filter = app(DataScopeFilter::class);
        $onWorkspaces = $asked(fn () => $filter->apply(Workspace::query(), $request, 'project.view', ScopeColumns::workspaces()));
        $onProjects = $asked(fn () => $filter->apply(Project::query(), $request, 'project.view', ScopeColumns::projects()));
        // Asked once per request: the next table of projects asks nothing more.
        $again = $asked(fn () => $filter->apply(Project::query(), $request, 'project.view', ScopeColumns::projects()));
    });

    expect($onWorkspaces)->toBe(['projects' => false, 'workspaces' => true])
        ->and($onProjects)->toBe(['projects' => true, 'workspaces' => false])
        ->and($again)->toBe(['projects' => false, 'workspaces' => false]);
})->group('db', 'scope');

it('asks a fixed number of statements however many projects it checks one by one', function () {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people']['own'], 'PARTICIPANT', 'project.view');
    $count = function (int $more) use ($world): int {
        TenantRun::as($world['tenant'], function () use ($world, $more) {
            for ($i = 0; $i < $more; $i++) {
                Fx::project($world['tenant'], $world['ws']['alpha'], "X{$more}-{$i}");
            }
        });
        $request = projectScopeRequest($world['people']['own']);

        return TenantRun::as($world['tenant'], function () use ($request) {
            $projects = Project::query()->get();
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $filter = app(DataScopeFilter::class);
            foreach ($projects as $project) {
                $filter->covers($request, 'project.view', $project);
            }

            return $n;
        });
    };

    // The first round fills what is cached for the permission; the two after it are the ones compared.
    $count(0);
    expect($count(1))->toBe($count(30));
})->group('db', 'scope');

it('answers for a person who is not the caller as for the caller', function () {
    $world = projectScopeWorld();
    projectScopeGrant($world['tenant'], $world['people']['mem'], 'PARTICIPANT', 'project.view');

    $answers = TenantRun::as($world['tenant'], function () use ($world) {
        $filter = app(DataScopeFilter::class);
        $user = (string) $world['people']['mem']->id;

        return array_map(fn (string $code) => $filter->coversForUser($user, 'project.view', Project::query()->where('code', $code)->sole()), ['A1', 'A2', 'B1']);
    });

    expect($answers)->toBe([true, false, false]);
})->group('db', 'scope');
