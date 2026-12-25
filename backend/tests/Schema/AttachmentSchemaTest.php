<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-08, step 8.1: attachments as the database holds them, and the attachment.* permissions of the tenants that exist
// already.

const ATTACHMENT_CODES = ['attachment.create', 'attachment.moderate'];

/** @return array{0: string, 1: string} a tenant and a project of it */
function attachmentProject(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant))];
}

it('holds a file of a comment to a comment of its own project, on a task or on the project itself', function (bool $onTask) {
    [$tenant, $project] = attachmentProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER');
    $on = $onTask ? ['task_id' => Fx::task($tenant, $project)] : [];

    // On a project task_id is null: a key that named it too would let every one of these in.
    expect(Fx::sqlState(fn () => Fx::attachment($tenant, $project, [...$on, 'comment_id' => Fx::comment($tenant, $other)])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::attachment($tenant, $project, [...$on, 'comment_id' => $project])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::attachment($tenant, $project, [...$on, 'comment_id' => Fx::comment($tenant, $project, $on)])))->toBeNull();
})->with(['on a task' => [true], 'on the project' => [false]])->group('db', 'tenant');

it('holds a file to a task of its own project', function () {
    [$tenant, $project] = attachmentProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER');

    expect(Fx::sqlState(fn () => Fx::attachment($tenant, $project, ['task_id' => Fx::task($tenant, $other)])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::attachment($tenant, $project, ['task_id' => Fx::task($tenant, $project)])))->toBeNull();
})->group('db', 'tenant');

it('wants a name and a size, and one row for one file', function () {
    [$tenant, $project] = attachmentProject();
    $add = fn (array $columns) => Fx::sqlState(fn () => Fx::attachment($tenant, $project, $columns));
    $other = Fx::tenant();

    expect($add(['original_name' => '']))->toBe('23514')
        ->and($add(['original_name' => str_repeat('ế', 255)]))->toBeNull()
        ->and($add(['original_name' => str_repeat('a', 256)]))->toBe('22001')
        ->and($add(['size_bytes' => 0]))->toBe('23514')
        ->and($add(['storage_path' => 'attachments/one']))->toBeNull()
        ->and($add(['storage_path' => 'attachments/one']))->toBe('23505')
        // Paths are inside the folder of the tenant, so another tenant may have the same one.
        ->and(Fx::sqlState(fn () => Fx::attachment($other, Fx::project($other, Fx::workspace($other)), ['storage_path' => 'attachments/one'])))->toBeNull();
})->group('db');

it('keeps the files of an account that goes, without its name', function () {
    [$tenant, $project] = attachmentProject();
    $uploader = Fx::user();
    $file = Fx::attachment($tenant, $project, ['created_by' => $uploader]);

    Fx::db()->table('users')->where('id', $uploader)->delete();

    $row = Fx::db()->table('attachments')->where('id', $file)->sole();
    expect([$row->created_by, $row->tenant_id])->toBe([null, $tenant]);
})->group('db');

it('lets a comment, a task or a project go with its files, and leaves the others', function (string $table) {
    [$tenant, $project] = attachmentProject();
    $task = Fx::task($tenant, $project);
    $comment = Fx::comment($tenant, $project, ['task_id' => $task]);
    $ofComment = Fx::attachment($tenant, $project, ['task_id' => $task, 'comment_id' => $comment]);
    $ofTask = Fx::attachment($tenant, $project, ['task_id' => $task]);
    $ofProject = Fx::attachment($tenant, $project);

    Fx::db()->table($table)->where('id', ['comments' => $comment, 'tasks' => $task, 'projects' => $project][$table])->delete();

    $left = Fx::db()->table('attachments')->pluck('id')->all();
    expect($left)->toEqualCanonicalizing(match ($table) {
        'comments' => [$ofTask, $ofProject],
        'tasks' => [$ofProject],
        default => [],
    })
        ->and(in_array($ofComment, $left, true))->toBeFalse();
})->with(['comments', 'tasks', 'projects'])->group('db');

it('builds files on a project, a task and a comment, in the current tenant', function () {
    $tenant = Fx::tenant();
    $user = User::factory()->create();

    TenantRun::as($tenant, function () use ($user): void {
        $comment = Comment::factory()->onTask(Task::factory()->create())->create();
        $file = Attachment::factory()->onComment($comment)->createdBy($user)->create();
        Attachment::factory()->onTask(Task::factory()->create())->create();
        Attachment::factory()->create();
        $file->delete();

        expect([$file->project_id, $file->task_id, $file->comment_id, $file->refresh()->created_by])->toBe([$comment->project_id, $comment->task_id, $comment->id, $user->id])
            ->and(Attachment::query()->count())->toBe(2);
    });
    expect(Fx::db()->table('attachments')->where('tenant_id', $tenant)->count())->toBe(3);
})->group('db', 'tenant');

it('takes only the place of a file from input, nothing about the file or who added it', function () {
    $filled = (new Attachment)->fill([
        'project_id' => 'p', 'original_name' => '../x', 'mime_type' => 'text/html', 'size_bytes' => 1, 'storage_path' => 'x',
        'tenant_id' => 't', 'created_by' => 'u', 'deleted_at' => now(), 'id' => 'i',
    ]);

    expect($filled->getAttributes())->toBe(['project_id' => 'p']);
})->group('sec', 'tenant');

it('gives the attachment permissions to the Admin and Member that exist already, and to no other role', function () {
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    Fx::role($tenant, 'attachment_custom');
    // As it was before P3-08: no role holds them, and the catalog has no such rows.
    $rows = fn () => Fx::db()->table('permissions')->whereIn('action', ATTACHMENT_CODES);
    Fx::db()->table('role_permissions')->whereIn('permission_id', $rows()->pluck('id'))->delete();
    $rows()->delete();

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    $granted = Fx::db()->table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.tenant_id', $tenant)->whereIn('p.action', ATTACHMENT_CODES)->orderBy('r.code')->orderBy('p.action')
        ->get(['r.code', 'p.action', 'rp.data_scope'])->map(fn (stdClass $row) => "{$row->code} {$row->action} {$row->data_scope}")->all();
    expect($result->created)->toEqualCanonicalizing(ATTACHMENT_CODES)
        ->and($granted)->toBe(['admin attachment.create TENANT', 'admin attachment.moderate TENANT', 'member attachment.create TENANT']);
})->group('db', 'rbac', 'tenant');
