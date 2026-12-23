<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\ScopeColumns;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-03, step 3.2: OWN on tasks is "made by me or given to me", and only within the projects the caller reaches, so
// it is never more than PARTICIPANT; PARTICIPANT is the tasks of those projects. The permission is the real task.view.
// Expectations are typed in, not computed.

/** task.view held at the given scope, in a role of its own. */
function taskScopeGrant(string $tenant, User $person, string $scope): void
{
    $role = Fx::role($tenant, 'probe_'.substr(md5($person->id.$scope), 0, 8));
    Fx::db()->table('role_permissions')->insert([
        'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
        'permission_id' => Fx::db()->table('permissions')->where('action', 'task.view')->value('id'),
    ]);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $person->id, 'role_id' => $role]);
}

function taskScopeRequest(?User $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $caller);

    return $request;
}

/**
 * Workspace alpha with projects P and Q, and project G (soft-deleted).
 *
 * - P: T1 made by may, T2 made by sam and given to may, T3 made by sam, T4 made by sam and given to sam.
 * - Q: T5 made by may and given to may, after which may left Q (she was in it).
 * - G: T6 made by may (she is in G, but G is gone).
 * - may: MEMBER of P and G. sam: MEMBER of P and Q. own: OWNER of alpha, in no project, made nothing. eve: in nothing.
 *
 * @return array{tenant: string, p: array<string, string>, t: array<string, string>, people: array<string, User>, members: array<string, string>}
 */
function taskScopeWorld(): array
{
    $tenant = Fx::tenant();
    $alpha = Fx::workspace($tenant, 'alpha');
    $p = ['P' => Fx::project($tenant, $alpha, 'P'), 'Q' => Fx::project($tenant, $alpha, 'Q'), 'G' => Fx::project($tenant, $alpha, 'G')];

    $people = [];
    $members = [];
    foreach (['may', 'sam', 'own', 'eve'] as $name) {
        $people[$name] = User::factory()->state(['password_hash' => 'password'])->create();
        $members[$name] = Fx::membership($tenant, (string) $people[$name]->id);
    }
    Fx::workspaceMember($tenant, $alpha, $members['own'], 'OWNER');
    foreach (['may', 'sam'] as $person) {
        Fx::workspaceMember($tenant, $alpha, $members[$person], 'MEMBER');
    }
    foreach ([['may', 'P'], ['may', 'G'], ['sam', 'P'], ['sam', 'Q']] as [$person, $project]) {
        Fx::projectMember($tenant, $p[$project], $members[$person]);
    }

    $by = fn (string $name) => (string) $people[$name]->id;
    $t = [
        'T1' => Fx::task($tenant, $p['P'], ['title' => 'T1', 'created_by' => $by('may')]),
        'T2' => Fx::task($tenant, $p['P'], ['title' => 'T2', 'created_by' => $by('sam'), 'assignee_tenant_user_id' => $members['may']]),
        'T3' => Fx::task($tenant, $p['P'], ['title' => 'T3', 'created_by' => $by('sam')]),
        'T4' => Fx::task($tenant, $p['P'], ['title' => 'T4', 'created_by' => $by('sam'), 'assignee_tenant_user_id' => $members['sam']]),
        'T5' => Fx::task($tenant, $p['Q'], ['title' => 'T5', 'created_by' => $by('may'), 'assignee_tenant_user_id' => $members['may']]),
        'T6' => Fx::task($tenant, $p['G'], ['title' => 'T6', 'created_by' => $by('may')]),
    ];
    Fx::db()->table('projects')->where('id', $p['G'])->update(['deleted_at' => now()]);
    // A task of another tenant made by may, in a project she is in there: never reached from this one.
    $other = Fx::tenant();
    $otherProject = Fx::project($other, Fx::workspace($other));
    Fx::projectMember($other, $otherProject, Fx::membership($other, $by('may')));
    Fx::task($other, $otherProject, ['title' => 'X1', 'created_by' => $by('may')]);

    return compact('tenant', 'p', 't', 'people', 'members');
}

/**
 * The titles of the tasks a person reaches with task.view, by the filtered query and by asking about every task one by one.
 *
 * @return array{query: list<string>, records: list<string>}
 */
function taskScopeReached(string $tenant, User $person): array
{
    $request = taskScopeRequest($person);

    return TenantRun::as($tenant, function () use ($request) {
        $filter = app(DataScopeFilter::class);
        $query = Task::query();
        $filter->apply($query, $request, 'task.view', ScopeColumns::tasks());
        $covered = Task::query()->get()->filter(fn ($task) => $filter->covers($request, 'task.view', $task));

        return [
            'query' => array_values(array_map('strval', $query->orderBy('title')->pluck('title')->all())),
            'records' => array_values(array_map('strval', $covered->pluck('title')->sort()->values()->all())),
        ];
    });
}

/**
 * @param  array<int, string>  $titles
 * @return array{query: list<string>, records: list<string>}
 */
function taskScopeTitles(array $titles): array
{
    $titles = array_values($titles);

    return ['query' => $titles, 'records' => $titles];
}

it('reaches with OWN the tasks a person made or is given, only within the projects they reach', function (string $name, array $titles) {
    $world = taskScopeWorld();
    taskScopeGrant($world['tenant'], $world['people'][$name], 'OWN');

    expect(taskScopeReached($world['tenant'], $world['people'][$name]))->toBe(taskScopeTitles($titles));
})->with([
    // T5 (Q, which may left) and T6 (G, deleted) are hers, yet out of her projects.
    'may: made T1, given T2' => ['may', ['T1', 'T2']],
    'sam: made T2, T3, T4, given T4' => ['sam', ['T2', 'T3', 'T4']],
    'owner of the workspace, made nothing' => ['own', []],
    'in nothing' => ['eve', []],
])->group('db', 'scope', 'rbac');

it('reaches with PARTICIPANT every task of the projects a person reaches', function (string $name, array $titles) {
    $world = taskScopeWorld();
    taskScopeGrant($world['tenant'], $world['people'][$name], 'PARTICIPANT');

    expect(taskScopeReached($world['tenant'], $world['people'][$name]))->toBe(taskScopeTitles($titles));
})->with([
    'may: in P (and in G, deleted)' => ['may', ['T1', 'T2', 'T3', 'T4']],
    'sam: in P and Q' => ['sam', ['T1', 'T2', 'T3', 'T4', 'T5']],
    'owner of the workspace: P and Q' => ['own', ['T1', 'T2', 'T3', 'T4', 'T5']],
    'in nothing' => ['eve', []],
])->group('db', 'scope', 'rbac');

it('keeps OWN inside PARTICIPANT and PARTICIPANT inside TENANT for every person', function () {
    $world = taskScopeWorld();
    $all = TenantRun::as($world['tenant'], fn () => array_values(array_map('strval', Task::query()->orderBy('title')->pluck('title')->all())));

    foreach (['may', 'sam', 'own', 'eve'] as $name) {
        $person = $world['people'][$name];
        taskScopeGrant($world['tenant'], $person, 'OWN');
        $narrow = taskScopeReached($world['tenant'], $person)['query'];
        // One grant at a time: the OWN role goes before PARTICIPANT is given.
        Fx::db()->table('user_roles')->where('user_id', $person->id)->delete();
        taskScopeGrant($world['tenant'], $person, 'PARTICIPANT');
        $wide = taskScopeReached($world['tenant'], $person)['query'];

        expect(array_diff($narrow, $wide))->toBe([], "{$name}: OWN beyond PARTICIPANT")
            ->and(array_diff($wide, $all))->toBe([], "{$name}: PARTICIPANT beyond the tenant");
    }
})->group('db', 'scope');

it('loses with OWN the tasks of a project on the next request after the person is taken out of it', function () {
    $world = taskScopeWorld();
    taskScopeGrant($world['tenant'], $world['people']['may'], 'OWN');

    Fx::db()->table('project_members')->where('project_id', $world['p']['P'])->where('tenant_user_id', $world['members']['may'])->delete();

    // T1 is still hers, T2 still given to her: the project is what she lost.
    expect(taskScopeReached($world['tenant'], $world['people']['may']))->toBe(taskScopeTitles([]));
})->group('db', 'scope');

it('reaches every task with TENANT, the wider when a person holds OWN and PARTICIPANT, and nothing without the permission', function () {
    $world = taskScopeWorld();
    taskScopeGrant($world['tenant'], $world['people']['eve'], 'TENANT');
    taskScopeGrant($world['tenant'], $world['people']['may'], 'OWN');
    taskScopeGrant($world['tenant'], $world['people']['may'], 'PARTICIPANT');

    // TENANT does not filter: the evaluator knows nothing of deleted projects (the task list of the API leaves them out).
    expect(taskScopeReached($world['tenant'], $world['people']['eve']))->toBe(taskScopeTitles(['T1', 'T2', 'T3', 'T4', 'T5', 'T6']))
        ->and(taskScopeReached($world['tenant'], $world['people']['may']))->toBe(taskScopeTitles(['T1', 'T2', 'T3', 'T4']))
        ->and(taskScopeReached($world['tenant'], $world['people']['sam']))->toBe(taskScopeTitles([]));
})->group('db', 'scope', 'rbac');

it('answers the active membership of a person, and none for one who is suspended, left or of another tenant', function () {
    $world = taskScopeWorld();
    $verifier = app(MembershipVerifier::class);
    $sus = User::factory()->create();
    Fx::membership($world['tenant'], (string) $sus->id, 'SUSPENDED');
    $left = User::factory()->create();
    Fx::membership($world['tenant'], (string) $left->id, deleted: true);
    $stranger = User::factory()->create();
    Fx::membership(Fx::tenant(), (string) $stranger->id);

    $answers = TenantRun::as($world['tenant'], fn () => array_map(
        fn (User $u) => $verifier->activeMembershipId($world['tenant'], (string) $u->id),
        [$world['people']['may'], $sus, $left, $stranger],
    ));

    expect($answers)->toBe([$world['members']['may'], null, null, null]);
})->group('db', 'tenant');

it('asks for the membership only for a table of tasks, once per request, and a fixed number of statements for many tasks', function () {
    $world = taskScopeWorld();
    taskScopeGrant($world['tenant'], $world['people']['may'], 'OWN');
    $count = function (int $more) use ($world): array {
        TenantRun::as($world['tenant'], function () use ($world, $more) {
            for ($i = 0; $i < $more; $i++) {
                Fx::task($world['tenant'], $world['p']['P'], ['title' => "X{$more}-{$i}", 'assignee_tenant_user_id' => $world['members']['may']]);
            }
        });
        $request = taskScopeRequest($world['people']['may']);

        return TenantRun::as($world['tenant'], function () use ($request) {
            $tasks = Task::query()->get();
            $sql = [];
            DB::listen(function (QueryExecuted $q) use (&$sql) {
                $sql[] = $q->sql;
            });
            $filter = app(DataScopeFilter::class);
            foreach ($tasks as $task) {
                $filter->covers($request, 'task.view', $task);
            }
            $filter->apply(Task::query(), $request, 'task.view', ScopeColumns::tasks());

            return ['statements' => count($sql), 'membership' => count(array_filter($sql, fn ($s) => str_contains($s, 'select "id" from "tenant_users"')))];
        });
    };

    $count(0); // fills what is cached for the permission
    $few = $count(1);
    $many = $count(30);
    expect($many)->toBe($few)->and($few['membership'])->toBe(1);
})->group('db', 'scope');
