<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-11, step 11.1: what the screens of workspaces and projects need of the API. What the caller may do (abilities)
// is held against the endpoints themselves, so the two can never say different things.

const PS_WS = '/api/v1/project-workspaces';

const PS_PRJ = '/api/v1/projects';

const PS_ALL = [
    'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members',
    'project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members',
];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function psCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * @param  array<string, string>  $grants
 * @return array{user: string, tu: string, token: string}
 */
function psPerson(string $tenant, array $grants): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/** @return array{user: string, tu: string} */
function psNamed(string $tenant, string $name, string $email, string $status = 'ACTIVE'): array
{
    $user = (string) User::factory()->create(['full_name' => $name, 'email' => $email])->id;

    return ['user' => $user, 'tu' => Fx::membership($tenant, $user, $status)];
}

/**
 * The people of the abilities tests, by the permissions they hold and their role in the workspace and the project.
 *
 * @return array{string, array<string, string>, string|null, string|null}
 */
function psKind(string $who): array
{
    $all = fn (string $scope) => array_fill_keys(PS_ALL, $scope);
    $view = ['project_workspace.view' => 'TENANT', 'project.view' => 'TENANT'];

    return match ($who) {
        'admin' => [$who, $all('TENANT'), null, null],
        'views everything' => [$who, $view, 'OWNER', 'MANAGER'],
        'workspace owner' => [$who, $all('PARTICIPANT'), 'OWNER', null],
        'workspace member' => [$who, $all('PARTICIPANT'), 'MEMBER', 'MEMBER'],
        'workspace viewer' => [$who, $all('PARTICIPANT'), 'VIEWER', 'VIEWER'],
        'project manager' => [$who, $all('PARTICIPANT'), 'VIEWER', 'MANAGER'],
        'sees all, changes own' => [$who, [...$all('PARTICIPANT'), ...$view], null, null],
        'owner who may only edit' => [$who, [...$view, 'project_workspace.update' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT'], 'OWNER', null],
        default => throw new LogicException($who),
    };
}

// --- Abilities --------------------------------------------------------------------------------------------------

it('says of a workspace exactly what its endpoints then allow, in the list and on its own', function (string $who, array $expected) {
    $tenant = Fx::tenant();
    [, $grants, $role] = psKind($who);
    $caller = psPerson($tenant, $grants);
    $newcomer = psNamed($tenant, 'New Comer', 'new@example.test');
    $ws = Fx::workspace($tenant, 'MOBILE');
    if ($role !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $role);
    }
    // Another workspace, where the caller's role is a different one: roles are not mixed up between the rows.
    $other = Fx::workspace($tenant, 'OTHER');
    Fx::workspaceMember($tenant, $other, $caller['tu'], $role === 'OWNER' ? 'VIEWER' : 'OWNER');

    $told = psCall($caller['token'], $tenant, 'GET', PS_WS.'/'.$ws)->assertOk()->json('data.abilities');
    $rows = array_column((array) psCall($caller['token'], $tenant, 'GET', PS_WS)->assertOk()->json('data'), 'abilities', 'id');
    $call = fn (string $method, string $uri, array $body = []) => psCall($caller['token'], $tenant, $method, $uri, $body)->getStatusCode() !== 403;

    expect($told)->toBe(array_combine(['update', 'delete', 'manage_members', 'create_project'], $expected))
        ->and($rows[$ws])->toBe($told)
        ->and([
            'update' => $call('PATCH', PS_WS.'/'.$ws, ['name' => 'Renamed']),
            'manage_members' => $call('POST', PS_WS."/{$ws}/members", ['user_id' => $newcomer['user'], 'role' => 'MEMBER']),
            'create_project' => $call('POST', PS_PRJ, ['workspace_id' => $ws, 'code' => 'P1', 'name' => 'P1']),
            'delete' => $call('DELETE', PS_WS.'/'.$ws),
        ])->toEqual($told)
        ->and(array_keys($rows))->toEqualCanonicalizing([$ws, $other]);
    if (($grants['project_workspace.update'] ?? null) === 'PARTICIPANT') {
        expect($rows[$other]['update'])->toBe($role !== 'OWNER');
    }
})->with([
    ['admin', [true, true, true, true]],
    ['views everything', [false, false, false, false]],
    ['workspace owner', [true, true, true, true]],
    ['workspace member', [false, false, false, true]],
    ['workspace viewer', [false, false, false, false]],
    ['sees all, changes own', [false, false, false, false]],
    ['owner who may only edit', [true, false, false, false]],
])->group('auth', 'scope', 'rbac');

it('says of a project exactly what its endpoints then allow, archived or not', function (string $who, bool $archived, array $expected) {
    $tenant = Fx::tenant();
    [, $grants, $wsRole, $role] = psKind($who);
    $caller = psPerson($tenant, $grants);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $newcomer = psNamed($tenant, 'New Comer', 'new@example.test');
    Fx::workspaceMember($tenant, $ws, $newcomer['tu'], 'MEMBER');
    if ($wsRole !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $wsRole);
    }
    $project = $archived ? Fx::project($tenant, $ws, 'P1', 'ARCHIVED', 'ACTIVE') : Fx::project($tenant, $ws, 'P1', 'ACTIVE');
    if ($role !== null) {
        Fx::projectMember($tenant, $project, $caller['tu'], $role);
    }
    // Somebody else leads the project: their role is not taken for the caller's.
    $lead = psNamed($tenant, 'Lead', 'lead@example.test');
    Fx::workspaceMember($tenant, $ws, $lead['tu'], 'MEMBER');
    Fx::projectMember($tenant, $project, $lead['tu'], 'MANAGER');

    $told = psCall($caller['token'], $tenant, 'GET', PS_PRJ.'/'.$project)->assertOk()->json('data.abilities');
    $rows = array_column((array) psCall($caller['token'], $tenant, 'GET', PS_PRJ)->assertOk()->json('data'), 'abilities', 'id');
    // Allowed is a success: an archived project answers 409 to what it does not take.
    $call = fn (string $method, string $uri, array $body = []) => psCall($caller['token'], $tenant, $method, $uri, $body)->isSuccessful();

    // Nobody here holds task.create: what create_task says is held against POST /tasks in TaskScreensApiTest.
    expect($told)->toBe([...array_combine(['update', 'restore', 'manage_members', 'delete'], $expected), 'create_task' => false])
        ->and($rows[$project])->toBe($told)
        ->and([
            'manage_members' => $call('POST', PS_PRJ."/{$project}/members", ['user_id' => $newcomer['user'], 'role' => 'MEMBER']),
            'update' => $call('PATCH', PS_PRJ.'/'.$project, ['name' => 'Renamed']),
            'restore' => $call('POST', PS_PRJ."/{$project}/restore"),
            'delete' => $call('DELETE', PS_PRJ.'/'.$project),
            'create_task' => false,
        ])->toEqual($told);
})->with([
    ['admin', false, [true, false, true, true]],
    ['admin', true, [false, true, false, true]],
    ['views everything', false, [false, false, false, false]],
    ['workspace owner', false, [true, false, true, true]],
    ['workspace owner', true, [false, true, false, true]],
    ['workspace member', false, [false, false, false, false]],
    ['workspace viewer', true, [false, false, false, false]],
    ['project manager', false, [true, false, true, true]],
    ['project manager', true, [false, true, false, true]],
    ['sees all, changes own', false, [false, false, false, false]],
    ['owner who may only edit', false, [true, false, false, false]],
])->group('auth', 'scope', 'rbac');

it('tells the abilities in the answer of every change too, as they are after it', function () {
    $tenant = Fx::tenant();
    $caller = psPerson($tenant, [...array_fill_keys(PS_ALL, 'PARTICIPANT'), 'project_workspace.create' => 'TENANT']);
    $call = fn (string $method, string $uri, array $body = []) => psCall($caller['token'], $tenant, $method, $uri, $body)->assertSuccessful()->json('data');

    // Made by someone who reaches nothing yet: the workspace and the project are theirs from this answer on.
    $ws = $call('POST', PS_WS, ['code' => 'MOBILE', 'name' => 'Mobile']);
    $all = ['update' => true, 'delete' => true, 'manage_members' => true, 'create_project' => true];
    $live = ['update' => true, 'restore' => false, 'manage_members' => true, 'delete' => true, 'create_task' => false];
    $archived = ['update' => false, 'restore' => true, 'manage_members' => false, 'delete' => true, 'create_task' => false];
    expect($ws['abilities'])->toBe($all)
        ->and($call('PATCH', PS_WS.'/'.$ws['id'], ['name' => 'Apps'])['abilities'])->toBe($all);

    $project = $call('POST', PS_PRJ, ['workspace_id' => $ws['id'], 'code' => 'P1', 'name' => 'P1']);
    $uri = PS_PRJ.'/'.$project['id'];
    expect($project['abilities'])->toBe($live)
        ->and($call('PATCH', $uri, ['name' => 'P one'])['abilities'])->toBe($live)
        ->and($call('POST', $uri.'/status', ['status' => 'ACTIVE'])['abilities'])->toBe($live)
        ->and($call('POST', $uri.'/archive')['abilities'])->toBe($archived)
        ->and($call('POST', $uri.'/restore')['abilities'])->toBe($live);
})->group('auth', 'scope');

// --- Search and the archived ------------------------------------------------------------------------------------

it('searches workspaces and projects by a piece of the code or the name, within the scope, wildcards being plain', function () {
    $tenant = Fx::tenant();
    $admin = psPerson($tenant, array_fill_keys(PS_ALL, 'TENANT'));
    $ann = psPerson($tenant, array_fill_keys(PS_ALL, 'PARTICIPANT'));
    $foreign = Fx::tenant();
    $fws = Fx::workspace($foreign, 'MOB-X');
    Fx::project($foreign, $fws, 'MOB-X');
    $ws = [];
    foreach (['MOB' => 'Phones', 'WEB' => 'Mobile site 100%', 'OPS' => 'a_b'] as $code => $name) {
        $ws[$code] = Fx::workspace($tenant, $code);
        Fx::db()->table('workspaces')->where('id', $ws[$code])->update(['name' => $name]);
        $project = Fx::project($tenant, $ws[$code], $code);
        Fx::db()->table('projects')->where('id', $project)->update(['name' => $name]);
    }
    Fx::workspaceMember($tenant, $ws['WEB'], $ann['tu'], 'OWNER');
    $codes = fn (string $uri, string $q, string $token) => array_column((array) psCall($token, $tenant, 'GET', $uri.'?sort=code&filter[q]='.rawurlencode($q))->assertOk()->json('data'), 'code');

    foreach ([PS_WS, PS_PRJ] as $uri) {
        expect($codes($uri, 'mOb', $admin['token']))->toBe(['MOB', 'WEB'])
            ->and($codes($uri, ' phones ', $admin['token']))->toBe(['MOB'])
            ->and($codes($uri, '%', $admin['token']))->toBe(['WEB'])
            ->and($codes($uri, 'a_b', $admin['token']))->toBe(['OPS'])
            ->and($codes($uri, 'a?b', $admin['token']))->toBe([])
            ->and($codes($uri, '_', $admin['token']))->toBe(['OPS'])
            ->and($codes($uri, '\\', $admin['token']))->toBe([])
            ->and($codes($uri, '', $admin['token']))->toBe(['MOB', 'OPS', 'WEB'])
            // The search narrows what the scope leaves; it opens nothing.
            ->and($codes($uri, 'mob', $ann['token']))->toBe(['WEB']);
        foreach (['filter[q]='.str_repeat('x', 101), 'filter[q][]=mob', 'filter[q]=a%00b'] as $bad) {
            psCall($admin['token'], $tenant, 'GET', $uri.'?'.$bad)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        }
    }
})->group('auth', 'scope', 'tenant');

it('leaves archived projects out, or keeps only them, along with the other filters, and pages what is left', function () {
    $tenant = Fx::tenant();
    $admin = psPerson($tenant, array_fill_keys(PS_ALL, 'TENANT'));
    $ws = Fx::workspace($tenant, 'MOBILE');
    foreach (['A1' => 'ACTIVE', 'A2' => 'PLANNED', 'A3' => 'COMPLETED'] as $code => $status) {
        Fx::project($tenant, $ws, $code, $status);
    }
    Fx::project($tenant, $ws, 'A4', 'ARCHIVED', 'ACTIVE');
    $get = fn (string $query) => psCall($admin['token'], $tenant, 'GET', PS_PRJ.'?sort=code&'.$query);
    $codes = fn (string $query) => array_column((array) $get($query)->assertOk()->json('data'), 'code');

    expect($codes(''))->toBe(['A1', 'A2', 'A3', 'A4'])
        ->and($codes('filter[archived]=false'))->toBe(['A1', 'A2', 'A3'])
        ->and($codes('filter[archived]=true'))->toBe(['A4'])
        ->and($codes('filter[archived]=false&filter[status]=ACTIVE&filter[q]=a'))->toBe(['A1'])
        ->and($codes('filter[archived]=false&filter[status]=ARCHIVED'))->toBe([])
        ->and($get('filter[archived]=false&per_page=2')->json('meta'))->toBe(['current_page' => 1, 'per_page' => 2, 'total' => 3]);
    foreach (['filter[archived]=no', 'filter[archived]=', 'filter[archived][]=true'] as $bad) {
        $get($bad)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
})->group('auth');

// --- Names and candidates ---------------------------------------------------------------------------------------

it('names the people of a workspace and a project, and never gives their e-mail address', function () {
    $tenant = Fx::tenant();
    $owner = psPerson($tenant, array_fill_keys(PS_ALL, 'PARTICIPANT'));
    $binh = psNamed($tenant, 'Bình Trần', 'binh.secret@example.test');
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');
    $project = Fx::project($tenant, $ws, 'P1', 'ACTIVE');

    foreach ([PS_WS.'/'.$ws, PS_PRJ.'/'.$project] as $place) {
        $answers = [
            psCall($owner['token'], $tenant, 'POST', $place.'/members', ['user_id' => $binh['user'], 'role' => 'MEMBER'])->assertCreated(),
            psCall($owner['token'], $tenant, 'PATCH', $place.'/members/'.$binh['user'], ['role' => 'VIEWER'])->assertOk(),
        ];
        $list = psCall($owner['token'], $tenant, 'GET', $place.'/members')->assertOk();

        foreach ($answers as $answer) {
            expect($answer->json('data.full_name'))->toBe('Bình Trần');
        }
        expect(array_column((array) $list->json('data'), 'full_name', 'user_id')[$binh['user']])->toBe('Bình Trần');
        foreach ([...$answers, $list] as $answer) {
            expect((string) $answer->getContent())->not->toContain('example.test');
        }
    }
})->group('auth', 'sec');

it('offers an OWNER without member.view the active people who are not in the workspace yet, by name, with no e-mail address', function () {
    $tenant = Fx::tenant();
    $owner = psPerson($tenant, ['project_workspace.view' => 'PARTICIPANT', 'project_workspace.manage_members' => 'PARTICIPANT']);
    Fx::db()->table('users')->where('id', $owner['user'])->update(['full_name' => 'Owner']);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');
    $zed = psNamed($tenant, 'zed', 'zed@example.test');
    $binh = psNamed($tenant, 'Binh', 'secret-binh@example.test');
    $an = psNamed($tenant, 'an', 'an@example.test');
    psNamed($tenant, 'Suspended', 's@example.test', 'SUSPENDED');
    $left = psNamed($tenant, 'Left', 'l@example.test');
    Fx::db()->table('tenant_users')->where('id', $left['tu'])->update(['deleted_at' => now()]);
    $in = psNamed($tenant, 'Inside', 'i@example.test');
    Fx::workspaceMember($tenant, $ws, $in['tu'], 'VIEWER');
    // In another workspace only: still a candidate for this one.
    Fx::workspaceMember($tenant, Fx::workspace($tenant, 'OTHER'), $zed['tu'], 'MEMBER');
    psNamed(Fx::tenant(), 'Stranger', 'x@example.test');
    $uri = PS_WS."/{$ws}/member-candidates";
    $get = fn (string $query = '') => psCall($owner['token'], $tenant, 'GET', $uri.$query);

    psCall($owner['token'], $tenant, 'GET', '/api/v1/members')->assertForbidden();
    $all = $get()->assertOk();
    expect($all->json('data'))->toBe([
        ['id' => $an['user'], 'full_name' => 'an'], ['id' => $binh['user'], 'full_name' => 'Binh'], ['id' => $zed['user'], 'full_name' => 'zed'],
    ])
        ->and((string) $all->getContent())->not->toContain('@')
        ->and(array_column((array) $get('?filter[q]=BIN')->assertOk()->json('data'), 'full_name'))->toBe(['Binh'])
        // A piece of an address finds nobody, or it would tell whose address it is.
        ->and($get('?filter[q]=secret')->assertOk()->json('data'))->toBe([])
        ->and($get('?filter[q]=example.test')->assertOk()->json('data'))->toBe([])
        ->and($get('?filter[q]=%25')->assertOk()->json('data'))->toBe([])
        ->and($get('?per_page=2&page=2')->assertOk()->json())->toBe(['data' => [['id' => $zed['user'], 'full_name' => 'zed']], 'meta' => ['current_page' => 2, 'per_page' => 2, 'total' => 3]]);
    foreach (['?sort=full_name', '?filter[email]=x', '?filter[q][]=x', '?filter[q]=a%00b'] as $bad) {
        $get($bad)->assertUnprocessable();
    }

    // Whoever is offered can be put in, and is offered no more.
    psCall($owner['token'], $tenant, 'POST', PS_WS."/{$ws}/members", ['user_id' => $an['user'], 'role' => 'MEMBER'])->assertCreated();
    expect(array_column((array) $get()->json('data'), 'id'))->toBe([$binh['user'], $zed['user']]);
})->group('auth', 'scope', 'sec', 'tenant');

it('keeps the candidates from everyone who cannot manage the members of that workspace', function (string $who, int $status) {
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'MOBILE');
    $foreign = Fx::workspace(Fx::tenant(), 'MOBILE');
    [$grants, $role] = match ($who) {
        'admin' => [['project_workspace.manage_members' => 'TENANT'], null],
        'views the members' => [['project_workspace.view' => 'TENANT', 'member.view' => 'TENANT'], 'OWNER'],
        'member' => [array_fill_keys(PS_ALL, 'PARTICIPANT'), 'MEMBER'],
        'owner of another one' => [array_fill_keys(PS_ALL, 'PARTICIPANT'), null],
        default => throw new LogicException($who),
    };
    $caller = psPerson($tenant, $grants);
    if ($role !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $role);
    }
    Fx::workspaceMember($tenant, Fx::workspace($tenant, 'OTHER'), $caller['tu'], 'OWNER');

    psCall($caller['token'], $tenant, 'GET', PS_WS."/{$ws}/member-candidates")->assertStatus($status);
    if ($who !== 'views the members') {
        psCall($caller['token'], $tenant, 'GET', PS_WS."/{$foreign}/member-candidates")->assertNotFound();
    }
})->with([
    ['admin', 200],
    ['views the members', 403],
    ['member', 403],
    ['owner of another one', 403],
])->group('auth', 'scope', 'sec', 'tenant');

it('offers a MANAGER the active people of the workspace who are not in the project yet, by name, with no e-mail address', function () {
    $tenant = Fx::tenant();
    $manager = psPerson($tenant, ['project.view' => 'PARTICIPANT', 'project.manage_members' => 'PARTICIPANT']);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $project = Fx::project($tenant, $ws, 'P1', 'ACTIVE');
    $elsewhere = Fx::project($tenant, $ws, 'P2', 'ACTIVE');
    Fx::workspaceMember($tenant, $ws, $manager['tu'], 'VIEWER');
    Fx::projectMember($tenant, $project, $manager['tu'], 'MANAGER');
    $in = function (string $name, string $role, string $status = 'ACTIVE') use ($tenant, $ws): array {
        $person = psNamed($tenant, $name, strtolower($name).'@example.test', $status);
        Fx::workspaceMember($tenant, $ws, $person['tu'], $role);

        return $person;
    };
    $zed = $in('zed', 'MEMBER');
    $binh = $in('Binh', 'VIEWER');
    $an = $in('an', 'OWNER');
    $in('Suspended', 'MEMBER', 'SUSPENDED');
    Fx::db()->table('tenant_users')->where('id', $in('Left', 'MEMBER')['tu'])->update(['deleted_at' => now()]);
    Fx::projectMember($tenant, $project, $in('Inside', 'MEMBER')['tu'], 'VIEWER');
    // In another project of the workspace only: still a candidate for this one.
    Fx::projectMember($tenant, $elsewhere, $zed['tu'], 'MEMBER');
    // Of the tenant, but not of this workspace: must be put in the workspace first.
    $outside = psNamed($tenant, 'Outside', 'outside@example.test');
    Fx::workspaceMember($tenant, Fx::workspace($tenant, 'OTHER'), $outside['tu'], 'OWNER');
    $get = fn (string $query = '') => psCall($manager['token'], $tenant, 'GET', PS_PRJ."/{$project}/member-candidates".$query);

    $all = $get()->assertOk();
    expect($all->json('data'))->toBe([
        ['id' => $an['user'], 'full_name' => 'an'], ['id' => $binh['user'], 'full_name' => 'Binh'], ['id' => $zed['user'], 'full_name' => 'zed'],
    ])
        ->and((string) $all->getContent())->not->toContain('@')
        ->and(array_column((array) $get('?filter[q]=BIN')->assertOk()->json('data'), 'full_name'))->toBe(['Binh'])
        ->and($get('?filter[q]=example.test')->assertOk()->json('data'))->toBe([])
        ->and($get('?per_page=2&page=2')->assertOk()->json())->toBe(['data' => [['id' => $zed['user'], 'full_name' => 'zed']], 'meta' => ['current_page' => 2, 'per_page' => 2, 'total' => 3]]);
    foreach (['?sort=full_name', '?filter[email]=x', '?filter[q][]=x', '?filter[q]=a%00b'] as $bad) {
        $get($bad)->assertUnprocessable();
    }

    // Whoever is offered can be put in, and is offered no more; whoever is not offered cannot.
    foreach ([$an, $binh, $zed] as $person) {
        psCall($manager['token'], $tenant, 'POST', PS_PRJ."/{$project}/members", ['user_id' => $person['user'], 'role' => 'MEMBER'])->assertCreated();
    }
    psCall($manager['token'], $tenant, 'POST', PS_PRJ."/{$project}/members", ['user_id' => $outside['user'], 'role' => 'MEMBER'])->assertUnprocessable();
    expect($get()->json('data'))->toBe([]);
})->group('auth', 'scope', 'sec', 'tenant');

it('keeps the candidates of a project from everyone who cannot manage its members', function (string $who, int $status) {
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'MOBILE');
    $project = Fx::project($tenant, $ws, 'P1', 'ACTIVE');
    $other = Fx::tenant();
    $foreign = Fx::project($other, Fx::workspace($other, 'MOBILE'), 'P1', 'ACTIVE');
    $participant = array_fill_keys(PS_ALL, 'PARTICIPANT');
    [$grants, $inWorkspace, $inProject] = match ($who) {
        'admin' => [['project.manage_members' => 'TENANT'], null, null],
        'views the members' => [['project.view' => 'TENANT', 'member.view' => 'TENANT', 'project_workspace.manage_members' => 'TENANT'], 'OWNER', 'MANAGER'],
        'workspace owner' => [$participant, 'OWNER', null],
        'project member' => [$participant, 'MEMBER', 'MEMBER'],
        'manager of another one' => [$participant, 'MEMBER', null],
        default => throw new LogicException($who),
    };
    $caller = psPerson($tenant, $grants);
    if ($inWorkspace !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $inWorkspace);
        Fx::projectMember($tenant, Fx::project($tenant, $ws, 'P2', 'ACTIVE'), $caller['tu'], 'MANAGER');
    }
    if ($inProject !== null) {
        Fx::projectMember($tenant, $project, $caller['tu'], $inProject);
    }

    psCall($caller['token'], $tenant, 'GET', PS_PRJ."/{$project}/member-candidates")->assertStatus($status);
    if ($who !== 'views the members') {
        psCall($caller['token'], $tenant, 'GET', PS_PRJ."/{$foreign}/member-candidates")->assertNotFound();
    }
})->with([
    ['admin', 200],
    ['views the members', 403],
    ['workspace owner', 200],
    ['project member', 403],
    ['manager of another one', 403],
])->group('auth', 'scope', 'sec', 'tenant');
