<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\ThrowawayDisk;

// Task P1-10 (step 10.7): the role x permission matrix. What each kind of person may do is written out by hand below,
// never computed from the catalog or the default grants, so a change of a default or a wrong check turns a cell red.

/** Every permission of the catalog, in the order of docs/plan/p1-10-rbac-ke-hoach.md, section 4. */
const MATRIX_PERMISSIONS = [
    'workspace.view', 'workspace.update', 'member.view', 'member.invite', 'member.update', 'member.remove',
    'role.view', 'role.create', 'role.update', 'role.delete', 'role.assign',
    'integration_token.manage',
    'department.view', 'department.create', 'department.update', 'department.delete',
    'position.view', 'position.create', 'position.update', 'position.delete',
    'team.view', 'team.create', 'team.update', 'team.delete', 'team.manage_members',
    'employee.view', 'employee.create', 'employee.update', 'employee.delete', 'employee.import', 'employee.export',
    'employee.salary.view', 'employee.salary.update',
    'employee.contract.view', 'employee.contract.update',
    'employee.personal_data.view', 'employee.personal_data.update',
    'audit.view',
    'project_workspace.create', 'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members',
    'project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members',
    'task.create', 'task.view', 'task.update', 'task.delete',
    'comment.create', 'comment.moderate',
    'attachment.create', 'attachment.moderate',
];

/**
 * What no built-in role but Owner holds (P2-03): salary, contract and personal data of employees. A workspace hands them
 * out by hand, in a role of its own, and only someone who holds them can.
 */
const MATRIX_OWNER_ONLY = [
    'employee.salary.view', 'employee.salary.update',
    'employee.contract.view', 'employee.contract.update',
    'employee.personal_data.view', 'employee.personal_data.update',
];

/** What the built-in Member role may do (its scope, OWN or TENANT, does not matter to a route: holding it does). */
const MATRIX_MEMBER_ALLOWED = [
    'workspace.view', 'member.view', 'department.view', 'position.view', 'team.view', 'employee.view',
    'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members',
    'project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members',
    'task.create', 'task.view', 'task.update', 'task.delete', 'comment.create', 'attachment.create',
];

/** A workspace's own role, with narrower scopes on purpose: a route asks whether the permission is held, not how far. */
const MATRIX_CUSTOM_GRANTS = [
    'workspace.update' => 'TENANT', 'role.view' => 'TENANT', 'department.update' => 'DEPARTMENT', 'employee.salary.update' => 'OWN',
    'team.manage_members' => 'TEAM',
];

beforeEach(function () {
    foreach (MATRIX_PERMISSIONS as $code) {
        Route::middleware(['api', 'auth:sanctum', 'tenant', "permission:{$code}"])->get("/api/test/matrix/route/{$code}", fn () => ['data' => 'ok']);
        Route::middleware(['api', 'auth:sanctum', 'tenant'])->get("/api/test/matrix/gate/{$code}", fn () => ['data' => Gate::allows($code)]);
    }
});

function matrixWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A member of the workspace holding the given built-in roles and, when grants are given, a role of their own.
 *
 * @param  list<string>  $roles
 * @param  array<string, string>  $grants  permission code => scope
 * @return array{0: User, 1: string} the person and the token of their phone
 */
function matrixPerson(string $tenant, array $roles = [], array $grants = [], bool $owner = false): array
{
    $user = User::factory()->state(['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $user->id);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    $roleIds = array_map(fn (string $code) => (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id'), $roles);
    if ($grants !== []) {
        $roleIds[] = $custom = Fx::role($tenant, 'matrix_'.substr(md5((string) $user->id), 0, 8));
        foreach ($grants as $permission => $scope) {
            Fx::db()->table('role_permissions')->insert([
                'tenant_id' => $tenant, 'role_id' => $custom, 'data_scope' => $scope,
                'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
            ]);
        }
    }
    foreach ($roleIds as $roleId) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => $roleId]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user, $token];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function matrixCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

it('lists every permission of the catalog in the matrix, and nothing else', function () {
    expect(MATRIX_PERMISSIONS)->toHaveCount(56)
        ->and(array_unique(MATRIX_PERMISSIONS))->toHaveCount(56)
        ->and(MATRIX_PERMISSIONS)->toEqualCanonicalizing(PermissionCatalog::codes());
})->group('rbac');

it('lets each kind of person through exactly the routes of the permissions they hold', function (string $who) {
    $tenant = matrixWorkspace();
    [, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'custom role' => matrixPerson($tenant, grants: MATRIX_CUSTOM_GRANTS),
        default => matrixPerson($tenant), // no role
    };
    $allowed = match ($who) {
        'owner' => MATRIX_PERMISSIONS,
        'admin' => array_values(array_diff(MATRIX_PERMISSIONS, MATRIX_OWNER_ONLY)),
        'member' => MATRIX_MEMBER_ALLOWED,
        'custom role' => array_keys(MATRIX_CUSTOM_GRANTS),
        default => [], // no role
    };

    // One cell per permission; a wrong one is named, not just counted.
    $wrong = [];
    foreach (MATRIX_PERMISSIONS as $code) {
        $expected = in_array($code, $allowed, true);
        $route = matrixCall($token, $tenant, 'GET', "/api/test/matrix/route/{$code}")->getStatusCode();
        $gate = matrixCall($token, $tenant, 'GET', "/api/test/matrix/gate/{$code}")->json('data');

        if ($route !== ($expected ? 200 : 403)) {
            $wrong[] = "{$who} on route {$code}: expected ".($expected ? 200 : 403).", got {$route}";
        }
        if ($gate !== $expected) {
            $wrong[] = "{$who} on Gate {$code}: expected ".($expected ? 'allow' : 'deny').', got '.var_export($gate, true);
        }
    }

    expect($wrong)->toBe([]);
})->with(['owner', 'admin', 'member', 'custom role', 'no role'])->group('auth', 'rbac', 'sec');

/**
 * The real routes of the import and the export of employees, each by the pair of permissions it needs: importing needs
 * employee.import and employee.create, reading an import employee.import, exporting employee.export and employee.view.
 * What each answer is, by hand: [export, start an import, read an import].
 */
it('lets each kind of person through the routes of the import and the export by the pair of permissions they hold', function (string $who, int $export, int $start, int $read) {
    ThrowawayDisk::create();

    try {
        $tenant = matrixWorkspace();
        [, $token] = match ($who) {
            'owner' => matrixPerson($tenant, owner: true),
            'admin' => matrixPerson($tenant, ['admin']),
            'member' => matrixPerson($tenant, ['member']),
            'import only' => matrixPerson($tenant, grants: ['employee.import' => 'TENANT']),
            'create only' => matrixPerson($tenant, grants: ['employee.create' => 'TENANT']),
            'import and create' => matrixPerson($tenant, grants: ['employee.import' => 'TENANT', 'employee.create' => 'TENANT']),
            'export only' => matrixPerson($tenant, grants: ['employee.export' => 'TENANT']),
            'view only' => matrixPerson($tenant, grants: ['employee.view' => 'TENANT']),
            'export and view' => matrixPerson($tenant, grants: ['employee.export' => 'TENANT', 'employee.view' => 'TENANT']),
            'export and view, import without create' => matrixPerson($tenant, grants: ['employee.export' => 'TENANT', 'employee.view' => 'TENANT', 'employee.import' => 'OWN']),
            default => matrixPerson($tenant), // no role
        };
        $import = Fx::importJob($tenant, 'SUCCEEDED');
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant];
        $file = "employee_code,full_name,email\r\nM-1,Jane Doe,m1@example.test\r\n";

        $answers = [
            'export' => Http::send('GET', '/api/v1/employees/export', $headers)->getStatusCode(),
            'start' => Http::upload('/api/v1/employees/imports', $headers, ['mode' => 'dry_run'], $file)->getStatusCode(),
            'read' => Http::send('GET', "/api/v1/employees/imports/{$import}", $headers)->getStatusCode(),
        ];

        expect($answers)->toBe(['export' => $export, 'start' => $start, 'read' => $read]);
    } finally {
        ThrowawayDisk::destroy();
    }
})->with([
    'owner' => ['owner', 200, 202, 200],
    'admin' => ['admin', 200, 202, 200],
    'member' => ['member', 403, 403, 403],
    'import only' => ['import only', 403, 403, 200],
    'create only' => ['create only', 403, 403, 403],
    'import and create' => ['import and create', 403, 202, 200],
    'export only' => ['export only', 403, 403, 403],
    'view only' => ['view only', 403, 403, 403],
    'export and view' => ['export and view', 200, 403, 403],
    'export and view, import without create' => ['export and view, import without create', 200, 403, 200],
    'no role' => ['no role', 403, 403, 403],
])->group('auth', 'rbac', 'sec');

// An integration token is refused twice: by the "human" middleware and by the permission check, which a token never passes.
// Either alone is enough, so this checks the answer, not which of the two gave it.
it('answers 401 to nobody and 403 to an integration token on the routes of the import and the export', function () {
    ThrowawayDisk::create();

    try {
        $tenant = matrixWorkspace();
        $import = Fx::importJob($tenant, 'SUCCEEDED');
        $secret = Fx::integrationToken($tenant, 'ERP', null, 's3cret').'|s3cret';
        $integration = ['Authorization' => 'Bearer '.$secret, 'X-Tenant-ID' => $tenant];
        $nobody = ['X-Tenant-ID' => $tenant];
        $file = "employee_code,full_name,email\r\nM-1,Jane Doe,m1@example.test\r\n";

        $answers = [];
        foreach (['nobody' => [$nobody, 401], 'integration token' => [$integration, 403]] as $who => [$headers, $expected]) {
            $answers["{$who} export"] = [Http::send('GET', '/api/v1/employees/export', $headers)->getStatusCode(), $expected];
            $answers["{$who} start"] = [Http::upload('/api/v1/employees/imports', $headers, ['mode' => 'commit'], $file)->getStatusCode(), $expected];
            $answers["{$who} read"] = [Http::send('GET', "/api/v1/employees/imports/{$import}", $headers)->getStatusCode(), $expected];
        }

        expect(array_filter($answers, fn (array $pair): bool => $pair[0] !== $pair[1]))->toBe([])
            ->and(Fx::db()->table('import_jobs')->where('tenant_id', $tenant)->count())->toBe(1);
    } finally {
        ThrowawayDisk::destroy();
    }
})->group('auth', 'rbac', 'sec');

/**
 * The nine real routes of the project workspaces (P3-01), each on a fresh workspace the caller is an OWNER of, so with
 * PARTICIPANT scope only the permission decides; a person without the permission is refused before the workspace counts.
 * What each answer is, by hand, in the order: list, create, show, change, delete, members, add, change role, remove.
 */
it('lets each kind of person through the routes of the project workspaces by the permission each asks for', function (string $who, array $expected) {
    $tenant = matrixWorkspace();
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'view only' => matrixPerson($tenant, grants: ['project_workspace.view' => 'PARTICIPANT']),
        'create only' => matrixPerson($tenant, grants: ['project_workspace.create' => 'TENANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $serial = 0;
    // A workspace with the caller as OWNER and another person in it, made anew for every route that changes something.
    $fresh = function () use ($tenant, $self, &$serial): array {
        $serial++;
        $workspace = Fx::workspace($tenant, "RBAC-{$serial}");
        Fx::workspaceMember($tenant, $workspace, $self, 'OWNER');
        $other = (string) User::factory()->create()->id;
        Fx::workspaceMember($tenant, $workspace, Fx::membership($tenant, $other), 'MEMBER');

        return [$workspace, $other];
    };
    $newcomer = fn (): string => tap((string) User::factory()->create()->id, fn (string $id) => Fx::membership($tenant, $id));
    $uri = '/api/v1/project-workspaces';

    $answers = [];
    [$w] = $fresh();
    $answers['list'] = matrixCall($token, $tenant, 'GET', $uri)->getStatusCode();
    $answers['create'] = matrixCall($token, $tenant, 'POST', $uri, ['code' => 'RBAC-NEW', 'name' => 'New'])->getStatusCode();
    $answers['show'] = matrixCall($token, $tenant, 'GET', "{$uri}/{$w}")->getStatusCode();
    $answers['change'] = matrixCall($token, $tenant, 'PATCH', "{$uri}/{$w}", ['name' => 'Renamed'])->getStatusCode();
    $answers['delete'] = matrixCall($token, $tenant, 'DELETE', $uri.'/'.$fresh()[0])->getStatusCode();
    $answers['members'] = matrixCall($token, $tenant, 'GET', "{$uri}/{$w}/members")->getStatusCode();
    $answers['add'] = matrixCall($token, $tenant, 'POST', "{$uri}/{$w}/members", ['user_id' => $newcomer(), 'role' => 'MEMBER'])->getStatusCode();
    [$w, $other] = $fresh();
    $answers['change role'] = matrixCall($token, $tenant, 'PATCH', "{$uri}/{$w}/members/{$other}", ['role' => 'VIEWER'])->getStatusCode();
    [$w, $other] = $fresh();
    $answers['remove'] = matrixCall($token, $tenant, 'DELETE', "{$uri}/{$w}/members/{$other}")->getStatusCode();
    $answers['candidates'] = matrixCall($token, $tenant, 'GET', "{$uri}/{$fresh()[0]}/member-candidates")->getStatusCode();

    expect(array_values($answers))->toBe($expected);
})->with([
    'owner' => ['owner', [200, 201, 200, 200, 204, 200, 201, 200, 204, 200]],
    'admin' => ['admin', [200, 201, 200, 200, 204, 200, 201, 200, 204, 200]],
    'member' => ['member', [200, 403, 200, 200, 204, 200, 201, 200, 204, 200]],
    'view only' => ['view only', [200, 403, 200, 403, 403, 200, 403, 403, 403, 403]],
    'create only' => ['create only', [403, 201, 403, 403, 403, 403, 403, 403, 403, 403]],
    'no role' => ['no role', [403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
])->group('auth', 'rbac', 'sec');

/**
 * The thirteen real routes of the projects (P3-02, P3-11), each on a fresh project of a workspace the caller is a MEMBER of, the
 * caller its MANAGER and another person in it too: with PARTICIPANT scope only the permission decides. Restoring takes an
 * archived project. What each answer is, by hand, in the order: list, create, show, change, status, archive, restore,
 * delete, members, add, change role, remove, candidates.
 */
it('lets each kind of person through the routes of the projects by the permission each asks for', function (string $who, array $expected) {
    $tenant = matrixWorkspace();
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'view only' => matrixPerson($tenant, grants: ['project.view' => 'PARTICIPANT']),
        'create only' => matrixPerson($tenant, grants: ['project.create' => 'TENANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $workspace = Fx::workspace($tenant, 'RBAC-WS');
    Fx::workspaceMember($tenant, $workspace, $self, 'MEMBER');
    $serial = 0;
    $person = function () use ($tenant, $workspace): array {
        $id = (string) User::factory()->create()->id;
        $tu = Fx::membership($tenant, $id);
        Fx::workspaceMember($tenant, $workspace, $tu, 'MEMBER');

        return [$id, $tu];
    };
    // A project with the caller as MANAGER and another person in it, made anew for every route that changes something.
    $fresh = function (string $status = 'ACTIVE', ?string $before = null) use ($tenant, $workspace, $self, $person, &$serial): array {
        $serial++;
        $project = Fx::project($tenant, $workspace, "RBAC-{$serial}", $status, $before);
        Fx::projectMember($tenant, $project, $self, 'MANAGER');
        [$other, $tu] = $person();
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');

        return [$project, $other];
    };
    $uri = '/api/v1/projects';

    $answers = [];
    [$p] = $fresh();
    $answers['list'] = matrixCall($token, $tenant, 'GET', $uri)->getStatusCode();
    $answers['create'] = matrixCall($token, $tenant, 'POST', $uri, ['workspace_id' => $workspace, 'code' => 'RBAC-NEW', 'name' => 'New'])->getStatusCode();
    $answers['show'] = matrixCall($token, $tenant, 'GET', "{$uri}/{$p}")->getStatusCode();
    $answers['change'] = matrixCall($token, $tenant, 'PATCH', "{$uri}/{$p}", ['name' => 'Renamed'])->getStatusCode();
    $answers['status'] = matrixCall($token, $tenant, 'POST', $uri.'/'.$fresh()[0].'/status', ['status' => 'ON_HOLD'])->getStatusCode();
    $answers['archive'] = matrixCall($token, $tenant, 'POST', $uri.'/'.$fresh()[0].'/archive')->getStatusCode();
    $answers['restore'] = matrixCall($token, $tenant, 'POST', $uri.'/'.$fresh('ARCHIVED', 'ACTIVE')[0].'/restore')->getStatusCode();
    $answers['delete'] = matrixCall($token, $tenant, 'DELETE', $uri.'/'.$fresh()[0])->getStatusCode();
    $answers['members'] = matrixCall($token, $tenant, 'GET', "{$uri}/{$p}/members")->getStatusCode();
    $answers['add'] = matrixCall($token, $tenant, 'POST', "{$uri}/{$p}/members", ['user_id' => $person()[0], 'role' => 'MEMBER'])->getStatusCode();
    [$p, $other] = $fresh();
    $answers['change role'] = matrixCall($token, $tenant, 'PATCH', "{$uri}/{$p}/members/{$other}", ['role' => 'VIEWER'])->getStatusCode();
    [$p, $other] = $fresh();
    $answers['remove'] = matrixCall($token, $tenant, 'DELETE', "{$uri}/{$p}/members/{$other}")->getStatusCode();
    $answers['candidates'] = matrixCall($token, $tenant, 'GET', $uri.'/'.$fresh()[0].'/member-candidates')->getStatusCode();

    expect(array_values($answers))->toBe($expected);
})->with([
    'owner' => ['owner', [200, 201, 200, 200, 200, 200, 200, 204, 200, 201, 200, 204, 200]],
    'admin' => ['admin', [200, 201, 200, 200, 200, 200, 200, 204, 200, 201, 200, 204, 200]],
    'member' => ['member', [200, 201, 200, 200, 200, 200, 200, 204, 200, 201, 200, 204, 200]],
    'view only' => ['view only', [200, 403, 200, 403, 403, 403, 403, 403, 200, 403, 403, 403, 403]],
    'create only' => ['create only', [403, 201, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'no role' => ['no role', [403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
])->group('auth', 'rbac', 'sec');

/**
 * The seven real routes of the tasks, the four of the labels (P3-03), the five of the columns (P3-04) and the eight of the sprints of a
 * project (P3-05) and the board (P3-12), on a project the caller is the MANAGER of: below TENANT only the permission decides. The labels, the
 * columns and the sprints ask for project.view and project.update, not task.*. What each answer is, by hand, in the order:
 * list, create, show, change, status, delete; labels, add, change, delete; columns, add, order, change, delete; move a
 * task; sprints, add, show, change, start, delete, complete, burndown; the board, which asks for project.view and task.view.
 */
it('lets each kind of person through the routes of the tasks, the labels, the columns and the sprints by the permission each asks for', function (string $who, array $expected) {
    $tenant = matrixWorkspace();
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'task.view only' => matrixPerson($tenant, grants: ['task.view' => 'PARTICIPANT']),
        'task.create only' => matrixPerson($tenant, grants: ['task.create' => 'PARTICIPANT']),
        'task.update only' => matrixPerson($tenant, grants: ['task.update' => 'PARTICIPANT']),
        'task.delete only' => matrixPerson($tenant, grants: ['task.delete' => 'PARTICIPANT']),
        'project.update only' => matrixPerson($tenant, grants: ['project.update' => 'PARTICIPANT']),
        'project.view only' => matrixPerson($tenant, grants: ['project.view' => 'PARTICIPANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $project = Fx::project($tenant, Fx::workspace($tenant, 'RBAC-WS'), 'RBAC', 'ACTIVE');
    Fx::projectMember($tenant, $project, $self, 'MANAGER');
    $task = Fx::task($tenant, $project, ['number' => 100]);
    $card = Fx::task($tenant, $project, ['number' => 101]);
    $label = Fx::projectLabel($tenant, $project);
    $labels = "/api/v1/projects/{$project}/labels";
    $column = Fx::projectColumn($tenant, $project, 'spare');
    $columns = "/api/v1/projects/{$project}/columns";
    [$sprint, $spare] = [Fx::sprint($tenant, $project), Fx::sprint($tenant, $project)];
    $sprints = "/api/v1/projects/{$project}/sprints";

    $answers = array_map(fn (array $call) => matrixCall($token, $tenant, $call[0], $call[1], array_map(value(...), $call[2] ?? []))->getStatusCode(), [
        ['GET', '/api/v1/tasks'],
        ['POST', '/api/v1/tasks', ['project_id' => $project, 'title' => 'New']],
        ['GET', "/api/v1/tasks/{$task}"],
        ['PATCH', "/api/v1/tasks/{$task}", ['title' => 'Renamed']],
        ['POST', "/api/v1/tasks/{$task}/status", ['status' => 'DONE']],
        ['DELETE', "/api/v1/tasks/{$task}"],
        ['GET', $labels],
        ['POST', $labels, ['name' => 'new', 'color' => '#000000']],
        ['PATCH', "{$labels}/{$label}", ['name' => 'renamed']],
        ['DELETE', "{$labels}/{$label}"],
        ['GET', $columns],
        ['POST', $columns, ['name' => 'new', 'status' => 'DONE']],
        ['PUT', "{$columns}/order", ['column_ids' => fn () => Fx::db()->table('project_columns')->where('project_id', $project)->pluck('id')->all()]],
        ['PATCH', "{$columns}/{$column}", ['name' => 'renamed']],
        ['DELETE', "{$columns}/{$column}"],
        ['POST', "/api/v1/tasks/{$card}/move", ['column_id' => Fx::columnOf($project, 'DONE'), 'after_task_id' => null, 'board_version' => 1]],
        ['GET', $sprints],
        ['POST', $sprints, ['name' => 'new', 'start_date' => '2028-01-01', 'end_date' => '2028-01-14']],
        ['GET', "{$sprints}/{$sprint}"],
        ['PATCH', "{$sprints}/{$sprint}", ['name' => 'renamed']],
        ['POST', "{$sprints}/{$sprint}/start"],
        ['DELETE', "{$sprints}/{$spare}"],
        ['POST', "{$sprints}/{$sprint}/complete", ['target_sprint_id' => null]],
        ['GET', "{$sprints}/{$sprint}/burndown"],
        ['GET', "/api/v1/projects/{$project}/board"],
    ]);

    expect($answers)->toBe($expected);
})->with([
    'owner' => ['owner', [200, 201, 200, 200, 200, 204, 200, 201, 200, 204, 200, 201, 200, 200, 204, 200, 200, 201, 200, 200, 200, 204, 200, 200, 200]],
    'admin' => ['admin', [200, 201, 200, 200, 200, 204, 200, 201, 200, 204, 200, 201, 200, 200, 204, 200, 200, 201, 200, 200, 200, 204, 200, 200, 200]],
    'member' => ['member', [200, 201, 200, 200, 200, 204, 200, 201, 200, 204, 200, 201, 200, 200, 204, 200, 200, 201, 200, 200, 200, 204, 200, 200, 200]],
    'task.view only' => ['task.view only', [200, 403, 200, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'task.create only' => ['task.create only', [403, 201, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'task.update only' => ['task.update only', [403, 403, 403, 200, 200, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 200, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'task.delete only' => ['task.delete only', [403, 403, 403, 403, 403, 204, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'project.update only' => ['project.update only', [403, 403, 403, 403, 403, 403, 403, 201, 200, 204, 403, 201, 200, 200, 204, 403, 403, 201, 403, 200, 200, 204, 200, 403, 403]],
    'project.view only' => ['project.view only', [403, 403, 403, 403, 403, 403, 200, 403, 403, 403, 200, 403, 403, 403, 403, 403, 200, 403, 200, 403, 403, 403, 403, 200, 403]],
    'no role' => ['no role', [403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403, 403]],
])->group('auth', 'rbac', 'sec');

/** The two routes of the activities (P3-07): of a task and of a project the caller is a MEMBER of. */
it('lets each kind of person read activities by the view permission of the task or the project', function (string $who, array $expected) {
    $tenant = matrixWorkspace();
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'member' => matrixPerson($tenant, ['member']),
        'task.view only' => matrixPerson($tenant, grants: ['task.view' => 'PARTICIPANT']),
        'project.view only' => matrixPerson($tenant, grants: ['project.view' => 'PARTICIPANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $project = Fx::project($tenant, Fx::workspace($tenant, 'RBAC-WS'), 'RBAC', 'ACTIVE');
    Fx::projectMember($tenant, $project, $self, 'MEMBER');
    $task = Fx::task($tenant, $project);

    $answers = array_map(fn (string $uri) => matrixCall($token, $tenant, 'GET', "/api/v1/{$uri}/activities")->getStatusCode(), ["tasks/{$task}", "projects/{$project}"]);

    expect($answers)->toBe($expected);
})->with([
    'owner' => ['owner', [200, 200]],
    'member' => ['member', [200, 200]],
    'task.view only' => ['task.view only', [200, 403]],
    'project.view only' => ['project.view only', [403, 200]],
    'no role' => ['no role', [403, 403]],
])->group('auth', 'rbac', 'sec');

/**
 * The six real routes of the comments (P3-06), on a project the caller is a MEMBER of. In the order: list of a task, write
 * on it, list of a project, write on it, change one's own, delete one's own, delete another's.
 */
it('lets each kind of person through the routes of the comments by the permissions each asks for', function (string $who, array $expected) {
    $tenant = matrixWorkspace();
    $views = ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT'];
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'views only' => matrixPerson($tenant, grants: $views),
        'comment.create only' => matrixPerson($tenant, grants: ['comment.create' => 'TENANT']),
        'comment.moderate only' => matrixPerson($tenant, grants: ['comment.moderate' => 'TENANT']),
        'task.view and comment.create' => matrixPerson($tenant, grants: ['task.view' => 'PARTICIPANT', 'comment.create' => 'TENANT']),
        'views and comment.moderate' => matrixPerson($tenant, grants: $views + ['comment.moderate' => 'TENANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $project = Fx::project($tenant, Fx::workspace($tenant, 'RBAC-WS'), 'RBAC', 'ACTIVE');
    Fx::projectMember($tenant, $project, $self, 'MEMBER');
    $task = Fx::task($tenant, $project);
    [$changed, $own] = array_map(fn () => Fx::comment($tenant, $project, ['task_id' => $task, 'created_by' => $user->id]), range(1, 2));
    $others = Fx::comment($tenant, $project, ['task_id' => $task]);

    $answers = array_map(fn (array $call) => matrixCall($token, $tenant, $call[0], '/api/v1/'.$call[1], $call[2] ?? [])->getStatusCode(), [
        ['GET', "tasks/{$task}/comments"],
        ['POST', "tasks/{$task}/comments", ['body' => 'x']],
        ['GET', "projects/{$project}/comments"],
        ['POST', "projects/{$project}/comments", ['body' => 'x']],
        ['PATCH', "comments/{$changed}", ['body' => 'x']],
        ['DELETE', "comments/{$own}"],
        ['DELETE', "comments/{$others}"],
    ]);

    expect($answers)->toBe($expected);
})->with([
    'owner' => ['owner', [200, 201, 200, 201, 200, 204, 204]],
    'admin' => ['admin', [200, 201, 200, 201, 200, 204, 204]],
    'member' => ['member', [200, 201, 200, 201, 200, 204, 403]],
    'views only' => ['views only', [200, 403, 200, 403, 403, 403, 403]],
    'comment.create only' => ['comment.create only', [403, 403, 403, 403, 403, 403, 403]],
    'comment.moderate only' => ['comment.moderate only', [403, 403, 403, 403, 403, 403, 403]],
    'task.view and comment.create' => ['task.view and comment.create', [200, 201, 403, 403, 200, 204, 403]],
    'views and comment.moderate' => ['views and comment.moderate', [200, 403, 200, 403, 403, 204, 204]],
    'no role' => ['no role', [403, 403, 403, 403, 403, 403, 403]],
])->group('auth', 'rbac', 'sec');

/**
 * The nine real routes of the files (P3-08), on a project the caller is a MEMBER of. In the order: list and upload of a
 * task, of a project, and of a comment the caller wrote; then the link of another's file, deleting one's own and
 * deleting another's.
 */
it('lets each kind of person through the routes of the files by the permissions each asks for', function (string $who, array $expected) {
    Storage::fake(config('filesystems.default'));
    $tenant = matrixWorkspace();
    $views = ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT'];
    [$user, $token] = match ($who) {
        'owner' => matrixPerson($tenant, owner: true),
        'admin' => matrixPerson($tenant, ['admin']),
        'member' => matrixPerson($tenant, ['member']),
        'views only' => matrixPerson($tenant, grants: $views),
        'attachment.create only' => matrixPerson($tenant, grants: ['attachment.create' => 'TENANT']),
        'views and attachment.moderate' => matrixPerson($tenant, grants: $views + ['attachment.moderate' => 'TENANT']),
        'attachment.moderate only' => matrixPerson($tenant, grants: ['attachment.moderate' => 'TENANT']),
        default => matrixPerson($tenant), // no role
    };
    $self = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    $project = Fx::project($tenant, Fx::workspace($tenant, 'RBAC-WS'), 'RBAC', 'ACTIVE');
    Fx::projectMember($tenant, $project, $self, 'MEMBER');
    $task = Fx::task($tenant, $project);
    $comment = Fx::comment($tenant, $project, ['task_id' => $task, 'created_by' => $user->id]);

    $answers = [];
    foreach (["tasks/{$task}", "projects/{$project}", "comments/{$comment}"] as $on) {
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant];
        $answers[] = matrixCall($token, $tenant, 'GET', "/api/v1/{$on}/attachments")->getStatusCode();
        $answers[] = Http::upload("/api/v1/{$on}/attachments", $headers, [], 'hello', 'a.txt')->getStatusCode();
    }
    [$own, $others] = [Fx::attachment($tenant, $project, ['task_id' => $task, 'created_by' => $user->id]), Fx::attachment($tenant, $project, ['task_id' => $task])];
    foreach ([['GET', "{$others}/link"], ['DELETE', $own], ['DELETE', $others]] as [$method, $uri]) {
        $answers[] = matrixCall($token, $tenant, $method, '/api/v1/attachments/'.$uri)->getStatusCode();
    }

    expect($answers)->toBe($expected);
})->with([
    'owner' => ['owner', [200, 201, 200, 201, 200, 201, 200, 204, 204]],
    'admin' => ['admin', [200, 201, 200, 201, 200, 201, 200, 204, 204]],
    'member' => ['member', [200, 201, 200, 201, 200, 201, 200, 204, 403]],
    'views only' => ['views only', [200, 403, 200, 403, 200, 403, 200, 403, 403]],
    'attachment.create only' => ['attachment.create only', [403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'views and attachment.moderate' => ['views and attachment.moderate', [200, 403, 200, 403, 200, 403, 200, 204, 204]],
    'attachment.moderate only' => ['attachment.moderate only', [403, 403, 403, 403, 403, 403, 403, 403, 403]],
    'no role' => ['no role', [403, 403, 403, 403, 403, 403, 403, 403, 403]],
])->group('auth', 'rbac', 'sec');

it('counts the matrix: 56 for the owner, 50 for an admin, 21 for a member, 5 for the custom role', function () {
    expect(count(MATRIX_PERMISSIONS))->toBe(56)
        ->and(count(MATRIX_OWNER_ONLY))->toBe(6)
        ->and(count(array_diff(MATRIX_PERMISSIONS, MATRIX_OWNER_ONLY)))->toBe(50)
        ->and(count(MATRIX_MEMBER_ALLOWED))->toBe(21)
        ->and(count(MATRIX_CUSTOM_GRANTS))->toBe(5)
        ->and(array_diff(MATRIX_MEMBER_ALLOWED, MATRIX_PERMISSIONS))->toBe([])
        ->and(array_diff(array_keys(MATRIX_CUSTOM_GRANTS), MATRIX_PERMISSIONS))->toBe([]);
})->group('rbac');

it('answers each role endpoint by the one permission it asks for, for every kind of person', function () {
    $tenant = matrixWorkspace();
    // Besides the built-in roles, one person per role.* permission holding only that one: each endpoint has to open for
    // exactly its own permission and stay shut for the other four.
    $people = [
        'owner' => matrixPerson($tenant, owner: true)[1],
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'member' => matrixPerson($tenant, ['member'])[1],
        'no role' => matrixPerson($tenant)[1],
    ];
    foreach (['role.view', 'role.create', 'role.update', 'role.delete', 'role.assign'] as $permission) {
        $people["only {$permission}"] = matrixPerson($tenant, grants: [$permission => 'TENANT'])[1];
    }
    [$target] = matrixPerson($tenant);
    $serial = 0;

    // [label, method, permission, uri (gets a fresh, empty role of the workspace), body (gets it too), status when allowed]
    $endpoints = [
        ['list', 'GET', 'role.view', fn () => '/api/v1/roles', fn () => [], 200],
        ['create', 'POST', 'role.create', fn () => '/api/v1/roles', fn () => ['name' => 'Matrix', 'code' => 'created_'.bin2hex(random_bytes(4))], 201],
        ['show', 'GET', 'role.view', fn (string $role) => "/api/v1/roles/{$role}", fn () => [], 200],
        ['rename', 'PATCH', 'role.update', fn (string $role) => "/api/v1/roles/{$role}", fn () => ['name' => 'Renamed'], 200],
        ['permissions', 'PUT', 'role.update', fn (string $role) => "/api/v1/roles/{$role}/permissions", fn () => ['permissions' => []], 200],
        ['delete', 'DELETE', 'role.delete', fn (string $role) => "/api/v1/roles/{$role}", fn () => [], 204],
        ['member roles', 'GET', 'role.view', fn () => "/api/v1/members/{$target->id}/roles", fn () => [], 200],
        ['assign', 'PUT', 'role.assign', fn () => "/api/v1/members/{$target->id}/roles", fn (string $role) => ['roles' => [$role]], 200],
    ];

    $wrong = [];
    $opened = 0;
    foreach ($endpoints as [$label, $method, $permission, $uri, $body, $allowedStatus]) {
        foreach ($people as $who => $token) {
            // A fresh role for every cell, so a delete or an assignment in one cell leaves nothing behind for the next.
            $role = Fx::role($tenant, 'cell_'.++$serial);
            $allowed = in_array($who, ['owner', 'admin', "only {$permission}"], true);
            $expected = $allowed ? $allowedStatus : 403;
            $status = matrixCall($token, $tenant, $method, $uri($role), $body($role))->getStatusCode();
            $opened += $status === $allowedStatus ? 1 : 0;

            if ($status !== $expected) {
                $wrong[] = "{$who} on {$label}: expected {$expected}, got {$status}";
            }
        }
    }

    // 8 endpoints x (owner, admin and the one holder of the permission each asks for) = 24 open cells of 72.
    expect($wrong)->toBe([])->and($opened)->toBe(24);
})->group('auth', 'rbac', 'sec');

it('refuses integration tokens on every role endpoint, and anonymous callers with 401', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    [$target] = matrixPerson($tenant, ['member']);
    $role = Fx::role($tenant, 'cell');
    $secret = (string) matrixCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    $calls = [
        ['GET', '/api/v1/roles'], ['POST', '/api/v1/roles'], ['GET', "/api/v1/roles/{$role}"], ['PATCH', "/api/v1/roles/{$role}"],
        ['PUT', "/api/v1/roles/{$role}/permissions"], ['DELETE', "/api/v1/roles/{$role}"],
        ['GET', "/api/v1/members/{$target->id}/roles"], ['PUT', "/api/v1/members/{$target->id}/roles"],
    ];

    $wrong = [];
    foreach ($calls as [$method, $uri]) {
        $integration = Http::send($method, $uri, ['Authorization' => 'Bearer '.$secret], [])->getStatusCode();
        $anonymous = Http::send($method, $uri, ['X-Tenant-ID' => $tenant], [])->getStatusCode();

        if ($integration !== 403) {
            $wrong[] = "integration token on {$method} {$uri}: expected 403, got {$integration}";
        }
        if ($anonymous !== 401) {
            $wrong[] = "anonymous on {$method} {$uri}: expected 401, got {$anonymous}";
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');

it('answers the cookie session of the web app like the phone token, on a read and a change', function () {
    $tenant = matrixWorkspace();
    [$admin] = matrixPerson($tenant, ['admin']);
    [$member] = matrixPerson($tenant, ['member']);
    $role = Fx::role($tenant, 'cell');

    AuthFlow::reset();
    AuthFlow::login($admin)->assertOk();
    AuthFlow::send('GET', '/api/v1/roles', headers: ['X-Tenant-ID' => $tenant])->assertOk();
    AuthFlow::send('PATCH', "/api/v1/roles/{$role}", ['name' => 'Renamed'], ['X-Tenant-ID' => $tenant])->assertOk();

    AuthFlow::reset();
    AuthFlow::login($member)->assertOk();
    AuthFlow::send('GET', '/api/v1/roles', headers: ['X-Tenant-ID' => $tenant])->assertForbidden();
    AuthFlow::send('PATCH', "/api/v1/roles/{$role}", ['name' => 'Hacked'], ['X-Tenant-ID' => $tenant])->assertForbidden();
    expect(Fx::db()->table('roles')->where('id', $role)->value('name'))->toBe('Renamed');
})->group('auth', 'rbac', 'sec');

it('gates every workspace invitation endpoint on member.invite, requires role.assign too when roles are named, and refuses integration tokens', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    $people = [
        'owner' => $owner,
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'member' => matrixPerson($tenant, ['member'])[1],
        'no role' => matrixPerson($tenant)[1],
        'only member.invite' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT'])[1],
        'only role.assign' => matrixPerson($tenant, grants: ['role.assign' => 'TENANT'])[1],
        'invite and assign' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT', 'role.assign' => 'TENANT'])[1],
    ];
    $emptyRole = Fx::role($tenant, 'invite_matrix_empty');
    $secret = (string) matrixCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');
    $serial = 0;

    $freshInvitation = function () use ($tenant, &$serial): string {
        $n = ++$serial;
        $user = Fx::user();

        return Fx::invitation($tenant, Fx::membership($tenant, $user, 'INVITED'), "matrix-inv-{$n}@example.test");
    };

    $endpoints = [
        ['list', 'GET', fn () => '/api/v1/invitations', fn () => [], ['owner', 'admin', 'only member.invite', 'invite and assign'], 200],
        ['invite plain', 'POST', fn () => '/api/v1/invitations', function () use (&$serial): array {
            return ['email' => 'plain-'.(++$serial).'@example.test', 'full_name' => 'Plain Guest'];
        }, ['owner', 'admin', 'only member.invite', 'invite and assign'], 201],
        ['invite with role', 'POST', fn () => '/api/v1/invitations', function () use (&$serial, $emptyRole): array {
            return ['email' => 'roled-'.(++$serial).'@example.test', 'full_name' => 'Roled Guest', 'role_ids' => [$emptyRole]];
        }, ['owner', 'admin', 'invite and assign'], 201],
        ['resend', 'POST', fn (string $inv) => "/api/v1/invitations/{$inv}/resend", fn () => [], ['owner', 'admin', 'only member.invite', 'invite and assign'], 200],
        ['revoke', 'DELETE', fn (string $inv) => "/api/v1/invitations/{$inv}", fn () => [], ['owner', 'admin', 'only member.invite', 'invite and assign'], 204],
    ];

    $wrong = [];
    foreach ($endpoints as [$label, $method, $uri, $body, $allowedHolders, $allowedStatus]) {
        foreach ($people as $who => $token) {
            $inv = $freshInvitation();
            $expected = in_array($who, $allowedHolders, true) ? $allowedStatus : 403;
            $status = matrixCall($token, $tenant, $method, $uri($inv), $body())->getStatusCode();
            if ($status !== $expected) {
                $wrong[] = "{$who} on {$label}: expected {$expected}, got {$status}";
            }
        }

        $inv = $freshInvitation();
        $integration = Http::send($method, $uri($inv), ['Authorization' => 'Bearer '.$secret], $body())->getStatusCode();
        $anonymous = Http::send($method, $uri($inv), ['X-Tenant-ID' => $tenant], $body())->getStatusCode();
        if ($integration !== 403) {
            $wrong[] = "integration token on {$label}: expected 403, got {$integration}";
        }
        if ($anonymous !== 401) {
            $wrong[] = "anonymous on {$label}: expected 401, got {$anonymous}";
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');

it('gates linking a member to an employee on member.update and employee.view together, ending the link on member.update alone, and refuses integration tokens', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    $people = [
        'owner' => $owner,
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'member' => matrixPerson($tenant, ['member'])[1],
        'no role' => matrixPerson($tenant)[1],
        'only member.update' => matrixPerson($tenant, grants: ['member.update' => 'TENANT'])[1],
        'only employee.view' => matrixPerson($tenant, grants: ['employee.view' => 'TENANT'])[1],
        'member.update and employee.view' => matrixPerson($tenant, grants: ['member.update' => 'TENANT', 'employee.view' => 'TENANT'])[1],
    ];
    $secret = (string) matrixCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');
    $serial = 0;

    // A member of their own and an employee of their own for every call, linked or not as the call needs.
    $fresh = function (bool $linked) use ($tenant, &$serial): array {
        $n = ++$serial;
        $employee = Fx::employee($tenant, "E-link-{$n}");
        $user = Fx::user();
        Fx::membership($tenant, $user, 'ACTIVE', $linked ? $employee : null);

        return ["/api/v1/members/{$user}/employee", ['employee_id' => $employee]];
    };

    $endpoints = [
        ['link', 'PUT', false, ['owner', 'admin', 'member.update and employee.view'], 200],
        ['unlink', 'DELETE', true, ['owner', 'admin', 'only member.update', 'member.update and employee.view'], 204],
    ];

    $wrong = [];
    foreach ($endpoints as [$label, $method, $linked, $allowedHolders, $allowedStatus]) {
        foreach ($people as $who => $token) {
            [$uri, $body] = $fresh($linked);
            $expected = in_array($who, $allowedHolders, true) ? $allowedStatus : 403;
            $status = matrixCall($token, $tenant, $method, $uri, $method === 'PUT' ? $body : [])->getStatusCode();
            if ($status !== $expected) {
                $wrong[] = "{$who} on {$label}: expected {$expected}, got {$status}";
            }
        }

        [$uri, $body] = $fresh($linked);
        $integration = Http::send($method, $uri, ['Authorization' => 'Bearer '.$secret], $method === 'PUT' ? $body : [])->getStatusCode();
        $anonymous = Http::send($method, $uri, ['X-Tenant-ID' => $tenant], $method === 'PUT' ? $body : [])->getStatusCode();
        if ($integration !== 403) {
            $wrong[] = "integration token on {$label}: expected 403, got {$integration}";
        }
        if ($anonymous !== 401) {
            $wrong[] = "anonymous on {$label}: expected 401, got {$anonymous}";
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');

it('asks for member.update and employee.view as well when an invitation wants the link, and for nothing more otherwise', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    $people = [
        'owner' => $owner,
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'only member.invite' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT'])[1],
        'invite and update' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT', 'member.update' => 'TENANT'])[1],
        'invite and view' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT', 'employee.view' => 'TENANT'])[1],
        'invite, update and view' => matrixPerson($tenant, grants: ['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => 'TENANT'])[1],
        'update and view, no invite' => matrixPerson($tenant, grants: ['member.update' => 'TENANT', 'employee.view' => 'TENANT'])[1],
    ];
    $serial = 0;
    $invite = function (string $token, bool $link) use ($tenant, &$serial): int {
        return matrixCall($token, $tenant, 'POST', '/api/v1/invitations', ['email' => 'link-matrix-'.(++$serial).'@example.test', 'full_name' => 'Guest', 'link_employee_by_email' => $link])->getStatusCode();
    };

    $wrong = [];
    foreach ($people as $who => $token) {
        $mayInvite = in_array($who, ['owner', 'admin', 'only member.invite', 'invite and update', 'invite and view', 'invite, update and view'], true);
        $mayAskForLink = in_array($who, ['owner', 'admin', 'invite, update and view'], true);
        foreach ([[false, $mayInvite ? 201 : 403], [true, $mayAskForLink ? 201 : 403]] as [$link, $expected]) {
            $status = $invite($token, $link);
            if ($status !== $expected) {
                $wrong[] = $who.($link ? ' asking for the link' : ' without it').": expected {$expected}, got {$status}";
            }
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');

it('lets only employee.update, in its scope, change the status of an employee, and takes the member out only when that was allowed', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    $people = [
        'owner' => $owner,
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'member' => matrixPerson($tenant, ['member'])[1],
        'no role' => matrixPerson($tenant)[1],
        'only employee.view' => matrixPerson($tenant, grants: ['employee.view' => 'TENANT'])[1],
        'only member.update' => matrixPerson($tenant, grants: ['member.update' => 'TENANT'])[1],
        'employee.update' => matrixPerson($tenant, grants: ['employee.update' => 'TENANT'])[1],
        'employee.update, narrow scope, no employee' => matrixPerson($tenant, grants: ['employee.update' => 'DEPARTMENT'])[1],
    ];
    $allowed = ['owner', 'admin', 'employee.update'];
    $secret = (string) matrixCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');
    $serial = 0;

    // An employee of their own, with an active member linked, for every call.
    $fresh = function () use ($tenant, &$serial): array {
        $employee = Fx::employee($tenant, 'E-off-'.(++$serial));
        $membership = Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee);

        return ["/api/v1/employees/{$employee}/status", $membership];
    };
    $stateOf = fn (string $membership): string => (string) Fx::db()->table('tenant_users')->where('id', $membership)->value('status');

    $wrong = [];
    foreach ($people as $who => $token) {
        [$uri, $membership] = $fresh();
        $expected = in_array($who, $allowed, true) ? 200 : 403;
        $status = matrixCall($token, $tenant, 'POST', $uri, ['status' => 'TERMINATED'])->getStatusCode();
        if ($status !== $expected) {
            $wrong[] = "{$who}: expected {$expected}, got {$status}";
        }
        // The member is out exactly when the change was allowed, never because of a refused one.
        $expectedMember = $expected === 200 ? 'SUSPENDED' : 'ACTIVE';
        if ($stateOf($membership) !== $expectedMember) {
            $wrong[] = "{$who}: the member should be {$expectedMember}, is {$stateOf($membership)}";
        }
    }

    [$uri, $membership] = $fresh();
    $integration = Http::send('POST', $uri, ['Authorization' => 'Bearer '.$secret], ['status' => 'TERMINATED'])->getStatusCode();
    $anonymous = Http::send('POST', $uri, ['X-Tenant-ID' => $tenant], ['status' => 'TERMINATED'])->getStatusCode();
    if ($integration !== 403) {
        $wrong[] = "integration token: expected 403, got {$integration}";
    }
    if ($anonymous !== 401) {
        $wrong[] = "anonymous: expected 401, got {$anonymous}";
    }
    if ($stateOf($membership) !== 'ACTIVE') {
        $wrong[] = 'the member should be ACTIVE after a refused call, is '.$stateOf($membership);
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');

it('lets employee.update reach only the employees of its scope, and offboards only for those', function () {
    $world = ScopeFixtures::world();
    $tenant = $world['tenant'];
    $token = ScopeFixtures::token(ScopeFixtures::person($tenant, $world['emp']['E-sales1'], ['employee.update' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT']));
    $link = function (string $code) use ($tenant, $world): string {
        return Fx::membership($tenant, Fx::user(), 'ACTIVE', $world['emp'][$code]);
    };
    $inside = $link('E-sales2');
    $below = $link('E-north');
    $outside = $link('E-support');

    $answers = [];
    foreach (['E-sales2', 'E-north', 'E-support'] as $code) {
        $answers[$code] = matrixCall($token, $tenant, 'POST', "/api/v1/employees/{$world['emp'][$code]}/status", ['status' => 'TERMINATED'])->getStatusCode();
    }

    expect($answers)->toBe(['E-sales2' => 200, 'E-north' => 200, 'E-support' => 403])
        ->and(Fx::db()->table('tenant_users')->whereIn('id', [$inside, $below])->pluck('status')->unique()->all())->toBe(['SUSPENDED'])
        ->and(Fx::db()->table('tenant_users')->where('id', $outside)->value('status'))->toBe('ACTIVE');
})->group('auth', 'rbac', 'sec');

it('gates suspending a member and letting them back on member.update alone, and refuses integration tokens', function () {
    $tenant = matrixWorkspace();
    [, $owner] = matrixPerson($tenant, owner: true);
    $people = [
        'owner' => $owner,
        'admin' => matrixPerson($tenant, ['admin'])[1],
        'member' => matrixPerson($tenant, ['member'])[1],
        'no role' => matrixPerson($tenant)[1],
        'only member.view' => matrixPerson($tenant, grants: ['member.view' => 'TENANT'])[1],
        'only role.assign' => matrixPerson($tenant, grants: ['role.assign' => 'TENANT'])[1],
        'only member.update' => matrixPerson($tenant, grants: ['member.update' => 'TENANT'])[1],
    ];
    $secret = (string) matrixCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    // A member of their own for every call, suspended or not as the call needs.
    $fresh = function (string $status) use ($tenant): string {
        $user = Fx::user();
        Fx::membership($tenant, $user, $status);

        return $user;
    };

    $endpoints = [['suspend', 'ACTIVE'], ['reactivate', 'SUSPENDED']];
    $wrong = [];
    foreach ($endpoints as [$action, $status]) {
        foreach ($people as $who => $token) {
            $expected = in_array($who, ['owner', 'admin', 'only member.update'], true) ? 200 : 403;
            $got = matrixCall($token, $tenant, 'POST', "/api/v1/members/{$fresh($status)}/{$action}", [])->getStatusCode();
            if ($got !== $expected) {
                $wrong[] = "{$who} on {$action}: expected {$expected}, got {$got}";
            }
        }

        $integration = Http::send('POST', "/api/v1/members/{$fresh($status)}/{$action}", ['Authorization' => 'Bearer '.$secret], [])->getStatusCode();
        $anonymous = Http::send('POST', "/api/v1/members/{$fresh($status)}/{$action}", ['X-Tenant-ID' => $tenant], [])->getStatusCode();
        if ($integration !== 403) {
            $wrong[] = "integration token on {$action}: expected 403, got {$integration}";
        }
        if ($anonymous !== 401) {
            $wrong[] = "anonymous on {$action}: expected 401, got {$anonymous}";
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'rbac', 'sec');
