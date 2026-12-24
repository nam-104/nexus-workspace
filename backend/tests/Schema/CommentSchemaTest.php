<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Persistence\Models\CommentMention;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-06, step 6.1: comments and mentions as the database holds them, and the comment.* permissions of the tenants that
// exist already.

const COMMENT_CODES = ['comment.create', 'comment.moderate'];

/** @return array{0: string, 1: string} a tenant and a project of it */
function commentProject(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant))];
}

it('holds a reply to a comment of its own project, on a task or on the project itself', function (bool $onTask) {
    [$tenant, $project] = commentProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER');
    $on = $onTask ? ['task_id' => Fx::task($tenant, $project)] : [];

    // On a project task_id is null: a key that named it too would let every one of these in.
    expect(Fx::sqlState(fn () => Fx::comment($tenant, $project, [...$on, 'parent_comment_id' => Fx::comment($tenant, $other)])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::comment($tenant, $project, [...$on, 'parent_comment_id' => $project])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::comment($tenant, $project, [...$on, 'parent_comment_id' => Fx::comment($tenant, $project, $on)])))->toBeNull();
})->with(['on a task' => [true], 'on the project' => [false]])->group('db', 'tenant');

it('holds a comment to a task of its own project', function () {
    [$tenant, $project] = commentProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER');

    expect(Fx::sqlState(fn () => Fx::comment($tenant, $project, ['task_id' => Fx::task($tenant, $other)])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::comment($tenant, $project, ['task_id' => Fx::task($tenant, $project)])))->toBeNull();
})->group('db', 'tenant');

it('takes a body of 1 to 10000 characters, however many bytes they are, and no comment under itself', function () {
    [$tenant, $project] = commentProject();
    $write = fn (string $body) => Fx::sqlState(fn () => Fx::comment($tenant, $project, ['body' => $body]));
    $comment = Fx::comment($tenant, $project);

    expect($write(''))->toBe('23514')
        ->and($write('ế'))->toBeNull()
        ->and($write(str_repeat('ế', Comment::MAX_BODY)))->toBeNull()
        ->and($write(str_repeat('a', Comment::MAX_BODY + 1)))->toBe('23514')
        ->and(Fx::sqlState(fn () => Fx::db()->table('comments')->where('id', $comment)->update(['parent_comment_id' => $comment])))->toBe('23514');
})->group('db');

it('keeps the comments of an account that goes, without its name, and lets the mentions of a membership go with it', function () {
    [$tenant, $project] = commentProject();
    [$writer, $reader] = [Fx::user(), Fx::user()];
    $comment = Fx::comment($tenant, $project, ['created_by' => $writer]);
    $membership = Fx::membership($tenant, $reader);
    Fx::commentMention($tenant, $comment, $membership);

    expect(Fx::sqlState(fn () => Fx::commentMention($tenant, $comment, $membership)))->toBe('23505');
    Fx::db()->table('users')->where('id', $writer)->delete();
    Fx::db()->table('tenant_users')->where('id', $membership)->delete();

    $row = Fx::db()->table('comments')->where('id', $comment)->sole();
    expect([$row->created_by, $row->body, $row->tenant_id])->toBe([null, 'A comment', $tenant])
        ->and(Fx::db()->table('comment_mentions')->count())->toBe(0);
})->group('db');

it('lets a task, or a project, go with its comments, their replies and mentions, and leaves the other comments', function (string $table) {
    [$tenant, $project] = commentProject();
    $task = Fx::task($tenant, $project);
    $comment = Fx::comment($tenant, $project, ['task_id' => $task]);
    $reply = Fx::comment($tenant, $project, ['task_id' => $task, 'parent_comment_id' => $comment]);
    Fx::commentMention($tenant, $reply, Fx::membership($tenant, Fx::user()));
    $onProject = Fx::comment($tenant, $project);

    Fx::db()->table($table)->where('id', $table === 'tasks' ? $task : $project)->delete();

    expect(Fx::db()->table('comments')->pluck('id')->all())->toBe($table === 'tasks' ? [$onProject] : [])
        ->and(Fx::db()->table('comment_mentions')->count())->toBe(0);
})->with(['tasks', 'projects'])->group('db');

it('builds comments on a project and on a task, replies and mentions, in the current tenant', function () {
    $tenant = Fx::tenant();
    $user = User::factory()->create();
    $membership = Fx::membership($tenant, (string) $user->id);
    $other = Fx::membership($tenant, Fx::user());

    TenantRun::as($tenant, function () use ($user, $membership, $other): void {
        $comment = Comment::factory()->onTask(Task::factory()->create())->createdBy($user)->create();
        $reply = Comment::factory()->replyTo($comment)->create();
        Comment::factory()->create();
        $mention = CommentMention::query()->create(['comment_id' => $reply->id, 'tenant_user_id' => $membership]);
        CommentMention::query()->create(['comment_id' => $reply->id, 'tenant_user_id' => $other]);
        // By its whole key: the other mention stays.
        $mention->delete();
        $reply->delete();

        expect([$reply->project_id, $reply->task_id, $comment->refresh()->created_by])->toBe([$comment->project_id, $comment->task_id, $user->id])
            ->and(CommentMention::query()->pluck('tenant_user_id')->all())->toBe([$other])
            ->and(Comment::query()->count())->toBe(2);
    });
    expect(Fx::db()->table('comments')->where('tenant_id', $tenant)->count())->toBe(3);
})->group('db', 'tenant');

it('takes no tenant, writer or time of an edit from input', function () {
    $filled = (new Comment)->fill(['body' => 'x', 'tenant_id' => 't', 'created_by' => 'u', 'edited_at' => now(), 'deleted_at' => now(), 'id' => 'i']);

    expect($filled->getAttributes())->toBe(['body' => 'x']);
})->group('sec', 'tenant');

it('gives the comment permissions to the Admin and Member that exist already, and to no other role', function () {
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    Fx::role($tenant, 'comment_custom');
    // As it was before P3-06: no role holds them, and the catalog has no such rows.
    $rows = fn () => Fx::db()->table('permissions')->whereIn('action', COMMENT_CODES);
    Fx::db()->table('role_permissions')->whereIn('permission_id', $rows()->pluck('id'))->delete();
    $rows()->delete();

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    $granted = Fx::db()->table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.tenant_id', $tenant)->whereIn('p.action', COMMENT_CODES)->orderBy('r.code')->orderBy('p.action')
        ->get(['r.code', 'p.action', 'rp.data_scope'])->map(fn (stdClass $row) => "{$row->code} {$row->action} {$row->data_scope}")->all();
    expect($result->created)->toEqualCanonicalizing(COMMENT_CODES)
        ->and($granted)->toBe(['admin comment.create TENANT', 'admin comment.moderate TENANT', 'member comment.create TENANT']);
})->group('db', 'rbac', 'tenant');
