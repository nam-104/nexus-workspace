<?php

use App\Shared\MultiTenancy\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-04: the seeder works when run outside any transaction (db:seed), which is where a session-level
// tenant setting would silently vanish and row-level security would reject the inserts.

it('seeds tenants with their tree, employees and roles, running outside a transaction', function () {
    expect(DB::connection('pgsql')->transactionLevel())->toBe(0);
    Storage::fake(config('filesystems.default'));

    expect(Artisan::call('db:seed', ['--class' => DemoDataSeeder::class, '--force' => true]))->toBe(0);

    $db = Fx::db();
    $tenants = $db->table('tenants')->pluck('id');

    expect($tenants)->toHaveCount(3);

    foreach ($tenants as $tenant) {
        expect($db->table('departments')->where('tenant_id', $tenant)->count())->toBe(5, 'departments')
            ->and($db->table('departments')->where('tenant_id', $tenant)->whereNull('parent_id')->count())->toBe(1, 'one root')
            ->and($db->table('employees')->where('tenant_id', $tenant)->count())->toBe(15, 'employees')
            ->and($db->table('roles')->where('tenant_id', $tenant)->count())->toBe(3, 'roles')
            ->and($db->table('tenant_users')->where('tenant_id', $tenant)->where('is_owner', true)->count())->toBe(1, 'owner')
            ->and($db->table('workspaces')->where('tenant_id', $tenant)->count())->toBe(2, 'project workspaces')
            ->and($db->table('workspace_members')->where('tenant_id', $tenant)->count())->toBe(4, 'workspace members')
            ->and($db->table('workspace_members')->where('tenant_id', $tenant)->where('role', 'OWNER')->count())->toBe(2, 'an owner in each')
            ->and($db->table('projects')->where('tenant_id', $tenant)->orderBy('code')->pluck('status')->all())->toBe(['ACTIVE', 'ARCHIVED'], 'projects')
            ->and($db->table('project_members')->where('tenant_id', $tenant)->count())->toBe(3, 'project members')
            // A member of a project is a member of its workspace.
            ->and($db->table('project_members as pm')->join('projects as p', 'p.id', '=', 'pm.project_id')
                ->leftJoin('workspace_members as wm', fn ($j) => $j->on('wm.workspace_id', '=', 'p.workspace_id')->on('wm.tenant_user_id', '=', 'pm.tenant_user_id'))
                ->where('pm.tenant_id', $tenant)->whereNull('wm.tenant_user_id')->count())->toBe(0, 'project members outside the workspace')
            ->and($db->table('tasks')->where('tenant_id', $tenant)->orderBy('code')->pluck('code')->all())->toBe(['APP-1', 'APP-2', 'APP-3', 'APP-4', 'WEB-1'], 'tasks')
            ->and($db->table('tasks')->where('tenant_id', $tenant)->whereNotNull('parent_task_id')->count())->toBe(1, 'subtasks')
            ->and($db->table('project_labels')->where('tenant_id', $tenant)->count())->toBe(2, 'labels')
            ->and($db->table('task_labels')->where('tenant_id', $tenant)->count())->toBe(2, 'labels on tasks')
            ->and($db->table('sprints')->where('tenant_id', $tenant)->orderBy('start_date')->pluck('status')->all())->toBe(['ACTIVE', 'PLANNED'], 'sprints')
            // The burndown of the running sprint: three tasks, one of them done since.
            ->and($db->table('tasks as t')->join('sprints as s', 's.id', '=', 't.sprint_id')->where('t.tenant_id', $tenant)->where('s.status', 'ACTIVE')->orderBy('t.code')->pluck('t.status', 't.code')->all())->toBe(['APP-1' => 'IN_PROGRESS', 'APP-2' => 'DONE', 'APP-3' => 'IN_REVIEW'], 'tasks in the sprint')
            ->and((array) $db->table('sprint_task_events')->where('tenant_id', $tenant)->selectRaw('count(*) as events, sum(total_delta) as total, sum(remaining_delta) as remaining')->first())->toEqual(['events' => 4, 'total' => 3, 'remaining' => 2], 'events of the sprint')
            // Who is given a task is a manager or a member of its project.
            ->and($db->table('tasks as t')->leftJoin('project_members as pm', fn ($j) => $j->on('pm.project_id', '=', 't.project_id')->on('pm.tenant_user_id', '=', 't.assignee_tenant_user_id')->where('pm.role', '!=', 'VIEWER'))
                ->where('t.tenant_id', $tenant)->whereNotNull('t.assignee_tenant_user_id')->whereNull('pm.tenant_user_id')->count())->toBe(0, 'assignees outside the project')
            // A question on a task, its answer, and a comment on the project; the first two name somebody of the project.
            ->and((array) $db->table('comments')->where('tenant_id', $tenant)->selectRaw('count(*) as comments, count(task_id) as on_task, count(parent_comment_id) as replies, count(created_by) as written')->first())->toEqual(['comments' => 3, 'on_task' => 2, 'replies' => 1, 'written' => 3], 'comments')
            ->and($db->table('comment_mentions as cm')->join('comments as c', 'c.id', '=', 'cm.comment_id')->join('project_members as pm', fn ($j) => $j->on('pm.project_id', '=', 'c.project_id')->on('pm.tenant_user_id', '=', 'cm.tenant_user_id'))
                ->where('cm.tenant_id', $tenant)->count())->toBe(2, 'people mentioned, all in the project')
            // What the use cases did, each by a person of the project; the rows the factories made leave none.
            ->and($db->table('activities')->where('tenant_id', $tenant)->orderBy('occurred_at')->pluck('action')->all())
            ->toBe(['sprint.started', 'task.status_changed', 'task.updated', 'comment.created', 'comment.created', 'comment.created', 'attachment.created'], 'activities')
            ->and($db->table('activities as a')->join('tenant_users as tu', fn ($j) => $j->on('tu.tenant_id', '=', 'a.tenant_id')->on('tu.user_id', '=', 'a.actor_id'))
                ->join('project_members as pm', fn ($j) => $j->on('pm.project_id', '=', 'a.project_id')->on('pm.tenant_user_id', '=', 'tu.id'))
                ->where('a.tenant_id', $tenant)->count())->toBe(7, 'activities done by a person of the project')
            ->and($db->table('attachments')->where('tenant_id', $tenant)->pluck('original_name')->all())->toBe(['ghi-chu-passkey.txt'], 'the attached file')
            ->and(Storage::disk()->allFiles("tenants/{$tenant}/attachments"))->toHaveCount(1, 'its content');
    }
})->group('db', 'tenant');

it('leaves no tenant context behind after seeding', function () {
    Artisan::call('db:seed', ['--class' => DemoDataSeeder::class, '--force' => true]);

    expect(app(TenantContext::class)->current())->toBeNull()
        ->and(app()->bound(TenantContext::CONTAINER_KEY))->toBeFalse();

    // The application connection sees no tenant rows now: the database setting did not outlive the transactions.
    expect(DB::connection('pgsql')->table('departments')->count())->toBe(0);
})->group('db', 'tenant', 'sec');

it('keeps the tenants apart while seeding', function () {
    Artisan::call('db:seed', ['--class' => DemoDataSeeder::class, '--force' => true]);

    $tenants = Fx::db()->table('tenants')->pluck('id');
    $departments = Fx::db()->table('departments')->count();

    foreach ($tenants as $tenant) {
        $visible = app(TenantContext::class)->run($tenant, fn () => DB::connection('pgsql')->table('departments')->count());

        expect($visible)->toBe(5);
    }

    expect($departments)->toBe(5 * $tenants->count());
})->group('db', 'tenant', 'rls');

it('seeds nothing in production', function () {
    app()->instance('env', 'production');

    try {
        (new DatabaseSeeder)->run();
    } finally {
        app()->instance('env', 'testing');
    }

    expect(Fx::db()->table('tenants')->count())->toBe(0);
})->group('db');
