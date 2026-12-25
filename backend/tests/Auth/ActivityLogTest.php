<?php

use App\Modules\Project\Events\ProjectActivityRecorded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Architecture\SourceScanner;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-07, step 7.2: what is done through the API ends up in activities. ACT_TABLE has every action there is, and what
// its rows must be is typed in; the first test compares its keys with the actions named in the source.

const ACT_SECRET = 'Nội dung dài không được chép vào nhật ký';

/**
 * Project P (ACTIVE) with a second TODO column, a label, a PLANNED sprint, and tasks of mem: T1 (TODO, in the sprint and
 * with the label), T2 (DONE, likewise) and Td (deleted, likewise). Another project Q has a task of mem too. The caller
 * may do everything in the tenant and is in nothing.
 *
 * @return array<string, string>
 */
function actWorld(string $sprint = 'PLANNED'): array
{
    $tenant = Fx::tenant();
    $caller = ScopeFixtures::person($tenant, null, array_fill_keys([
        'project.view', 'project.create', 'project.update', 'project.delete', 'project.manage_members', 'project_workspace.view', 'project_workspace.manage_members',
        'task.view', 'task.create', 'task.update', 'task.delete', 'comment.create', 'comment.moderate',
        'attachment.create', 'attachment.moderate',
    ], 'TENANT'));
    $mem = ScopeFixtures::person($tenant, null, []);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $mem->id)->value('id');
    $ws = Fx::workspace($tenant, 'alpha');
    Fx::workspaceMember($tenant, $ws, $tu);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $q = Fx::project($tenant, $ws, 'Q', 'ACTIVE');
    Fx::projectMember($tenant, $p, $tu);
    Fx::projectMember($tenant, $q, $tu);
    $label = Fx::projectLabel($tenant, $p);
    $running = Fx::sprint($tenant, $p, '2027-01-04', '2027-01-17', $sprint);
    $in = ['sprint_id' => $running, 'assignee_tenant_user_id' => $tu];
    $tasks = [
        't1' => Fx::task($tenant, $p, $in),
        't2' => Fx::task($tenant, $p, ['status' => 'DONE'] + $in),
        'td' => Fx::task($tenant, $p, ['deleted_at' => now()] + $in),
    ];
    foreach ($tasks as $task) {
        Fx::taskLabel($tenant, $p, $task, $label);
    }

    return [
        'tenant' => $tenant, 'token' => ScopeFixtures::token($caller), 'caller' => (string) $caller->id, 'mem' => (string) $mem->id, 'tu' => $tu,
        'ws' => $ws, 'p' => $p, 'q' => $q, 'label' => $label, 'sprint' => $running, ...$tasks, 'tq' => Fx::task($tenant, $q, ['assignee_tenant_user_id' => $tu]),
        'todo' => (string) Fx::columnOf($p, 'TODO'), 'doing' => (string) Fx::columnOf($p, 'IN_PROGRESS'), 'extra' => Fx::projectColumn($tenant, $p, 'Sẵn sàng'),
    ];
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function actCall(array $w, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$uri, ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $w['tenant']], $body)->assertSuccessful();
}

/**
 * A row as it is compared: without its own id and time.
 *
 * @param  array<string, mixed>|null  $old
 * @param  array<string, mixed>|null  $new
 * @return array<string, mixed>
 */
function actRow(string $project, string $action, string $subject, ?array $old, ?array $new, ?string $task = null, bool $part = false): array
{
    return ['project_id' => $project, 'task_id' => $task, 'part' => $part, 'action' => $action, 'subject_type' => Str::before($action, '.'), 'subject_id' => $subject, 'old' => $old, 'new' => $new];
}

/**
 * @param  array<string, mixed>  $old
 * @param  array<string, mixed>  $new
 * @return array<string, mixed>
 */
function actPart(string $project, string $action, string $task, array $old, array $new): array
{
    return actRow($project, $action, $task, $old, $new, $task, true);
}

/**
 * Every action: a call that does it, which returns the rows it must leave.
 *
 * @return array<string, Closure(array<string, string>): list<array<string, mixed>>>
 */
function actTable(): array
{
    $sprint = 'Sprint 2027-01-04';

    return [
        'project.created' => function (array $w): array {
            $id = (string) actCall($w, 'POST', 'projects', ['workspace_id' => $w['ws'], 'code' => 'NEW', 'name' => 'Mới', 'description' => ACT_SECRET])->json('data.id');

            return [actRow($id, 'project.created', $id, null, ['workspace_id' => $w['ws'], 'code' => 'NEW', 'name' => 'Mới', 'manager_user_id' => null])];
        },
        'project.updated' => function (array $w): array {
            actCall($w, 'PATCH', "projects/{$w['p']}", ['name' => 'Mới', 'description' => ACT_SECRET]);

            return [actRow($w['p'], 'project.updated', $w['p'], ['name' => 'Project P'], ['name' => 'Mới', 'description_changed' => true])];
        },
        'project.status_changed' => function (array $w): array {
            actCall($w, 'POST', "projects/{$w['p']}/status", ['status' => 'ON_HOLD']);

            return [actRow($w['p'], 'project.status_changed', $w['p'], ['status' => 'ACTIVE'], ['status' => 'ON_HOLD'])];
        },
        'project.archived' => function (array $w): array {
            actCall($w, 'POST', "projects/{$w['p']}/archive");

            return [actRow($w['p'], 'project.archived', $w['p'], ['status' => 'ACTIVE'], ['status' => 'ARCHIVED'])];
        },
        'project.restored' => function (array $w): array {
            Fx::db()->table('projects')->where('id', $w['p'])->update(['status' => 'ARCHIVED', 'status_before_archive' => 'ON_HOLD']);
            actCall($w, 'POST', "projects/{$w['p']}/restore");

            return [actRow($w['p'], 'project.restored', $w['p'], ['status' => 'ARCHIVED'], ['status' => 'ON_HOLD'])];
        },
        'project.deleted' => function (array $w): array {
            actCall($w, 'DELETE', "projects/{$w['p']}");

            return [actRow($w['p'], 'project.deleted', $w['p'], ['workspace_id' => $w['ws'], 'code' => 'P', 'name' => 'Project P', 'status' => 'ACTIVE'], null)];
        },
        'project.member_added' => function (array $w): array {
            Fx::db()->table('project_members')->where('project_id', $w['p'])->delete();
            actCall($w, 'POST', "projects/{$w['p']}/members", ['user_id' => $w['mem'], 'role' => 'VIEWER']);

            return [actRow($w['p'], 'project.member_added', $w['p'], null, ['user_id' => $w['mem'], 'role' => 'VIEWER'])];
        },
        'project.member_role_changed' => function (array $w): array {
            actCall($w, 'PATCH', "projects/{$w['p']}/members/{$w['mem']}", ['role' => 'MANAGER']);

            return [actRow($w['p'], 'project.member_role_changed', $w['p'], ['user_id' => $w['mem'], 'role' => 'MEMBER'], ['user_id' => $w['mem'], 'role' => 'MANAGER'])];
        },
        'project.member_removed' => function (array $w): array {
            actCall($w, 'DELETE', "projects/{$w['p']}/members/{$w['mem']}");
            $off = [['assignee_id' => $w['mem']], ['assignee_id' => null, 'reason' => 'removed_from_project']];

            return [
                actRow($w['p'], 'project.member_removed', $w['p'], ['user_id' => $w['mem'], 'role' => 'MEMBER'], null),
                actPart($w['p'], 'task.updated', $w['t1'], ...$off), actPart($w['p'], 'task.updated', $w['t2'], ...$off),
            ];
        },
        'project.columns_reordered' => function (array $w): array {
            $from = array_map('strval', Fx::db()->table('project_columns')->where('project_id', $w['p'])->orderBy('position')->pluck('id')->all());
            actCall($w, 'PUT', "projects/{$w['p']}/columns/order", ['column_ids' => array_reverse($from)]);

            return [actRow($w['p'], 'project.columns_reordered', $w['p'], ['column_ids' => $from], ['column_ids' => array_reverse($from)])];
        },
        'project_column.created' => function (array $w): array {
            $id = (string) actCall($w, 'POST', "projects/{$w['p']}/columns", ['name' => 'Chờ', 'status' => 'IN_REVIEW'])->json('data.id');

            return [actRow($w['p'], 'project_column.created', $id, null, ['name' => 'Chờ', 'status' => 'IN_REVIEW'])];
        },
        'project_column.updated' => function (array $w): array {
            actCall($w, 'PATCH', "projects/{$w['p']}/columns/{$w['extra']}", ['name' => 'Chờ']);

            return [actRow($w['p'], 'project_column.updated', $w['extra'], ['name' => 'Sẵn sàng'], ['name' => 'Chờ'])];
        },
        'project_column.deleted' => function (array $w): array {
            actCall($w, 'DELETE', "projects/{$w['p']}/columns/{$w['todo']}?target_column_id={$w['extra']}");

            return [
                actRow($w['p'], 'project_column.deleted', $w['todo'], ['name' => 'Cần làm', 'status' => 'TODO', 'task_count' => 1, 'moved_to_column_id' => $w['extra']], ['moved_to_column' => 'Sẵn sàng']),
                actPart($w['p'], 'task.moved', $w['t1'], ['column_id' => $w['todo'], 'column' => 'Cần làm'], ['column_id' => $w['extra'], 'column' => 'Sẵn sàng']),
            ];
        },
        'project_label.created' => function (array $w): array {
            $id = (string) actCall($w, 'POST', "projects/{$w['p']}/labels", ['name' => 'gấp', 'color' => '#00ff00'])->json('data.id');

            return [actRow($w['p'], 'project_label.created', $id, null, ['name' => 'gấp', 'color' => '#00FF00'])];
        },
        'project_label.updated' => function (array $w): array {
            actCall($w, 'PATCH', "projects/{$w['p']}/labels/{$w['label']}", ['color' => '#00ff00']);

            return [actRow($w['p'], 'project_label.updated', $w['label'], ['color' => '#D93F0B'], ['name' => 'bug', 'color' => '#00FF00'])];
        },
        'project_label.deleted' => function (array $w): array {
            actCall($w, 'DELETE', "projects/{$w['p']}/labels/{$w['label']}");

            return [
                actRow($w['p'], 'project_label.deleted', $w['label'], ['name' => 'bug', 'color' => '#D93F0B', 'task_count' => 3], null),
                actPart($w['p'], 'task.updated', $w['t1'], ['label' => 'bug'], ['label' => null]), actPart($w['p'], 'task.updated', $w['t2'], ['label' => 'bug'], ['label' => null]),
            ];
        },
        'sprint.created' => function (array $w): array {
            $days = ['name' => 'S2', 'start_date' => '2027-02-01', 'end_date' => '2027-02-14'];
            $id = (string) actCall($w, 'POST', "projects/{$w['p']}/sprints", $days + ['goal' => ACT_SECRET])->json('data.id');

            return [actRow($w['p'], 'sprint.created', $id, null, $days)];
        },
        'sprint.updated' => function (array $w) use ($sprint): array {
            actCall($w, 'PATCH', "projects/{$w['p']}/sprints/{$w['sprint']}", ['end_date' => '2027-01-20', 'goal' => ACT_SECRET]);

            return [actRow($w['p'], 'sprint.updated', $w['sprint'], ['end_date' => '2027-01-17'], ['name' => $sprint, 'end_date' => '2027-01-20', 'goal_changed' => true])];
        },
        'sprint.started' => function (array $w) use ($sprint): array {
            actCall($w, 'POST', "projects/{$w['p']}/sprints/{$w['sprint']}/start");

            return [actRow($w['p'], 'sprint.started', $w['sprint'], ['status' => 'PLANNED'], ['name' => $sprint, 'status' => 'ACTIVE'])];
        },
        'sprint.completed' => function (array $w) use ($sprint): array {
            Fx::db()->table('sprints')->where('id', $w['sprint'])->update(['status' => 'ACTIVE', 'started_at' => now()]);
            $next = Fx::sprint($w['tenant'], $w['p'], '2027-02-01');
            actCall($w, 'POST', "projects/{$w['p']}/sprints/{$w['sprint']}/complete", ['target_sprint_id' => $next]);

            return [
                actRow($w['p'], 'sprint.completed', $w['sprint'], ['status' => 'ACTIVE'], ['name' => $sprint, 'status' => 'COMPLETED', 'task_count' => 1, 'moved_to_sprint_id' => $next, 'moved_to_sprint' => 'Sprint 2027-02-01']),
                actPart($w['p'], 'task.updated', $w['t1'], ['sprint_id' => $w['sprint'], 'sprint' => $sprint], ['sprint_id' => $next, 'sprint' => 'Sprint 2027-02-01']),
            ];
        },
        'sprint.deleted' => function (array $w) use ($sprint): array {
            Fx::db()->table('sprints')->where('id', $w['sprint'])->update(['goal' => ACT_SECRET]);
            actCall($w, 'DELETE', "projects/{$w['p']}/sprints/{$w['sprint']}");
            $out = [['sprint_id' => $w['sprint'], 'sprint' => $sprint], ['sprint_id' => null, 'sprint' => null]];

            return [
                actRow($w['p'], 'sprint.deleted', $w['sprint'], ['name' => $sprint, 'start_date' => '2027-01-04', 'end_date' => '2027-01-17', 'task_count' => 2], null),
                actPart($w['p'], 'task.updated', $w['t1'], ...$out), actPart($w['p'], 'task.updated', $w['t2'], ...$out),
            ];
        },
        'task.created' => function (array $w) use ($sprint): array {
            Fx::db()->table('projects')->where('id', $w['p'])->update(['next_task_number' => 9]);
            $id = (string) actCall($w, 'POST', 'tasks', [
                'project_id' => $w['p'], 'title' => 'Việc mới', 'description' => ACT_SECRET, 'assignee_id' => $w['mem'], 'sprint_id' => $w['sprint'], 'label_ids' => [$w['label']],
            ])->json('data.id');

            return [actRow($w['p'], 'task.created', $id, null, [
                'code' => 'P-9', 'title' => 'Việc mới', 'priority' => 'MEDIUM', 'due_date' => null, 'assignee_id' => $w['mem'], 'parent_task_id' => null,
                'sprint_id' => $w['sprint'], 'sprint' => $sprint, 'labels' => ['bug'],
            ], $id)];
        },
        'task.updated' => function (array $w) use ($sprint): array {
            actCall($w, 'PATCH', "tasks/{$w['t1']}", ['title' => 'Tên mới', 'description' => ACT_SECRET, 'assignee_id' => null, 'sprint_id' => null, 'label_ids' => []]);

            return [actRow($w['p'], 'task.updated', $w['t1'],
                ['title' => 'Task 1', 'assignee_id' => $w['mem'], 'sprint_id' => $w['sprint'], 'sprint' => $sprint, 'labels' => ['bug']],
                ['title' => 'Tên mới', 'description_changed' => true, 'assignee_id' => null, 'sprint_id' => null, 'sprint' => null, 'labels' => []], $w['t1'])];
        },
        'task.status_changed' => function (array $w): array {
            actCall($w, 'POST', "tasks/{$w['t1']}/status", ['status' => 'DONE']);

            return [actRow($w['p'], 'task.status_changed', $w['t1'], ['status' => 'TODO'], ['status' => 'DONE'], $w['t1'])];
        },
        'task.moved' => function (array $w): array {
            actCall($w, 'POST', "tasks/{$w['t1']}/move", ['column_id' => $w['doing'], 'after_task_id' => null, 'board_version' => 1]);

            return [actRow($w['p'], 'task.moved', $w['t1'],
                ['column_id' => $w['todo'], 'status' => 'TODO', 'column' => 'Cần làm'], ['column_id' => $w['doing'], 'status' => 'IN_PROGRESS', 'column' => 'Đang làm'], $w['t1'])];
        },
        'task.deleted' => function (array $w): array {
            actCall($w, 'DELETE', "tasks/{$w['t1']}");

            return [actRow($w['p'], 'task.deleted', $w['t1'], ['code' => 'P-1', 'title' => 'Task 1', 'status' => 'TODO'], null, $w['t1'])];
        },
        'comment.created' => function (array $w): array {
            $id = (string) actCall($w, 'POST', "tasks/{$w['t1']}/comments", ['body' => ACT_SECRET])->json('data.id');

            return [actRow($w['p'], 'comment.created', $id, null, ['parent_id' => null], $w['t1'])];
        },
        'comment.updated' => function (array $w): array {
            $parent = Fx::comment($w['tenant'], $w['p'], ['created_by' => $w['caller']]);
            $id = Fx::comment($w['tenant'], $w['p'], ['created_by' => $w['caller'], 'parent_comment_id' => $parent]);
            actCall($w, 'PATCH', "comments/{$id}", ['body' => ACT_SECRET]);

            return [actRow($w['p'], 'comment.updated', $id, null, ['parent_id' => $parent])];
        },
        'comment.deleted' => function (array $w): array {
            $id = Fx::comment($w['tenant'], $w['p'], ['task_id' => $w['t1'], 'created_by' => $w['mem'], 'body' => ACT_SECRET]);
            actCall($w, 'DELETE', "comments/{$id}");

            return [actRow($w['p'], 'comment.deleted', $id, ['parent_id' => null, 'created_by' => $w['mem']], null, $w['t1'])];
        },
        'attachment.created' => function (array $w): array {
            Storage::fake(config('filesystems.default'));
            $id = (string) Http::upload("/api/v1/tasks/{$w['t1']}/attachments", ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $w['tenant']], [], 'hello', 'plan.txt')
                ->assertCreated()->json('data.id');

            return [actRow($w['p'], 'attachment.created', $id, null, ['comment_id' => null, 'file_name' => 'plan.txt', 'size_bytes' => 5], $w['t1'])];
        },
        'attachment.deleted' => function (array $w): array {
            $id = Fx::attachment($w['tenant'], $w['p'], ['task_id' => $w['t1'], 'created_by' => $w['mem']]);
            actCall($w, 'DELETE', "attachments/{$id}");

            return [actRow($w['p'], 'attachment.deleted', $id, ['comment_id' => null, 'file_name' => 'file.pdf', 'size_bytes' => 1, 'created_by' => $w['mem']], null, $w['t1'])];
        },
    ];
}

/** @return list<array<string, mixed>> every activity as actRow() has it: those of an action first, then its parts by task */
function actRows(): array
{
    return array_values(Fx::db()->table('activities')->orderByRaw('batch_id nulls first, project_id, task_id')->get()->map(fn (object $row): array => [
        'project_id' => $row->project_id, 'task_id' => $row->task_id, 'part' => $row->batch_id !== null, 'action' => $row->action,
        'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id,
        'old' => json_decode((string) $row->old_values, true), 'new' => json_decode((string) $row->new_values, true),
    ])->all());
}

/** Refuses some activities in the database, as a fault of any kind would, for the time of the callback. */
function actRefusing(string $condition, Closure $callback): void
{
    $db = DB::connection('pgsql_migrate');
    $db->statement("alter table activities add constraint act_refuse check (not ({$condition}))");
    try {
        $callback();
    } finally {
        $db->statement('alter table activities drop constraint act_refuse');
    }
}

it('knows every action the source records about a project, and nothing records one past the journal', function () {
    $actions = [];
    $auditors = [];
    foreach (['Project', 'Work'] as $module) {
        foreach (SourceScanner::files("app/Modules/{$module}") as $path => $source) {
            $code = SourceScanner::code($source);
            preg_match_all("/->record\(\s*'([a-z_]+\.[a-z_]+)'/", $code, $found);
            array_push($actions, ...$found[1]);
            if (str_contains($code, 'AuditLogger')) {
                $auditors[] = basename($path, '.php');
            }
        }
    }
    // What is done to a workspace is of no project: the audit log only.
    $actions = array_values(array_unique(array_filter($actions, fn (string $action): bool => ! str_starts_with($action, 'project_workspace.'))));
    $known = array_keys(actTable());
    sort($actions);
    sort($known);
    sort($auditors);

    expect($actions)->toBe($known)->and($known)->toHaveCount(31)
        // LeaveProject: the audit entry of each task, whose activities are parts of the one of the project.
        ->and($auditors)->toBe(['AttachmentJournal', 'LeaveProject', 'ManageComments', 'ManageWorkspaces', 'ProjectJournal']);
})->group('arch');

it('writes the activity of every action, once, with who did it and without the long texts', function (string $action) {
    $w = actWorld();
    $before = now();

    $expected = actTable()[$action]($w);

    // The parts come by task.
    usort($expected, fn (array $a, array $b): int => [$a['part'], $a['task_id']] <=> [$b['part'], $b['task_id']]);
    expect(actRows())->toEqual($expected)
        ->and(array_column(array_filter($expected, fn (array $row): bool => ! $row['part']), 'action'))->toBe([$action]);
    $rows = Fx::db()->table('activities')->get();
    $batch = $rows->whereNull('batch_id')->sole()->id;
    foreach ($rows as $row) {
        expect([$row->tenant_id, $row->actor_id])->toBe([$w['tenant'], $w['caller']])
            ->and($row->batch_id)->toBeIn([null, $batch])
            ->and(strtotime($row->occurred_at))->toBeGreaterThanOrEqual($before->getTimestamp());
    }
    expect(str_contains(json_encode(actRows(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Nội dung'))->toBeFalse();
    // The audit log has the action as before.
    expect(Fx::db()->table('audit_logs')->where('action', $action)->count())->toBeGreaterThanOrEqual(1);
})->with(fn () => array_map(fn (string $action): array => [$action], array_combine(array_keys(actTable()), array_keys(actTable()))))->group('auth', 'db');

it('writes one activity for each project somebody leaves with the workspace, each with the tasks of that project', function () {
    $w = actWorld();

    actCall($w, 'DELETE', "project-workspaces/{$w['ws']}/members/{$w['mem']}");

    $rows = Fx::db()->table('activities')->get();
    $of = $rows->whereNull('batch_id')->pluck('id', 'project_id');
    expect($rows->whereNull('batch_id')->pluck('action')->unique()->all())->toBe(['project.member_removed'])
        ->and($of->keys()->sort()->values()->all())->toBe(collect([$w['p'], $w['q']])->sort()->values()->all())
        ->and($rows->whereNotNull('batch_id')->pluck('batch_id', 'task_id')->sortKeys()->all())->toBe(collect([$w['t1'] => $of[$w['p']], $w['t2'] => $of[$w['p']], $w['tq'] => $of[$w['q']]])->sortKeys()->all())
        ->and($rows->every(fn (object $row): bool => str_contains((string) $row->new_values, 'removed_from_workspace')))->toBeTrue();
})->group('auth', 'db');

it('writes nothing when nothing changed, nor for another place in the same column, nor for a workspace', function () {
    $w = actWorld();
    $last = Fx::task($w['tenant'], $w['p']);

    actCall($w, 'PATCH', "tasks/{$w['t1']}", ['title' => 'Task 1']);
    actCall($w, 'PATCH', "projects/{$w['p']}", ['name' => 'Project P']);
    actCall($w, 'POST', "tasks/{$w['t1']}/move", ['column_id' => $w['todo'], 'after_task_id' => $last, 'board_version' => 1]);
    actCall($w, 'PATCH', "project-workspaces/{$w['ws']}/members/{$w['mem']}", ['role' => 'OWNER']);

    expect(actRows())->toBe([]);
})->group('auth');

it('writes the tasks of a bulk action in one statement, however many', function () {
    $w = actWorld('ACTIVE');
    for ($i = 0; $i < 30; $i++) {
        Fx::task($w['tenant'], $w['p'], ['sprint_id' => $w['sprint']]);
    }
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        $inserts += preg_match('/^insert into "?activities/i', $query->sql);
    });

    actCall($w, 'POST', "projects/{$w['p']}/sprints/{$w['sprint']}/complete", ['target_sprint_id' => null]);

    expect($inserts)->toBe(2)->and(Fx::db()->table('activities')->whereNotNull('batch_id')->count())->toBe(31);
})->group('auth', 'perf');

it('goes on with the action when its activity cannot be written, and reports that without the values', function (string $refused) {
    $w = actWorld('ACTIVE');
    Exceptions::fake();

    actRefusing($refused, function () use ($w): void {
        actCall($w, 'PATCH', "tasks/{$w['t2']}", ['title' => 'SECRET-TITLE']);
        actCall($w, 'POST', "projects/{$w['p']}/sprints/{$w['sprint']}/complete", ['target_sprint_id' => null]);
        actCall($w, 'POST', "tasks/{$w['t1']}/comments", ['body' => 'Chào']);
    });

    // The actions and their audit entries are there.
    expect(Fx::db()->table('tasks')->where('id', $w['t2'])->value('title'))->toBe('SECRET-TITLE')
        ->and(Fx::db()->table('sprints')->where('id', $w['sprint'])->value('status'))->toBe('COMPLETED')
        ->and(Fx::db()->table('tasks')->where('id', $w['t1'])->value('sprint_id'))->toBeNull()
        ->and(Fx::db()->table('comments')->where('task_id', $w['t1'])->count())->toBe(1)
        ->and(Fx::db()->table('audit_logs')->whereIn('action', ['task.updated', 'sprint.completed', 'comment.created'])->count())->toBe(3);

    $lost = $refused === 'true' ? ['task.updated', 'sprint.completed', 'comment.created'] : ['sprint.completed'];
    // A bulk action is written whole or not at all.
    expect(array_column(actRows(), 'action'))->toEqualCanonicalizing(array_values(array_diff(['task.updated', 'sprint.completed', 'comment.created'], $lost)));
    Exceptions::assertReportedCount(count($lost));
    foreach ($lost as $action) {
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), "[{$action}] of project [{$w['p']}]")
            && str_contains($e->getMessage(), '23514') && $e->getPrevious() === null && ! str_contains((string) $e, 'SECRET-TITLE'));
    }
})->with(['every activity' => 'true', 'only the parts of a bulk action' => 'batch_id is not null'])->group('auth', 'db');

it('leaves no activity of an action that is rolled back', function () {
    $w = actWorld();
    $seen = 0;
    Event::listen(ProjectActivityRecorded::class, function () use (&$seen): never {
        $seen++;
        throw new RuntimeException('Something later in the transaction fails.');
    });

    Http::send('PATCH', "/api/v1/tasks/{$w['t1']}", ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $w['tenant']], ['title' => 'Khác'])->assertServerError();

    expect($seen)->toBe(1)->and(actRows())->toBe([])
        ->and(Fx::db()->table('tasks')->where('id', $w['t1'])->value('title'))->toBe('Task 1');
})->group('auth', 'db');

it('names nobody when it was not a person', function () {
    $w = actWorld();

    TenantRun::as($w['tenant'], fn () => event(new ProjectActivityRecorded('project.updated', $w['p'], 'project', $w['p'], null)));

    expect(Fx::db()->table('activities')->sole()->actor_id)->toBeNull()
        ->and(actRows())->toBe([actRow($w['p'], 'project.updated', $w['p'], null, null)]);
})->group('db');
