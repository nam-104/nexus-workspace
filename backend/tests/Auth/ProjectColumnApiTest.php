<?php

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-04, step 4.2: /projects/{project}/columns (list, create, rename, order, delete). Every case runs through the
// HTTP API.

const COL_MISSING = '0198a1c2-0000-7000-8000-0000000000fe';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function colCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * Projects P (ACTIVE), Q (ACTIVE) and A (ARCHIVED) of one workspace, each with the five default columns. People, with
 * project.view and project.update at PARTICIPANT unless said: mgr MANAGER, mem MEMBER and vie VIEWER of P and A; own OWNER
 * of the workspace; out in nothing; admin (TENANT) in nothing; none holds no permission.
 *
 * @return array{tenant: string, p: array<string, string>, tokens: array<string, string>}
 */
function colWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = [
        'P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'),
        'Q' => Fx::project($tenant, $ws, 'Q', 'ACTIVE'),
        'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'COMPLETED'),
    ];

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

    return compact('tenant', 'p', 'tokens');
}

function colUri(string $project, ?string $column = null): string
{
    return "/api/v1/projects/{$project}/columns".($column === null ? '' : "/{$column}");
}

/** @return list<string> the names of the columns in the order of the board */
function colNames(string $project): array
{
    return array_values(array_map(strval(...), Fx::db()->table('project_columns')->where('project_id', $project)->orderBy('position')->pluck('name')->all()));
}

/** @return list<string> the ids of the columns in the order of the board */
function colIds(string $project): array
{
    return array_values(array_map(strval(...), Fx::db()->table('project_columns')->where('project_id', $project)->orderBy('position')->pluck('id')->all()));
}

/** @return array{action: string, old: mixed, new: mixed} the only audit entry about the resource */
function colAudit(string $id): array
{
    $entry = Fx::db()->table('audit_logs')->where('resource_id', $id)->sole();

    return ['action' => (string) $entry->action, 'old' => json_decode((string) $entry->old_values, true), 'new' => json_decode((string) $entry->new_values, true)];
}

it('lists the columns of the project only, in the order of the board, an archived one too', function () {
    $world = colWorld();
    Fx::projectColumn($world['tenant'], $world['p']['P'], 'Đã phát hành', 'DONE');
    $names = fn (string $project) => array_column((array) colCall($world['tokens']['vie'], $world['tenant'], 'GET', colUri($world['p'][$project]))->assertOk()->json('data'), 'name');

    expect($names('P'))->toBe([...array_values(ProjectColumn::DEFAULTS), 'Đã phát hành'])
        ->and($names('A'))->toBe(array_values(ProjectColumn::DEFAULTS));
    colCall($world['tokens']['vie'], $world['tenant'], 'GET', colUri($world['p']['Q']))->assertForbidden();
})->group('auth', 'scope');

it('creates a column after the others, with an audit entry', function () {
    $world = colWorld();

    $id = (string) colCall($world['tokens']['mgr'], $world['tenant'], 'POST', colUri($world['p']['P']), ['name' => 'Đã phát hành', 'status' => 'DONE'])
        ->assertCreated()
        ->assertJsonPath('data.project_id', $world['p']['P'])
        ->assertJsonPath('data.name', 'Đã phát hành')
        ->assertJsonPath('data.status', 'DONE')
        ->assertJsonPath('data.position', 6)
        ->json('data.id');

    expect(colAudit($id))->toEqual(['action' => 'project_column.created', 'old' => null, 'new' => ['project_id' => $world['p']['P'], 'name' => 'Đã phát hành', 'status' => 'DONE']]);
})->group('auth');

it('lets the MANAGER, the OWNER of the workspace and TENANT change columns, and nobody else', function (string $who, bool $allowed) {
    $world = colWorld();
    $project = $world['p']['P'];
    $spare = Fx::projectColumn($world['tenant'], $project, 'spare');
    $call = fn (string $method, string $uri, array $body = []) => colCall($world['tokens'][$who], $world['tenant'], $method, $uri, $body);
    $before = Fx::db()->table('project_columns')->orderBy('id')->get()->toJson();

    $call('PUT', colUri($project, 'order'), ['column_ids' => array_reverse(colIds($project))])->assertStatus($allowed ? 200 : 403);
    $call('POST', colUri($project), ['name' => 'new', 'status' => 'TODO'])->assertStatus($allowed ? 201 : 403);
    $call('PATCH', colUri($project, $spare), ['name' => 'renamed'])->assertStatus($allowed ? 200 : 403);
    $call('DELETE', colUri($project, $spare))->assertStatus($allowed ? 204 : 403);

    expect(Fx::db()->table('project_columns')->orderBy('id')->get()->toJson() === $before)->toBe(! $allowed);
})->with([
    'MANAGER' => ['mgr', true],
    'OWNER of the workspace' => ['own', true],
    'TENANT' => ['admin', true],
    'MEMBER' => ['mem', false],
    'VIEWER' => ['vie', false],
    'outside the project' => ['out', false],
    'without the permission' => ['none', false],
])->group('auth', 'scope', 'rbac');

it('renames a column, keeping names unique in the project whatever their letter case', function () {
    $world = colWorld();
    [$admin, $project] = [$world['tokens']['admin'], $world['p']['P']];
    $column = (string) Fx::columnOf($project, 'DONE');

    colCall($admin, $world['tenant'], 'PATCH', colUri($project, $column), ['name' => 'Hoàn thành'])->assertOk();
    expect(Fx::db()->table('audit_logs')->where('resource_id', $column)->exists())->toBeFalse();

    foreach ([['PATCH', colUri($project, $column), ['name' => 'CẦN LÀM']], ['POST', colUri($project), ['name' => 'cần làm', 'status' => 'TODO']]] as [$method, $uri, $body]) {
        colCall($admin, $world['tenant'], $method, $uri, $body)->assertConflict()->assertJsonPath('error.code', 'project_column_name_taken');
    }
    // Another letter case of its own name is free.
    colCall($admin, $world['tenant'], 'PATCH', colUri($project, $column), ['name' => 'HOÀN THÀNH'])->assertOk()->assertJsonPath('data.name', 'HOÀN THÀNH')->assertJsonPath('data.status', 'DONE');
    expect(colAudit($column))->toBe(['action' => 'project_column.updated', 'old' => ['name' => 'Hoàn thành'], 'new' => ['name' => 'HOÀN THÀNH']]);
})->group('auth');

it('refuses bad input', function (string $method, string $path, array $body, string $field) {
    $world = colWorld();
    $project = $world['p']['P'];
    $before = colNames($project);
    $uri = colUri($project).str_replace('{column}', (string) Fx::columnOf($project, 'TODO'), $path);

    $response = colCall($world['tokens']['admin'], $world['tenant'], $method, $uri, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(array_keys((array) $response->json('error.details.fields')))->toContain($field)
        ->and(colNames($project))->toBe($before);
})->with([
    'no name' => ['POST', '', ['status' => 'TODO'], 'name'],
    'a long name' => ['POST', '', ['name' => str_repeat('a', 51), 'status' => 'TODO'], 'name'],
    'a control character' => ['POST', '', ['name' => "a\x07b", 'status' => 'TODO'], 'name'],
    'no status' => ['POST', '', ['name' => 'x'], 'status'],
    'an unknown status' => ['POST', '', ['name' => 'x', 'status' => 'BLOCKED'], 'status'],
    'another status for a column' => ['PATCH', '/{column}', ['name' => 'x', 'status' => 'DONE'], 'status'],
    'a position by hand' => ['PATCH', '/{column}', ['name' => 'x', 'position' => 1], 'position'],
    'an order of nothing' => ['PUT', '/order', ['column_ids' => []], 'column_ids'],
    'a column twice in the order' => ['PUT', '/order', ['column_ids' => [COL_MISSING, strtoupper(COL_MISSING)]], 'column_ids.1'],
    'an order of no ids' => ['PUT', '/order', ['column_ids' => ['x']], 'column_ids.0'],
    'a target that is no id' => ['DELETE', '/{column}?target_column_id=x', [], 'target_column_id'],
])->group('auth');

it('allows 20 columns in a project and no more', function () {
    $world = colWorld();
    foreach (range(6, 19) as $i) {
        Fx::projectColumn($world['tenant'], $world['p']['P'], "c{$i}");
    }
    $add = fn (string $name) => colCall($world['tokens']['admin'], $world['tenant'], 'POST', colUri($world['p']['P']), ['name' => $name, 'status' => 'TODO']);

    $add('the last')->assertCreated();
    $add('one more')->assertConflict()->assertJsonPath('error.code', 'project_column_limit');
    // All of them on one page of the default size.
    colCall($world['tokens']['admin'], $world['tenant'], 'GET', colUri($world['p']['P']))->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 20);
})->group('auth');

it('puts the columns in the order given, and answers 409 when the set is not the one there is', function () {
    $world = colWorld();
    [$admin, $project] = [$world['tokens']['admin'], $world['p']['P']];
    $ids = colIds($project);
    $order = fn (array $ids) => colCall($admin, $world['tenant'], 'PUT', colUri($project, 'order'), ['column_ids' => $ids]);

    $order($ids)->assertOk();
    expect(Fx::db()->table('audit_logs')->where('resource_id', $project)->exists())->toBeFalse();

    $new = [$ids[4], $ids[0], $ids[3], $ids[1], $ids[2]];
    expect(array_column((array) $order(array_map(strtoupper(...), $new))->assertOk()->json('data'), 'id'))->toBe($new)
        ->and(colIds($project))->toBe($new)
        ->and(colAudit($project))->toBe(['action' => 'project.columns_reordered', 'old' => ['column_ids' => $ids], 'new' => ['column_ids' => $new]]);

    $foreign = colIds($world['p']['Q'])[0];
    foreach ([array_slice($new, 1), [...$new, $foreign], [$foreign, ...array_slice($new, 1)]] as $set) {
        $order($set)->assertConflict()->assertJsonPath('error.code', 'project_columns_changed');
    }
    expect(colIds($project))->toBe($new)
        ->and(colIds($world['p']['Q'])[0])->toBe($foreign);
})->group('auth');

it('deletes a column with tasks only when another column of the status takes them, behind its own cards', function () {
    $world = colWorld();
    [$admin, $tenant, $project] = [$world['tokens']['admin'], $world['tenant'], $world['p']['P']];
    $done = (string) Fx::columnOf($project, 'DONE');
    $released = Fx::projectColumn($tenant, $project, 'Đã phát hành', 'DONE');
    $card = fn (string $title, string $column, int $position, array $more = []) => Fx::task($tenant, $project, ['title' => $title, 'status' => 'DONE', 'column_id' => $column, 'position' => $position, ...$more]);
    $card('there', $released, 5000);
    // Made, and with ids, in another order than the one on the board.
    $card('second', $done, 2048, ['id' => '0198a1c2-0000-7000-8000-000000000001']);
    $card('first', $done, 7, ['id' => '0198a1c2-0000-7000-8000-000000000002']);
    $gone = $card('deleted', $done, 1, ['deleted_at' => now(), 'updated_at' => '2026-01-01 00:00:00+00']);
    $uri = colUri($project, $done);

    colCall($admin, $tenant, 'DELETE', $uri)->assertConflict()->assertJsonPath('error.code', 'project_column_not_empty');
    foreach ([Fx::columnOf($project, 'TODO'), Fx::columnOf($world['p']['Q'], 'DONE'), $done, COL_MISSING] as $target) {
        colCall($admin, $tenant, 'DELETE', "{$uri}?target_column_id={$target}")->assertUnprocessable()->assertJsonPath('error.code', 'project_column_target_invalid');
    }
    // The body of a DELETE does not count.
    colCall($admin, $tenant, 'DELETE', $uri, ['target_column_id' => $released])->assertConflict();
    expect(Fx::db()->table('tasks')->where('column_id', $done)->count())->toBe(3);

    colCall($admin, $tenant, 'DELETE', "{$uri}?target_column_id={$released}")->assertNoContent();

    $cards = Fx::db()->table('tasks')->where('column_id', $released)->whereNull('deleted_at')->orderBy('position')->get();
    expect($cards->map(fn (stdClass $row) => [$row->title, $row->position, $row->board_version])->all())->toBe([['there', 5000, 1], ['first', 6024, 2], ['second', 7048, 2]]);
    $deleted = Fx::db()->table('tasks')->where('id', $gone)->sole();
    expect([$deleted->column_id, $deleted->board_version])->toBe([$released, 1])
        ->and((string) $deleted->updated_at)->toStartWith('2026-01-01')
        ->and(Fx::db()->table('project_columns')->where('id', $done)->exists())->toBeFalse()
        ->and(colAudit($done))->toEqual(['action' => 'project_column.deleted', 'old' => [
            'project_id' => $project, 'name' => 'Hoàn thành', 'status' => 'DONE', 'task_count' => 2, 'moved_to_column_id' => $released,
        ], 'new' => null]);
})->group('auth');

it('deletes a column that only deleted tasks are in without a target: they go to the first column left of the status', function () {
    $world = colWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    $first = Fx::projectColumn($tenant, $project, 'Đã phát hành', 'DONE');
    Fx::projectColumn($tenant, $project, 'Lưu', 'DONE');
    $done = (string) Fx::columnOf($project, 'DONE');
    $gone = Fx::task($tenant, $project, ['status' => 'DONE', 'column_id' => $done, 'deleted_at' => now()]);

    colCall($world['tokens']['admin'], $tenant, 'DELETE', colUri($project, $done))->assertNoContent();

    expect(Fx::db()->table('tasks')->where('id', $gone)->value('column_id'))->toBe($first)
        ->and(colAudit($done)['old'])->toMatchArray(['task_count' => 0, 'moved_to_column_id' => null]);
})->group('auth');

it('keeps the last column of a status, with or without tasks', function (bool $withTask) {
    $world = colWorld();
    $project = $world['p']['P'];
    if ($withTask) {
        Fx::task($world['tenant'], $project);
    }
    $column = (string) Fx::columnOf($project, 'TODO');

    foreach (['', '?target_column_id='.Fx::columnOf($project, 'DONE')] as $query) {
        colCall($world['tokens']['admin'], $world['tenant'], 'DELETE', colUri($project, $column).$query)->assertConflict()->assertJsonPath('error.code', 'project_column_last_of_status');
    }
    expect(Fx::columnOf($project, 'TODO'))->toBe($column);
})->with(['empty' => [false], 'with a task' => [true]])->group('auth');

it('answers 404 for a column of another project, and 409 for any change in an archived project', function () {
    $world = colWorld();
    [$admin, $tenant] = [$world['tokens']['admin'], $world['tenant']];
    $state = fn () => Fx::db()->table('project_columns')->where('tenant_id', $tenant)->orderBy('id')->get()->toJson();
    Fx::projectColumn($tenant, $world['p']['Q'], 'spare');
    $archived = $world['p']['A'];
    $spare = Fx::projectColumn($tenant, $archived, 'spare');
    $before = $state();

    foreach ([(string) Fx::columnOf($world['p']['Q'], 'TODO'), COL_MISSING] as $column) {
        colCall($admin, $tenant, 'PATCH', colUri($world['p']['P'], $column), ['name' => 'x'])->assertNotFound();
        colCall($admin, $tenant, 'DELETE', colUri($world['p']['P'], $column))->assertNotFound();
    }
    foreach ([
        ['POST', colUri($archived), ['name' => 'x', 'status' => 'TODO']],
        ['PUT', colUri($archived, 'order'), ['column_ids' => array_reverse(colIds($archived))]],
        ['PATCH', colUri($archived, $spare), ['name' => 'x']],
        ['DELETE', colUri($archived, $spare), []],
    ] as [$method, $uri, $body]) {
        colCall($admin, $tenant, $method, $uri, $body)->assertConflict()->assertJsonPath('error.code', 'project_archived');
    }
    expect($state())->toBe($before);
})->group('auth');

it('locks the project for update before it reads or changes a column', function (string $method, string $path, array $body) {
    $world = colWorld();
    $project = $world['p']['P'];
    $spare = Fx::projectColumn($world['tenant'], $project, 'spare');
    $body = $path === '/order' ? ['column_ids' => array_reverse(colIds($project))] : $body;
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    colCall($world['tokens']['admin'], $world['tenant'], $method, colUri($project).str_replace('{column}', $spare, $path), $body)->assertSuccessful();

    $lock = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'from "projects"') && str_contains($sql, 'for update')));
    $first = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'project_columns')));
    expect($lock)->not->toBeNull()->and($first)->not->toBeNull()->and((int) $lock < (int) $first)->toBeTrue();
})->with([
    'create' => ['POST', '', ['name' => 'x', 'status' => 'TODO']],
    'order' => ['PUT', '/order', []],
    'rename' => ['PATCH', '/{column}', ['name' => 'x']],
    'delete' => ['DELETE', '/{column}', []],
])->group('auth');
