<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-03, step 3.4: /projects/{project}/labels (list, create, change, delete). Every case runs through the HTTP API.
// Giving labels to tasks is in TaskApiTest.

const LBL_MISSING = '0198a1c2-0000-7000-8000-0000000000fe';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function lblCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * Projects P (ACTIVE), Q (ACTIVE) and A (ARCHIVED) of one workspace, with the label "bug" in each. People, with
 * project.view and project.update at PARTICIPANT unless said: mgr MANAGER, mem MEMBER and vie VIEWER of P and A; own OWNER
 * of the workspace; out in nothing; admin (TENANT) in nothing; none holds no permission.
 *
 * @return array{tenant: string, p: array<string, string>, l: array<string, string>, tokens: array<string, string>}
 */
function lblWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = [
        'P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'),
        'Q' => Fx::project($tenant, $ws, 'Q', 'ACTIVE'),
        'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'COMPLETED'),
    ];
    $l = array_map(fn (string $project) => Fx::projectLabel($tenant, $project), $p);

    $tokens = [];
    foreach (['mgr' => 'MANAGER', 'mem' => 'MEMBER', 'vie' => 'VIEWER', 'own' => null, 'out' => null, 'admin' => null, 'none' => null] as $name => $role) {
        $scope = $name === 'admin' ? 'TENANT' : 'PARTICIPANT';
        $user = ScopeFixtures::person($tenant, null, $name === 'none' ? [] : ['project.view' => $scope, 'project.update' => $scope]);
        $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
        if ($role !== null) {
            Fx::projectMember($tenant, $p['P'], $tu, $role);
            Fx::projectMember($tenant, $p['A'], $tu, $role);
        }
        if ($name === 'own') {
            Fx::workspaceMember($tenant, $ws, $tu, 'OWNER');
        }
        $tokens[$name] = ScopeFixtures::token($user);
    }

    return compact('tenant', 'p', 'l', 'tokens');
}

function lblUri(string $project, ?string $label = null): string
{
    return "/api/v1/projects/{$project}/labels".($label === null ? '' : "/{$label}");
}

/** @return list<array{action: string, old: mixed, new: mixed}> the audit entries about a label, oldest first */
function lblAudit(string $label): array
{
    $entries = Fx::db()->table('audit_logs')->where('resource_type', 'project_label')->where('resource_id', $label)->orderBy('created_at')->get();

    return array_values($entries->map(fn (stdClass $entry): array => [
        'action' => (string) $entry->action, 'old' => json_decode((string) $entry->old_values, true), 'new' => json_decode((string) $entry->new_values, true),
    ])->all());
}

it('creates a label with its color in upper case and an audit entry', function () {
    $world = lblWorld();

    $response = lblCall($world['tokens']['mgr'], $world['tenant'], 'POST', lblUri($world['p']['P']), ['name' => 'Cần gấp', 'color' => '#0e8a16'])
        ->assertCreated()
        ->assertJsonPath('data.project_id', $world['p']['P'])
        ->assertJsonPath('data.name', 'Cần gấp')
        ->assertJsonPath('data.color', '#0E8A16');

    $audit = lblAudit((string) $response->json('data.id'));
    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('project_label.created')
        ->and($audit[0]['new'])->toEqual(['project_id' => $world['p']['P'], 'name' => 'Cần gấp', 'color' => '#0E8A16']);
})->group('auth');

it('lists the labels of the project only, by name, an archived one too', function () {
    $world = lblWorld();
    Fx::projectLabel($world['tenant'], $world['p']['P'], 'api');

    $names = fn (string $project) => array_column((array) lblCall($world['tokens']['vie'], $world['tenant'], 'GET', lblUri($world['p'][$project]))->assertOk()->json('data'), 'name');
    expect($names('P'))->toBe(['api', 'bug'])->and($names('A'))->toBe(['bug']);
    lblCall($world['tokens']['vie'], $world['tenant'], 'GET', lblUri($world['p']['Q']))->assertForbidden();
})->group('auth', 'scope');

it('lets the MANAGER, the OWNER of the workspace and TENANT change labels, and nobody else', function (string $who, bool $allowed) {
    $world = lblWorld();
    $token = $world['tokens'][$who];
    $uri = lblUri($world['p']['P'], $world['l']['P']);

    lblCall($token, $world['tenant'], 'POST', lblUri($world['p']['P']), ['name' => 'new', 'color' => '#000000'])->assertStatus($allowed ? 201 : 403);
    lblCall($token, $world['tenant'], 'PATCH', $uri, ['name' => 'defect'])->assertStatus($allowed ? 200 : 403);
    lblCall($token, $world['tenant'], 'DELETE', $uri)->assertStatus($allowed ? 204 : 403);

    expect(Fx::db()->table('project_labels')->where('project_id', $world['p']['P'])->pluck('name')->all())->toBe($allowed ? ['new'] : ['bug']);
})->with([
    'MANAGER' => ['mgr', true],
    'OWNER of the workspace' => ['own', true],
    'TENANT' => ['admin', true],
    'MEMBER' => ['mem', false],
    'VIEWER' => ['vie', false],
    'outside the project' => ['out', false],
    'without the permission' => ['none', false],
])->group('auth', 'scope', 'rbac');

it('keeps names unique in the project ignoring letter case, not across projects', function () {
    $world = lblWorld();
    $admin = $world['tokens']['admin'];
    $other = Fx::projectLabel($world['tenant'], $world['p']['P'], 'api');

    lblCall($admin, $world['tenant'], 'POST', lblUri($world['p']['P']), ['name' => 'BUG', 'color' => '#000000'])->assertConflict()->assertJsonPath('error.code', 'project_label_name_taken');
    lblCall($admin, $world['tenant'], 'PATCH', lblUri($world['p']['P'], $other), ['name' => 'Bug'])->assertConflict()->assertJsonPath('error.code', 'project_label_name_taken');
    // Another letter case of its own name, and a name only another project has, are free.
    lblCall($admin, $world['tenant'], 'PATCH', lblUri($world['p']['P'], $other), ['name' => 'API'])->assertOk()->assertJsonPath('data.name', 'API');
    lblCall($admin, $world['tenant'], 'POST', lblUri($world['p']['Q']), ['name' => 'api', 'color' => '#000000'])->assertCreated();
})->group('auth');

it('changes only what is sent and different, with the old and new values in the audit entry', function () {
    $world = lblWorld();
    $uri = lblUri($world['p']['P'], $world['l']['P']);

    lblCall($world['tokens']['mgr'], $world['tenant'], 'PATCH', $uri, ['name' => 'bug', 'color' => '#d93f0b'])->assertOk();
    expect(lblAudit($world['l']['P']))->toBe([]);

    lblCall($world['tokens']['mgr'], $world['tenant'], 'PATCH', $uri, ['name' => 'bug', 'color' => '#111111'])->assertOk()->assertJsonPath('data.color', '#111111');
    $audit = lblAudit($world['l']['P']);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('project_label.updated')
        ->and($audit[0]['old'])->toBe(['color' => '#D93F0B'])
        ->and($audit[0]['new'])->toBe(['color' => '#111111']);
})->group('auth');

it('refuses bad input', function (string $method, array $body, string $field) {
    $world = lblWorld();
    $uri = lblUri($world['p']['P'], $method === 'PATCH' ? $world['l']['P'] : null);

    $response = lblCall($world['tokens']['admin'], $world['tenant'], $method, $uri, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(array_keys((array) $response->json('error.details.fields')))->toContain($field);
})->with([
    'no name' => ['POST', ['color' => '#000000'], 'name'],
    'a long name' => ['POST', ['name' => str_repeat('a', 51), 'color' => '#000000'], 'name'],
    'a control character' => ['POST', ['name' => "a\x07b", 'color' => '#000000'], 'name'],
    'no color' => ['POST', ['name' => 'x'], 'color'],
    'a color name' => ['POST', ['name' => 'x', 'color' => 'red'], 'color'],
    'a short color' => ['POST', ['name' => 'x', 'color' => '#FFF'], 'color'],
    'nothing to change' => ['PATCH', [], 'name'],
    'a null color' => ['PATCH', ['color' => null], 'color'],
])->group('auth');

it('deletes a label for good, off the tasks that carry it, with the number of tasks in the audit entry', function () {
    $world = lblWorld();
    $task = Fx::task($world['tenant'], $world['p']['P']);
    $stays = Fx::projectLabel($world['tenant'], $world['p']['P'], 'api');
    Fx::taskLabel($world['tenant'], $world['p']['P'], $task, $world['l']['P']);
    Fx::taskLabel($world['tenant'], $world['p']['P'], $task, $stays);

    lblCall($world['tokens']['mgr'], $world['tenant'], 'DELETE', lblUri($world['p']['P'], $world['l']['P']))->assertNoContent();

    expect(Fx::db()->table('project_labels')->where('id', $world['l']['P'])->exists())->toBeFalse()
        ->and(Fx::db()->table('task_labels')->where('task_id', $task)->pluck('label_id')->all())->toBe([$stays])
        ->and(lblAudit($world['l']['P'])[0]['old'])->toEqual(['project_id' => $world['p']['P'], 'name' => 'bug', 'color' => '#D93F0B', 'task_count' => 1]);
})->group('auth');

it('answers 404 for a label of another project, and 409 for any change in an archived project', function () {
    $world = lblWorld();
    $admin = $world['tokens']['admin'];

    foreach ([$world['l']['Q'], LBL_MISSING] as $label) {
        lblCall($admin, $world['tenant'], 'PATCH', lblUri($world['p']['P'], $label), ['name' => 'x'])->assertNotFound();
        lblCall($admin, $world['tenant'], 'DELETE', lblUri($world['p']['P'], $label))->assertNotFound();
    }
    lblCall($admin, $world['tenant'], 'POST', lblUri($world['p']['A']), ['name' => 'x', 'color' => '#000000'])->assertConflict()->assertJsonPath('error.code', 'project_archived');
    lblCall($admin, $world['tenant'], 'PATCH', lblUri($world['p']['A'], $world['l']['A']), ['name' => 'x'])->assertConflict()->assertJsonPath('error.code', 'project_archived');
    lblCall($admin, $world['tenant'], 'DELETE', lblUri($world['p']['A'], $world['l']['A']))->assertConflict()->assertJsonPath('error.code', 'project_archived');

    expect(Fx::db()->table('project_labels')->where('tenant_id', $world['tenant'])->pluck('name')->all())->toBe(['bug', 'bug', 'bug']);
})->group('auth');

it('locks the project for update before it changes a label', function (string $method, array $body, string $write) {
    $world = lblWorld();
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    lblCall($world['tokens']['admin'], $world['tenant'], $method, lblUri($world['p']['P'], $method === 'POST' ? null : $world['l']['P']), $body)->assertSuccessful();

    $lock = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'from "projects"') && str_contains($sql, 'for update')));
    $change = array_key_first(array_filter($log, fn ($sql) => str_starts_with($sql, $write)));
    expect($lock)->not->toBeNull()->and($change)->not->toBeNull()->and((int) $lock < (int) $change)->toBeTrue();
})->with([
    'create' => ['POST', ['name' => 'x', 'color' => '#000000'], 'insert into "project_labels"'],
    'change' => ['PATCH', ['name' => 'x'], 'update "project_labels"'],
    'delete' => ['DELETE', [], 'delete from "project_labels"'],
])->group('auth');
