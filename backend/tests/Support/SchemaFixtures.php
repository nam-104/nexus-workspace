<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds rows through the BYPASSRLS connection, so row-level security does not hide or block the set-up,
 * and gives the helpers used by the schema tests.
 */
final class SchemaFixtures
{
    public static function db(): ConnectionInterface
    {
        return DB::connection('pgsql_admin');
    }

    public static function tenant(string $status = 'ACTIVE'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('tenants')->insert(['id' => $id, 'name' => 'Tenant '.Str::random(5), 'slug' => 't-'.Str::lower(Str::random(10)), 'status' => $status]);

        return $id;
    }

    public static function user(string $status = 'ACTIVE'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('users')->insert(['id' => $id, 'email' => Str::lower(Str::random(10)).'@example.test', 'password_hash' => 'x', 'full_name' => 'User', 'status' => $status, 'password_set_at' => now()]);

        return $id;
    }

    public static function department(string $tenantId, string $code = 'ENG', ?string $parentId = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('departments')->insert(['id' => $id, 'tenant_id' => $tenantId, 'parent_id' => $parentId, 'name' => 'Dept '.$code, 'code' => $code]);

        return $id;
    }

    public static function position(string $tenantId, string $code = 'DEV', int $level = 1): string
    {
        $id = (string) Str::uuid();
        self::db()->table('positions')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => 'Position '.$code, 'code' => $code, 'level' => $level]);

        return $id;
    }

    /** The key of the realtime channels of the tenant; it has one at most. */
    public static function channelKey(string $tenantId): string
    {
        $key = (string) Str::uuid();
        self::db()->table('realtime_channel_keys')->insert(['tenant_id' => $tenantId, 'channel_key' => $key]);

        return $key;
    }

    /** @param array<string, mixed> $columns task_id, comment_id and due_date as the type needs them */
    public static function notification(string $tenantId, string $tenantUserId, string $projectId, array $columns = []): string
    {
        $id = (string) Str::uuid();
        self::db()->table('notifications')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'tenant_user_id' => $tenantUserId, 'project_id' => $projectId, 'type' => 'task_assigned',
            'in_app' => true, 'by_email' => true, ...$columns,
        ]);

        return $id;
    }

    public static function notificationPreference(string $tenantId, string $tenantUserId, string $type = 'task_assigned', bool $inApp = true, bool $byEmail = false): void
    {
        self::db()->table('notification_preferences')->insert(['tenant_id' => $tenantId, 'tenant_user_id' => $tenantUserId, 'type' => $type, 'in_app' => $inApp, 'by_email' => $byEmail]);
    }

    public static function team(string $tenantId, string $departmentId, string $name = 'Alpha'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('teams')->insert(['id' => $id, 'tenant_id' => $tenantId, 'department_id' => $departmentId, 'name' => $name]);

        return $id;
    }

    public static function teamMember(string $tenantId, string $teamId, string $employeeId): void
    {
        self::db()->table('team_members')->insert(['tenant_id' => $tenantId, 'team_id' => $teamId, 'employee_id' => $employeeId]);
    }

    public static function workspace(string $tenantId, string $code = 'WS-1', ?string $createdBy = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('workspaces')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => $code, 'name' => 'Workspace '.$code, 'created_by' => $createdBy]);

        return $id;
    }

    public static function workspaceMember(string $tenantId, string $workspaceId, string $tenantUserId, string $role = 'MEMBER'): void
    {
        self::db()->table('workspace_members')->insert(['tenant_id' => $tenantId, 'workspace_id' => $workspaceId, 'tenant_user_id' => $tenantUserId, 'role' => $role]);
    }

    /** A project of the workspace, with the default columns of its board; archived ones need $statusBeforeArchive (chk_projects_status_before_archive). */
    public static function project(string $tenantId, string $workspaceId, string $code = 'PRJ-1', string $status = 'PLANNED', ?string $statusBeforeArchive = null, ?string $createdBy = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('projects')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'workspace_id' => $workspaceId, 'code' => $code, 'name' => 'Project '.$code,
            'status' => $status, 'status_before_archive' => $statusBeforeArchive, 'created_by' => $createdBy,
        ]);
        foreach (['TODO' => 'Cần làm', 'IN_PROGRESS' => 'Đang làm', 'IN_REVIEW' => 'Đang duyệt', 'DONE' => 'Hoàn thành', 'CANCELLED' => 'Đã huỷ'] as $columnStatus => $name) {
            self::projectColumn($tenantId, $id, $name, $columnStatus);
        }

        return $id;
    }

    /** A column of the board of the project, after the ones it has. */
    public static function projectColumn(string $tenantId, string $projectId, string $name, string $status = 'TODO'): string
    {
        $id = (string) Str::uuid();
        $position = (int) self::db()->table('project_columns')->where('project_id', $projectId)->max('position') + 1;
        self::db()->table('project_columns')->insert(['id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'name' => $name, 'status' => $status, 'position' => $position]);

        return $id;
    }

    /** The first column of the status on the board of the project, null when there is none. */
    public static function columnOf(string $projectId, string $status): ?string
    {
        return self::db()->table('project_columns')->where('project_id', $projectId)->where('status', $status)->orderBy('position')->value('id');
    }

    public static function projectMember(string $tenantId, string $projectId, string $tenantUserId, string $role = 'MEMBER'): void
    {
        self::db()->table('project_members')->insert(['tenant_id' => $tenantId, 'project_id' => $projectId, 'tenant_user_id' => $tenantUserId, 'role' => $role]);
    }

    /**
     * A task of the project, numbered after the highest number of the project (the fixture does not touch
     * projects.next_task_number, which the API keeps); code is "<project code>-<number>". The card goes to the end of the
     * first column of its status, or of TODO when the status has none (so a wrong status fails for the status).
     *
     * @param  array<string, mixed>  $columns  status, priority, parent_task_id, assignee_tenant_user_id, created_by, ...
     */
    public static function task(string $tenantId, string $projectId, array $columns = []): string
    {
        $id = (string) Str::uuid();
        $number = $columns['number'] ?? ((int) self::db()->table('tasks')->where('tenant_id', $tenantId)->where('project_id', $projectId)->max('number')) + 1;
        $code = self::db()->table('projects')->where('id', $projectId)->value('code');
        $column = $columns['column_id'] ?? self::columnOf($projectId, $columns['status'] ?? 'TODO') ?? self::columnOf($projectId, 'TODO');
        self::db()->table('tasks')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'number' => $number,
            'code' => ($code ?? 'X').'-'.$number, 'title' => 'Task '.$number, 'column_id' => $column,
            'position' => (int) self::db()->table('tasks')->where('column_id', $column)->max('position') + 1024, ...$columns,
        ]);

        return $id;
    }

    /** A sprint of the project; without days given, two weeks after the last sprint of the project. */
    public static function sprint(string $tenantId, string $projectId, ?string $start = null, ?string $end = null, string $status = 'PLANNED'): string
    {
        $id = (string) Str::uuid();
        $last = self::db()->table('sprints')->where('project_id', $projectId)->max('end_date') ?? '2026-12-31';
        $start ??= Carbon::parse($last)->addDay()->toDateString();
        self::db()->table('sprints')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'name' => 'Sprint '.$start,
            'start_date' => $start, 'end_date' => $end ?? Carbon::parse($start)->addDays(13)->toDateString(), 'status' => $status,
            'started_at' => $status === 'PLANNED' ? null : now(), 'completed_at' => $status === 'COMPLETED' ? now() : null,
        ]);

        return $id;
    }

    /** What happened to a task in a sprint: by default, it came in and is still to do. */
    public static function sprintTaskEvent(string $tenantId, string $projectId, string $sprintId, string $taskId, int $total = 1, int $remaining = 1): void
    {
        self::db()->table('sprint_task_events')->insert([
            'tenant_id' => $tenantId, 'project_id' => $projectId, 'sprint_id' => $sprintId, 'task_id' => $taskId,
            'total_delta' => $total, 'remaining_delta' => $remaining,
        ]);
    }

    /** @param array<string, mixed> $columns task_id to put it on a task; by default it is on the project itself */
    public static function comment(string $tenantId, string $projectId, array $columns = []): string
    {
        $id = (string) Str::uuid();
        self::db()->table('comments')->insert(['id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'body' => 'A comment', ...$columns]);

        return $id;
    }

    public static function commentMention(string $tenantId, string $commentId, string $tenantUserId): void
    {
        self::db()->table('comment_mentions')->insert(['tenant_id' => $tenantId, 'comment_id' => $commentId, 'tenant_user_id' => $tenantUserId]);
    }

    /** @param array<string, mixed> $columns task_id to put it on a task; by default it is about the project itself */
    public static function activity(string $tenantId, string $projectId, array $columns = []): string
    {
        $id = (string) Str::uuid();
        self::db()->table('activities')->insert(['id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'action' => 'project.updated', 'subject_type' => 'project', 'subject_id' => $projectId, ...$columns]);

        return $id;
    }

    /** @param array<string, mixed> $columns task_id and comment_id to put it on a task or a comment; by default on the project */
    public static function attachment(string $tenantId, string $projectId, array $columns = []): string
    {
        $id = (string) Str::uuid();
        self::db()->table('attachments')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'original_name' => 'file.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 1, 'storage_path' => 'attachments/'.$id, ...$columns,
        ]);

        return $id;
    }

    public static function projectLabel(string $tenantId, string $projectId, string $name = 'bug', string $color = '#D93F0B'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('project_labels')->insert(['id' => $id, 'tenant_id' => $tenantId, 'project_id' => $projectId, 'name' => $name, 'color' => $color]);

        return $id;
    }

    public static function taskLabel(string $tenantId, string $projectId, string $taskId, string $labelId): void
    {
        self::db()->table('task_labels')->insert(['tenant_id' => $tenantId, 'project_id' => $projectId, 'task_id' => $taskId, 'label_id' => $labelId]);
    }

    public static function employee(string $tenantId, string $code = 'E-1', ?string $departmentId = null, ?string $positionId = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('employees')->insert(['id' => $id, 'tenant_id' => $tenantId, 'department_id' => $departmentId, 'position_id' => $positionId, 'employee_code' => $code, 'full_name' => 'Emp '.$code, 'email' => Str::lower(Str::random(8)).'@example.test']);

        return $id;
    }

    public static function membership(string $tenantId, string $userId, string $status = 'ACTIVE', ?string $employeeId = null, bool $deleted = false): string
    {
        $id = (string) Str::uuid();
        self::db()->table('tenant_users')->insert(['id' => $id, 'tenant_id' => $tenantId, 'user_id' => $userId, 'employee_id' => $employeeId, 'status' => $status, 'deleted_at' => $deleted ? now() : null]);
        if ($employeeId !== null && ! $deleted) {
            // The link is two-way: employees.user_id mirrors tenant_users.employee_id.
            self::db()->table('employees')->where('tenant_id', $tenantId)->where('id', $employeeId)->update(['user_id' => $userId]);
        }

        return $id;
    }

    /**
     * Free an employee from whoever it is linked to, so a fixture can hand it to someone else (one member per employee).
     */
    public static function releaseEmployee(string $tenantId, string $employeeId): void
    {
        self::db()->table('tenant_users')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->update(['employee_id' => null]);
        self::db()->table('employees')->where('tenant_id', $tenantId)->where('id', $employeeId)->update(['user_id' => null]);
    }

    /**
     * An open invitation for a member (the token is random unless its hash is given), valid for a week.
     */
    public static function invitation(string $tenantId, string $membershipId, string $email = 'invited@example.test', ?string $tokenHash = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('invitations')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'tenant_user_id' => $membershipId, 'email' => $email,
            'token_hash' => $tokenHash ?? hash('sha256', Str::random(40)), 'expires_at' => now()->addDays(7),
        ]);

        return $id;
    }

    /**
     * An import of employees that was asked for and has not started (the status and the mode can be given).
     */
    public static function importJob(string $tenantId, string $status = 'PENDING', string $mode = 'COMMIT', ?string $createdBy = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('import_jobs')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'kind' => 'EMPLOYEES', 'mode' => $mode, 'status' => $status,
            'created_by_user_id' => $createdBy, 'finished_at' => in_array($status, ['SUCCEEDED', 'FAILED'], true) ? now() : null,
        ]);

        return $id;
    }

    public static function invitationRole(string $tenantId, string $invitationId, string $roleId): void
    {
        self::db()->table('invitation_roles')->insert(['tenant_id' => $tenantId, 'invitation_id' => $invitationId, 'role_id' => $roleId]);
    }

    /**
     * An integration token of the tenant. Returns its id; the secret part of the token is the id reversed, so tests
     * that need a usable token build it with tokenFor().
     */
    public static function integrationToken(string $tenantId, string $name = 'ERP', ?string $createdBy = null, ?string $secret = null): string
    {
        $id = (string) Str::uuid();
        self::db()->table('personal_access_tokens')->insert([
            'id' => $id,
            'tokenable_type' => 'tenant',
            'tokenable_id' => $tenantId,
            'tenant_id' => $tenantId,
            'name' => $name,
            'token' => hash('sha256', $secret ?? Str::random(40)),
            'abilities' => json_encode(['*']),
            'created_by_user_id' => $createdBy,
        ]);

        return $id;
    }

    public static function role(string $tenantId, string $code = 'admin'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('roles')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => 'Role '.$code, 'code' => $code]);

        return $id;
    }

    public static function permission(string $action = 'employee.view'): string
    {
        $id = (string) Str::uuid();
        self::db()->table('permissions')->insert(['id' => $id, 'module' => 'employee', 'action' => $action.'.'.Str::lower(Str::random(4))]);

        return $id;
    }

    /**
     * Run $callback on the application connection with the tenant context set for the current transaction only,
     * the same way IdentifyTenant does (set_config with is_local = true).
     *
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $callback
     * @return T
     */
    public static function asTenant(string $tenantId, Closure $callback, string $connection = 'pgsql'): mixed
    {
        return DB::connection($connection)->transaction(function (ConnectionInterface $db) use ($tenantId, $callback) {
            $db->statement("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            return $callback($db);
        });
    }

    /**
     * Roll the schema back to just before $migration, however many migrations came after it (so a test does not
     * hold a step count that every new migration would break). Returns the exit code of migrate:rollback.
     */
    public static function rollbackFrom(string $migration): int
    {
        $steps = DB::connection('pgsql_migrate')->table('migrations')->where('migration', '>=', $migration)->count();

        return Artisan::call('migrate:rollback', ['--database' => 'pgsql_migrate', '--step' => $steps, '--force' => true]);
    }

    /**
     * SQLSTATE of the error raised by $statement, or null when it succeeds.
     */
    public static function sqlState(Closure $statement): ?string
    {
        try {
            $statement();
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    }
}
