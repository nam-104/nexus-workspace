<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Work\Application\Comments\ManageComments;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-06, step 6.3: who waits for whom. As in TaskConcurrencyTest the lock is held on a second connection, and with
// a short lock_timeout waiting is an error (SQLSTATE 55P03).

/** @return array<string, string> what each use case does ("waits" or "passes") while $table's row is held with $mode */
function commentAnswersWhileHeld(string $table, string $mode): array
{
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $task = Fx::task($tenant, $project);
    $writer = (string) User::factory()->create()->id;
    [$root, $changed, $deleted] = array_map(fn () => Fx::comment($tenant, $project, ['task_id' => $task]), range(1, 3));
    $held = ['projects' => $project, 'tasks' => $task, 'comments' => $root][$table];
    $place = new WorkPlace($project, $task);
    $use = fn () => app(ManageComments::class);

    $uses = [
        'write' => fn () => $use()->create($place, 'x', null, $writer),
        'reply' => fn () => $use()->create($place, 'x', $root, $writer),
        'change' => fn () => $use()->update($place, Comment::query()->findOrFail($table === 'comments' ? $root : $changed), 'y'),
        'change nothing' => fn () => $use()->update($place, Comment::query()->findOrFail($table === 'comments' ? $root : $changed), $table === 'comments' ? 'A comment' : 'y'),
        'delete' => fn () => $use()->delete($place, Comment::query()->findOrFail($table === 'comments' ? $root : $deleted)),
    ];

    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();
    try {
        $holder->select("select id from {$table} where id = ? {$mode}", [$held]);
        DB::statement("set lock_timeout = '200ms'");

        return array_map(function (Closure $call) use ($tenant): string {
            try {
                TenantRun::as($tenant, $call);

                return 'passes';
            } catch (QueryException $e) {
                return $e->getCode() === '55P03' ? 'waits' : throw $e;
            }
        }, $uses);
    } finally {
        DB::statement('set lock_timeout = 0');
        $holder->rollBack();
        DB::purge('lock_holder');
    }
}

it('makes comments wait while their project or task is being changed or deleted, and not for each other', function () {
    $all = fn (string $answer) => array_fill_keys(['write', 'reply', 'change', 'change nothing', 'delete'], $answer);

    // "No key" is what an UPDATE takes: the foreign keys of a new comment do not wait for it, only WorkPlaces::hold does.
    expect(commentAnswersWhileHeld('projects', 'for no key update'))->toBe($all('waits'))
        ->and(commentAnswersWhileHeld('tasks', 'for no key update'))->toBe($all('waits'))
        ->and(commentAnswersWhileHeld('projects', 'for share'))->toBe($all('passes'))
        ->and(commentAnswersWhileHeld('tasks', 'for share'))->toBe($all('passes'));
})->group('auth', 'tenant');

it('makes a reply wait for the comment that is being deleted, and deleting for a reply that is being written', function () {
    expect(commentAnswersWhileHeld('comments', 'for no key update'))->toBe(['write' => 'passes', 'reply' => 'waits', 'change' => 'waits', 'change nothing' => 'waits', 'delete' => 'waits'])
        ->and(commentAnswersWhileHeld('comments', 'for share'))->toBe(['write' => 'passes', 'reply' => 'passes', 'change' => 'waits', 'change nothing' => 'waits', 'delete' => 'waits']);
})->group('auth', 'tenant');
