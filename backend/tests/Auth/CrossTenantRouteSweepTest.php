<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P1-16 (step 16.1): route sweep. Every route of the API that takes a resource in its address is called, by the
// owner of one workspace, with the id of a resource of another workspace. Each must answer 404 (not 403: the answer
// must not even confirm that the id exists) and must change nothing there. The sweep lists the routes from the router,
// so a new route with a resource parameter fails here until it is given a case.

/** Tables holding a workspace's data that these routes can touch. */
const SWEEP_TABLES = ['roles', 'role_permissions', 'user_roles', 'tenant_users', 'personal_access_tokens', 'departments', 'positions', 'employees', 'teams', 'team_members', 'invitations', 'invitation_roles', 'import_jobs', 'workspaces', 'workspace_members', 'projects', 'project_members', 'project_columns', 'sprints', 'tasks', 'sprint_task_events', 'project_labels', 'task_labels', 'comments', 'comment_mentions', 'activities', 'attachments', 'realtime_channel_keys', 'notifications', 'notification_preferences'];

/**
 * Two workspaces: the caller owns the first, and the second has one of everything a route can name.
 *
 * @return array{caller: User, tenant: string, other: string, ids: array<string, string>}
 */
function sweepWorld(): array
{
    $tenant = Fx::tenant();
    $caller = ScopeFixtures::person($tenant, null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $caller->id)->update(['is_owner' => true]);

    $other = Fx::tenant();
    $member = ScopeFixtures::person($other, null, []);
    $role = Fx::role($other, 'sweep-role');
    Fx::db()->table('user_roles')->insert(['tenant_id' => $other, 'user_id' => $member->id, 'role_id' => $role]);
    $otherDepartment = Fx::department($other, 'SWEEP-T');
    $otherEmployee = Fx::employee($other, 'SWEEP');
    $otherTeam = Fx::team($other, $otherDepartment, 'Sweep team');
    $otherInvitation = Fx::invitation($other, Fx::membership($other, Fx::user(), 'INVITED'), 'sweep@example.test');
    Fx::teamMember($other, $otherTeam, $otherEmployee);
    $otherWorkspace = Fx::workspace($other, 'SWEEP');
    $otherTenantUser = (string) Fx::db()->table('tenant_users')->where('tenant_id', $other)->where('user_id', $member->id)->value('id');
    Fx::workspaceMember($other, $otherWorkspace, $otherTenantUser, 'OWNER');
    $otherProject = Fx::project($other, $otherWorkspace, 'SWEEP', 'ACTIVE');
    Fx::projectMember($other, $otherProject, $otherTenantUser, 'MANAGER');
    $otherSprint = Fx::sprint($other, $otherProject);
    $otherTask = Fx::task($other, $otherProject, ['created_by' => (string) $member->id, 'sprint_id' => $otherSprint]);
    Fx::sprintTaskEvent($other, $otherProject, $otherSprint, $otherTask);
    $otherLabel = Fx::projectLabel($other, $otherProject, 'sweep');
    Fx::taskLabel($other, $otherProject, $otherTask, $otherLabel);
    $otherComment = Fx::comment($other, $otherProject, ['task_id' => $otherTask, 'created_by' => (string) $member->id]);
    Fx::commentMention($other, $otherComment, $otherTenantUser);
    Fx::channelKey($other);
    $otherAttachment = Fx::attachment($other, $otherProject, ['task_id' => $otherTask]);
    $device = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $member->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    $otherNotification = Fx::notification($other, $otherTenantUser, $otherProject, ['task_id' => $otherTask]);
    Fx::notificationPreference($other, $otherTenantUser);

    return [
        'caller' => $caller,
        'tenant' => $tenant,
        'other' => $other,
        'ids' => [
            'role' => $role,
            'department' => Fx::department($other, 'SWEEP'),
            'position' => Fx::position($other, 'SWEEP'),
            'employee' => $otherEmployee,
            'team' => $otherTeam,
            'invitation' => $otherInvitation,
            'import' => Fx::importJob($other, 'SUCCEEDED'),
            'user' => (string) $member->id,
            'integration-token' => Fx::integrationToken($other),
            'device-token' => explode('|', $device)[0],
            'workspace' => $otherWorkspace,
            'project' => $otherProject,
            'task' => $otherTask,
            'label' => $otherLabel,
            'column' => Fx::projectColumn($other, $otherProject, 'Sweep'),
            'sprint' => $otherSprint,
            'comment' => $otherComment,
            'attachment' => $otherAttachment,
            'notification' => $otherNotification,
        ],
    ];
}

/**
 * Every key that sweepCases() reads from the ids, with a placeholder for a value: the one list that tells the cases
 * and the dataset of the sweep which resources there are, so a new resource cannot be added to one and missed in the other.
 *
 * @return array<string, string>
 */
function sweepPlaceholderIds(): array
{
    return array_fill_keys(['role', 'department', 'position', 'employee', 'team', 'invitation', 'import', 'user', 'integration-token', 'device-token', 'workspace', 'project', 'task', 'label', 'column', 'sprint', 'comment', 'attachment', 'notification'], 'x');
}

/**
 * The cases, keyed by "METHOD uri" exactly as the router lists it (HEAD left out): the address with the ids of the
 * other workspace filled in, and a request body that would be valid if the resource were the caller's own.
 *
 * @param  array<string, string>  $ids
 * @return array<string, array{0: string, 1: array<string, mixed>}>
 */
function sweepCases(array $ids): array
{
    return [
        'GET api/v1/roles/{role}' => ["/api/v1/roles/{$ids['role']}", []],
        'PATCH api/v1/roles/{role}' => ["/api/v1/roles/{$ids['role']}", ['name' => 'Renamed']],
        'DELETE api/v1/roles/{role}' => ["/api/v1/roles/{$ids['role']}", []],
        'PUT api/v1/roles/{role}/permissions' => ["/api/v1/roles/{$ids['role']}/permissions", ['permissions' => []]],
        'PATCH api/v1/departments/{department}' => ["/api/v1/departments/{$ids['department']}", ['name' => 'Renamed']],
        'DELETE api/v1/departments/{department}' => ["/api/v1/departments/{$ids['department']}", []],
        'POST api/v1/departments/{department}/move' => ["/api/v1/departments/{$ids['department']}/move", ['parent_id' => null]],
        'PATCH api/v1/positions/{position}' => ["/api/v1/positions/{$ids['position']}", ['name' => 'Renamed']],
        'DELETE api/v1/positions/{position}' => ["/api/v1/positions/{$ids['position']}", []],
        'POST api/v1/invitations/{invitation}/resend' => ["/api/v1/invitations/{$ids['invitation']}/resend", []],
        'DELETE api/v1/invitations/{invitation}' => ["/api/v1/invitations/{$ids['invitation']}", []],
        'PATCH api/v1/teams/{team}' => ["/api/v1/teams/{$ids['team']}", ['name' => 'Renamed']],
        'DELETE api/v1/teams/{team}' => ["/api/v1/teams/{$ids['team']}", []],
        'GET api/v1/teams/{team}/members' => ["/api/v1/teams/{$ids['team']}/members", []],
        'POST api/v1/teams/{team}/members' => ["/api/v1/teams/{$ids['team']}/members", ['employee_id' => $ids['employee']]],
        'DELETE api/v1/teams/{team}/members/{employee}' => ["/api/v1/teams/{$ids['team']}/members/{$ids['employee']}", []],
        'GET api/v1/employees/imports/{import}' => ["/api/v1/employees/imports/{$ids['import']}", []],
        'GET api/v1/employees/{employee}' => ["/api/v1/employees/{$ids['employee']}", []],
        'PATCH api/v1/employees/{employee}' => ["/api/v1/employees/{$ids['employee']}", ['full_name' => 'Renamed']],
        'DELETE api/v1/employees/{employee}' => ["/api/v1/employees/{$ids['employee']}", []],
        'POST api/v1/employees/{employee}/status' => ["/api/v1/employees/{$ids['employee']}/status", ['status' => 'LEAVE']],
        'GET api/v1/members/{user}/roles' => ["/api/v1/members/{$ids['user']}/roles", []],
        'PUT api/v1/members/{user}/roles' => ["/api/v1/members/{$ids['user']}/roles", ['roles' => []]],
        'PUT api/v1/members/{user}/employee' => ["/api/v1/members/{$ids['user']}/employee", ['employee_id' => $ids['employee']]],
        'DELETE api/v1/members/{user}/employee' => ["/api/v1/members/{$ids['user']}/employee", []],
        'POST api/v1/members/{user}/suspend' => ["/api/v1/members/{$ids['user']}/suspend", []],
        'POST api/v1/members/{user}/reactivate' => ["/api/v1/members/{$ids['user']}/reactivate", []],
        'DELETE api/v1/integration-tokens/{token}' => ["/api/v1/integration-tokens/{$ids['integration-token']}", []],
        'DELETE api/v1/auth/tokens/{token}' => ["/api/v1/auth/tokens/{$ids['device-token']}", []],
        'GET api/v1/project-workspaces/{workspace}' => ["/api/v1/project-workspaces/{$ids['workspace']}", []],
        'PATCH api/v1/project-workspaces/{workspace}' => ["/api/v1/project-workspaces/{$ids['workspace']}", ['name' => 'Renamed']],
        'DELETE api/v1/project-workspaces/{workspace}' => ["/api/v1/project-workspaces/{$ids['workspace']}", []],
        'GET api/v1/project-workspaces/{workspace}/members' => ["/api/v1/project-workspaces/{$ids['workspace']}/members", []],
        'GET api/v1/project-workspaces/{workspace}/member-candidates' => ["/api/v1/project-workspaces/{$ids['workspace']}/member-candidates", []],
        'POST api/v1/project-workspaces/{workspace}/members' => ["/api/v1/project-workspaces/{$ids['workspace']}/members", ['user_id' => $ids['user'], 'role' => 'MEMBER']],
        'PATCH api/v1/project-workspaces/{workspace}/members/{user}' => ["/api/v1/project-workspaces/{$ids['workspace']}/members/{$ids['user']}", ['role' => 'VIEWER']],
        'DELETE api/v1/project-workspaces/{workspace}/members/{user}' => ["/api/v1/project-workspaces/{$ids['workspace']}/members/{$ids['user']}", []],
        'GET api/v1/projects/{project}' => ["/api/v1/projects/{$ids['project']}", []],
        'PATCH api/v1/projects/{project}' => ["/api/v1/projects/{$ids['project']}", ['name' => 'Renamed']],
        'DELETE api/v1/projects/{project}' => ["/api/v1/projects/{$ids['project']}", []],
        'POST api/v1/projects/{project}/status' => ["/api/v1/projects/{$ids['project']}/status", ['status' => 'ON_HOLD']],
        'POST api/v1/projects/{project}/archive' => ["/api/v1/projects/{$ids['project']}/archive", []],
        'POST api/v1/projects/{project}/restore' => ["/api/v1/projects/{$ids['project']}/restore", []],
        'GET api/v1/projects/{project}/members' => ["/api/v1/projects/{$ids['project']}/members", []],
        'GET api/v1/projects/{project}/member-candidates' => ["/api/v1/projects/{$ids['project']}/member-candidates", []],
        'POST api/v1/projects/{project}/members' => ["/api/v1/projects/{$ids['project']}/members", ['user_id' => $ids['user'], 'role' => 'MEMBER']],
        'PATCH api/v1/projects/{project}/members/{user}' => ["/api/v1/projects/{$ids['project']}/members/{$ids['user']}", ['role' => 'VIEWER']],
        'DELETE api/v1/projects/{project}/members/{user}' => ["/api/v1/projects/{$ids['project']}/members/{$ids['user']}", []],
        'GET api/v1/projects/{project}/labels' => ["/api/v1/projects/{$ids['project']}/labels", []],
        'POST api/v1/projects/{project}/labels' => ["/api/v1/projects/{$ids['project']}/labels", ['name' => 'New', 'color' => '#000000']],
        'PATCH api/v1/projects/{project}/labels/{label}' => ["/api/v1/projects/{$ids['project']}/labels/{$ids['label']}", ['name' => 'Renamed']],
        'DELETE api/v1/projects/{project}/labels/{label}' => ["/api/v1/projects/{$ids['project']}/labels/{$ids['label']}", []],
        'GET api/v1/projects/{project}/board' => ["/api/v1/projects/{$ids['project']}/board", []],
        'GET api/v1/projects/{project}/columns' => ["/api/v1/projects/{$ids['project']}/columns", []],
        'POST api/v1/projects/{project}/columns' => ["/api/v1/projects/{$ids['project']}/columns", ['name' => 'New', 'status' => 'TODO']],
        'PUT api/v1/projects/{project}/columns/order' => ["/api/v1/projects/{$ids['project']}/columns/order", ['column_ids' => ['0198a1c2-0000-7000-8000-0000000000fe']]],
        'PATCH api/v1/projects/{project}/columns/{column}' => ["/api/v1/projects/{$ids['project']}/columns/{$ids['column']}", ['name' => 'Renamed']],
        'DELETE api/v1/projects/{project}/columns/{column}' => ["/api/v1/projects/{$ids['project']}/columns/{$ids['column']}", []],
        'GET api/v1/projects/{project}/sprints' => ["/api/v1/projects/{$ids['project']}/sprints", []],
        'POST api/v1/projects/{project}/sprints' => ["/api/v1/projects/{$ids['project']}/sprints", ['name' => 'New', 'start_date' => '2099-01-01', 'end_date' => '2099-01-14']],
        'GET api/v1/projects/{project}/sprints/{sprint}' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}", []],
        'PATCH api/v1/projects/{project}/sprints/{sprint}' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}", ['name' => 'Renamed']],
        'DELETE api/v1/projects/{project}/sprints/{sprint}' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}", []],
        'GET api/v1/projects/{project}/sprints/{sprint}/burndown' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}/burndown", []],
        'POST api/v1/projects/{project}/sprints/{sprint}/start' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}/start", []],
        'POST api/v1/projects/{project}/sprints/{sprint}/complete' => ["/api/v1/projects/{$ids['project']}/sprints/{$ids['sprint']}/complete", ['target_sprint_id' => null]],
        'GET api/v1/tasks/{task}' => ["/api/v1/tasks/{$ids['task']}", []],
        'PATCH api/v1/tasks/{task}' => ["/api/v1/tasks/{$ids['task']}", ['title' => 'Renamed']],
        'DELETE api/v1/tasks/{task}' => ["/api/v1/tasks/{$ids['task']}", []],
        'POST api/v1/tasks/{task}/status' => ["/api/v1/tasks/{$ids['task']}/status", ['status' => 'DONE']],
        'POST api/v1/tasks/{task}/move' => ["/api/v1/tasks/{$ids['task']}/move", ['column_id' => '0198a1c2-0000-7000-8000-0000000000fe', 'after_task_id' => null, 'board_version' => 1]],
        'GET api/v1/tasks/{task}/comments' => ["/api/v1/tasks/{$ids['task']}/comments", []],
        'POST api/v1/tasks/{task}/comments' => ["/api/v1/tasks/{$ids['task']}/comments", ['body' => 'New']],
        'GET api/v1/projects/{project}/comments' => ["/api/v1/projects/{$ids['project']}/comments", []],
        'POST api/v1/projects/{project}/comments' => ["/api/v1/projects/{$ids['project']}/comments", ['body' => 'New']],
        'PATCH api/v1/comments/{comment}' => ["/api/v1/comments/{$ids['comment']}", ['body' => 'Changed']],
        'DELETE api/v1/comments/{comment}' => ["/api/v1/comments/{$ids['comment']}", []],
        'GET api/v1/tasks/{task}/attachments' => ["/api/v1/tasks/{$ids['task']}/attachments", []],
        'POST api/v1/tasks/{task}/attachments' => ["/api/v1/tasks/{$ids['task']}/attachments", ['file' => UploadedFile::fake()->createWithContent('new.txt', 'new')]],
        'GET api/v1/projects/{project}/attachments' => ["/api/v1/projects/{$ids['project']}/attachments", []],
        'POST api/v1/projects/{project}/attachments' => ["/api/v1/projects/{$ids['project']}/attachments", ['file' => UploadedFile::fake()->createWithContent('new.txt', 'new')]],
        'GET api/v1/comments/{comment}/attachments' => ["/api/v1/comments/{$ids['comment']}/attachments", []],
        'POST api/v1/comments/{comment}/attachments' => ["/api/v1/comments/{$ids['comment']}/attachments", ['file' => UploadedFile::fake()->createWithContent('new.txt', 'new')]],
        'GET api/v1/attachments/{attachment}/link' => ["/api/v1/attachments/{$ids['attachment']}/link", []],
        // Signed for the caller in the test below, or the signature would be refused before the file is looked for.
        'GET api/v1/attachments/{attachment}/download' => ["/api/v1/attachments/{$ids['attachment']}/download", []],
        'DELETE api/v1/attachments/{attachment}' => ["/api/v1/attachments/{$ids['attachment']}", []],
        'GET api/v1/tasks/{task}/activities' => ["/api/v1/tasks/{$ids['task']}/activities", []],
        'GET api/v1/projects/{project}/activities' => ["/api/v1/projects/{$ids['project']}/activities", []],
        'POST api/v1/notifications/{notification}/read' => ["/api/v1/notifications/{$ids['notification']}/read", []],
    ];
}

/**
 * The routes of the API whose address names a resource, as "METHOD uri".
 *
 * @return list<string>
 */
function sweepRoutes(): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || ! str_contains($route->uri(), '{')) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                $found[] = $method.' '.$route->uri();
            }
        }
    }
    sort($found);

    return $found;
}

/** @return array<string, string> a snapshot of the other workspace's rows, per table */
function sweepSnapshot(string $tenant): array
{
    $rows = [];
    foreach (SWEEP_TABLES as $table) {
        // Not every table has an id (the link tables do), so the rows are sorted here rather than in the query.
        $rows[$table] = Fx::db()->table($table)->where('tenant_id', $tenant)->get()->map(fn ($row) => json_encode($row))->sort()->values()->toJson();
    }

    return $rows;
}

it('has a case for every route that names a resource, and no case for a route that is gone', function () {
    $cases = array_keys(sweepCases(sweepPlaceholderIds()));
    sort($cases);

    // Routes an operator reaches by platform role only are checked by their own tests (PlatformAdminTest).
    expect(sweepRoutes())->toBe($cases);
})->group('sec', 'tenant');

it('answers 404 to a resource of another workspace and changes nothing there', function (string $key) {
    $world = sweepWorld();
    [$method, $uri] = explode(' ', $key, 2);
    [$address, $body] = sweepCases($world['ids'])[$key];
    $before = sweepSnapshot($world['other']);
    if (str_ends_with($uri, '/download')) {
        $address = URL::temporarySignedRoute('attachments.download', now()->addMinute(), [
            'attachment' => $world['ids']['attachment'], 'tenant' => $world['tenant'], 'user' => $world['caller']->id,
        ], absolute: false);
    }

    $response = Http::send($method, $address, [
        'Authorization' => 'Bearer '.ScopeFixtures::token($world['caller']),
        'X-Tenant-ID' => $world['tenant'],
    ], $body);

    $response->assertNotFound();
    expect(json_encode($response->json()))->not->toContain('sweep-role');
    expect(sweepSnapshot($world['other']))->toBe($before);
})->with(array_keys(sweepCases(sweepPlaceholderIds())))->group('sec', 'tenant');
