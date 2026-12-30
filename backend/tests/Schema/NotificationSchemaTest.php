<?php

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Modules\Notification\Infrastructure\Persistence\Models\NotificationPreference;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-10, step 10.1: notifications and preferences as the database holds them.

/** @return array{tenant: string, project: string, task: string, comment: string, member: string} */
function notifiable(): array
{
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));
    $task = Fx::task($tenant, $project);

    return ['tenant' => $tenant, 'project' => $project, 'task' => $task, 'comment' => Fx::comment($tenant, $project, ['task_id' => $task]), 'member' => Fx::membership($tenant, Fx::user())];
}

/**
 * @param  array{tenant: string, project: string, task: string, comment: string, member: string}  $w
 * @param  array<string, mixed>  $columns
 */
function notifyState(array $w, array $columns): ?string
{
    return Fx::sqlState(fn () => Fx::notification($w['tenant'], $w['member'], $w['project'], $columns));
}

it('tells of a mention once per comment, also on the project itself', function (bool $onTask) {
    $w = notifiable();
    $mention = fn (string $comment) => ['type' => 'comment_mentioned', 'comment_id' => $comment, 'task_id' => $onTask ? $w['task'] : null];
    $comment = Fx::comment($w['tenant'], $w['project'], ['task_id' => $onTask ? $w['task'] : null]);
    $another = Fx::comment($w['tenant'], $w['project'], ['task_id' => $onTask ? $w['task'] : null]);
    $other = Fx::membership($w['tenant'], Fx::user());

    expect(notifyState($w, $mention($comment)))->toBeNull()
        ->and(notifyState($w, $mention($comment)))->toBe('23505')
        ->and(notifyState($w, $mention($another)))->toBeNull()
        ->and(notifyState(['member' => $other] + $w, $mention($comment)))->toBeNull();
})->with(['on a task' => [true], 'on the project' => [false]])->group('db', 'tenant');

it('tells of a due task once per date, and again when the date moves', function () {
    $w = notifiable();
    $due = fn (string $date) => ['type' => 'task_due', 'task_id' => $w['task'], 'due_date' => $date];

    expect(notifyState($w, $due('2027-01-05')))->toBeNull()
        ->and(notifyState($w, $due('2027-01-05')))->toBe('23505')
        ->and(notifyState($w, $due('2027-01-08')))->toBeNull()
        ->and(notifyState(['member' => Fx::membership($w['tenant'], Fx::user())] + $w, $due('2027-01-05')))->toBeNull();
})->group('db', 'tenant');

it('tells of an assignment every time, so a task that comes back is news again', function () {
    $w = notifiable();

    expect(notifyState($w, ['task_id' => $w['task']]))->toBeNull()
        ->and(notifyState($w, ['task_id' => $w['task']]))->toBeNull()
        ->and(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->count())->toBe(2);
})->group('db', 'tenant');

it('takes for each type what it is about and nothing else', function (string $type, array $with, ?string $state) {
    $w = notifiable();
    $all = ['task_id' => $w['task'], 'comment_id' => $w['comment'], 'due_date' => '2027-01-05'];

    expect(notifyState($w, ['type' => $type] + array_intersect_key($all, array_flip($with))))->toBe($state);
})->with([
    'assigned: task' => ['task_assigned', ['task_id'], null],
    'assigned: nothing' => ['task_assigned', [], '23514'],
    'assigned: with a comment' => ['task_assigned', ['task_id', 'comment_id'], '23514'],
    'assigned: with a date' => ['task_assigned', ['task_id', 'due_date'], '23514'],
    'mentioned: comment on a task' => ['comment_mentioned', ['task_id', 'comment_id'], null],
    'mentioned: comment on the project' => ['comment_mentioned', ['comment_id'], null],
    'mentioned: no comment' => ['comment_mentioned', ['task_id'], '23514'],
    'mentioned: with a date' => ['comment_mentioned', ['comment_id', 'due_date'], '23514'],
    'due: task and date' => ['task_due', ['task_id', 'due_date'], null],
    'due: no date' => ['task_due', ['task_id'], '23514'],
    'due: no task' => ['task_due', ['due_date'], '23514'],
    'due: with a comment' => ['task_due', ['task_id', 'comment_id', 'due_date'], '23514'],
    'unknown type' => ['task_moved', ['task_id'], '23514'],
])->group('db');

it('holds a channel at least, and read or taken for an email only what went that way', function (array $columns, ?string $state) {
    $w = notifiable();

    expect(notifyState($w, ['task_id' => $w['task'], ...$columns]))->toBe($state);
})->with([
    'in the app only' => [['by_email' => false, 'read_at' => '2026-12-30 08:00:00+00'], null],
    'by email only' => [['in_app' => false, 'email_taken_at' => '2026-12-30 08:00:00+00'], null],
    'neither' => [['in_app' => false, 'by_email' => false], '23514'],
    'read, not in the app' => [['in_app' => false, 'read_at' => '2026-12-30 08:00:00+00'], '23514'],
    'taken, not by email' => [['by_email' => false, 'email_taken_at' => '2026-12-30 08:00:00+00'], '23514'],
])->group('db');

it('holds the task and the comment to the project of the notification', function () {
    $w = notifiable();
    $other = Fx::project($w['tenant'], Fx::workspace($w['tenant'], 'OTHER'), 'OTHER');

    expect(notifyState(['project' => $other] + $w, ['task_id' => $w['task']]))->toBe('23503')
        ->and(notifyState(['project' => $other] + $w, ['type' => 'comment_mentioned', 'comment_id' => $w['comment']]))->toBe('23503');
})->group('db', 'tenant');

it('goes with its task, comment, project or recipient, and leaves the others', function (string $table, int $left) {
    $w = notifiable();
    $onProject = Fx::comment($w['tenant'], $w['project']);
    notifyState($w, ['task_id' => $w['task']]);
    notifyState($w, ['type' => 'comment_mentioned', 'task_id' => $w['task'], 'comment_id' => $w['comment']]);
    notifyState($w, ['type' => 'comment_mentioned', 'comment_id' => $onProject]);
    Fx::notificationPreference($w['tenant'], $w['member']);

    $id = ['tasks' => $w['task'], 'comments' => $w['comment'], 'projects' => $w['project'], 'tenant_users' => $w['member']][$table] ?? '';
    Fx::db()->table($table)->where('id', $id)->delete();

    expect(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->count())->toBe($left)
        ->and(Fx::db()->table('notification_preferences')->where('tenant_id', $w['tenant'])->count())->toBe($table === 'tenant_users' ? 0 : 1);
})->with(['task' => ['tasks', 1], 'comment' => ['comments', 2], 'project' => ['projects', 0], 'recipient' => ['tenant_users', 0]])->group('db');

it('holds one preference per person and type, of a type there is', function () {
    $w = notifiable();
    $prefer = fn (string $member, string $type) => Fx::sqlState(fn () => Fx::notificationPreference($w['tenant'], $member, $type));

    foreach (NotificationType::cases() as $type) {
        expect($prefer($w['member'], $type->value))->toBeNull();
    }
    expect($prefer($w['member'], 'task_due'))->toBe('23505')
        ->and($prefer($w['member'], 'task_moved'))->toBe('23514')
        ->and($prefer(Fx::membership($w['tenant'], Fx::user()), 'task_due'))->toBeNull();
})->group('db');

it('reads and writes both through the models, in the current tenant', function () {
    $w = notifiable();
    $other = Fx::membership($w['tenant'], Fx::user());
    Fx::notificationPreference($w['tenant'], $other, 'task_due');

    TenantRun::as($w['tenant'], function () use ($w): void {
        $made = (new Notification)->forceFill([
            'tenant_user_id' => $w['member'], 'type' => NotificationType::TaskDue, 'project_id' => $w['project'], 'task_id' => $w['task'],
            'due_date' => '2027-01-05', 'in_app' => true, 'by_email' => false,
        ]);
        $made->save();
        $read = Notification::query()->sole();
        expect([$read->id, $read->type, $read->due_date?->toDateString(), $read->in_app, $read->by_email, $read->read_at])
            ->toBe([$made->id, NotificationType::TaskDue, '2027-01-05', true, false, null])
            ->and($read->created_at->diffInMinutes(now(), true))->toBeLessThan(5);

        foreach (['task_due', 'task_assigned'] as $type) {
            (new NotificationPreference(['in_app' => true, 'by_email' => true]))->forceFill(['tenant_user_id' => $w['member'], 'type' => $type])->save();
        }
        // By its whole key: the other type and the other person stay as they were.
        NotificationPreference::query()->where('tenant_user_id', $w['member'])->where('type', 'task_due')->sole()->update(['in_app' => false]);
    });

    $off = Fx::db()->table('notification_preferences')->where('tenant_id', $w['tenant'])->where('in_app', false)->get(['tenant_user_id', 'type']);
    expect($off->map(fn (stdClass $row) => [$row->tenant_user_id, $row->type])->all())->toBe([[$w['member'], 'task_due']]);
})->group('db', 'tenant');

it('takes nobody and no type from input', function () {
    $input = ['tenant_id' => 't', 'tenant_user_id' => 'm', 'type' => 'task_due', 'read_at' => now(), 'in_app' => false, 'by_email' => false];

    expect(fn () => (new Notification)->fill($input))->toThrow(MassAssignmentException::class)
        ->and((new NotificationPreference)->fill($input)->getAttributes())->toBe(['in_app' => false, 'by_email' => false]);
})->group('sec', 'tenant');
