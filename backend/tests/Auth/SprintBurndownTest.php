<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Application\Sprints\ManageSprints;
use App\Modules\Project\Application\Sprints\SprintBurndown;
use App\Modules\Project\Application\Tasks\ManageTasks;
use App\Modules\Project\Application\Tasks\MoveTask;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-05, step 5.4: what goes into sprint_task_events, and GET /projects/{project}/sprints/{sprint}/burndown. The
// changes run through the use cases (the HTTP side of them is in the other tests), so the clock can be set for each.

/**
 * Project P (ACTIVE) with one sprint from 2027-01-04 to 2027-01-08 and a planned one after it.
 *
 * @return array{tenant: string, project: string, sprint: string, next: string, user: string}
 */
function burnWorld(): array
{
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    Fx::db()->table('projects')->where('id', $project)->update(['next_task_number' => 100]);

    return [
        'tenant' => $tenant, 'project' => $project,
        'sprint' => Fx::sprint($tenant, $project, '2027-01-04', '2027-01-08'),
        'next' => Fx::sprint($tenant, $project, '2027-01-11', '2027-01-15'),
        'user' => (string) User::factory()->create()->id,
    ];
}

/**
 * Something a person does, at a time.
 *
 * @param  array{tenant: string, project: string, sprint: string, next: string, user: string}  $world
 */
function burnDo(array $world, string $what, ?string $task = null, mixed $with = null, ?string $at = null): ?string
{
    if ($at !== null) {
        Carbon::setTestNow($at);
    }

    return TenantRun::as($world['tenant'], function () use ($world, $what, $task, $with): ?string {
        $project = Project::query()->findOrFail($world['project']);
        $card = fn () => Task::query()->findOrFail($task);

        return match ($what) {
            'start' => app(ManageSprints::class)->start($project, $world['sprint'])->id,
            'complete' => app(ManageSprints::class)->complete($project, $world['sprint'], $with)->id,
            'make' => app(ManageTasks::class)->create($project, ['title' => 'New'], null, $world['user'], null, [], $with)->id,
            'sprint' => app(ManageTasks::class)->update($card(), ['sprint_id' => $with])->id,
            'rename' => app(ManageTasks::class)->update($card(), ['title' => $with])->id,
            'status' => app(ManageTasks::class)->changeStatus($card(), $with)->id,
            'drag' => app(MoveTask::class)->move($card(), (string) Fx::columnOf($world['project'], $with), null, $card()->board_version)->id,
            'delete' => (function () use ($card) {
                app(ManageTasks::class)->delete($card());

                return null;
            })(),
            default => throw new LogicException($what),
        };
    });
}

/** @return list<array{int, int}> the changes written about a sprint, oldest first */
function burnEvents(string $sprint): array
{
    return array_values(Fx::db()->table('sprint_task_events')->where('sprint_id', $sprint)->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (stdClass $event): array => [$event->total_delta, $event->remaining_delta])->all());
}

/** @return array{int, int} the live tasks of the sprint, and those still to do, counted from the tasks as they are */
function burnLive(string $sprint): array
{
    $tasks = fn () => Fx::db()->table('tasks')->where('sprint_id', $sprint)->whereNull('deleted_at');

    return [$tasks()->count(), $tasks()->whereNotIn('status', ['DONE', 'CANCELLED'])->count()];
}

/** @return array{int, int} the same two numbers, added up from the events */
function burnSum(string $sprint): array
{
    $events = burnEvents($sprint);

    return [array_sum(array_column($events, 0)), array_sum(array_column($events, 1))];
}

/**
 * @param  array{tenant: string, project: string, sprint: string, next: string, user: string}  $world
 * @param  array<string, string>|null  $grants
 * @return TestResponse<Response>
 */
function burnGet(array $world, string $query = '', ?string $sprint = null, ?array $grants = null): TestResponse
{
    $token = ScopeFixtures::token(ScopeFixtures::person($world['tenant'], null, $grants ?? ['project.view' => 'TENANT']));

    return Http::send('GET', "/api/v1/projects/{$world['project']}/sprints/".($sprint ?? $world['sprint']).'/burndown'.$query, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $world['tenant']]);
}

it('starts with every live task of the sprint, done or not, at the very time it started', function () {
    $world = burnWorld();
    [$tenant, $project, $sprint] = [$world['tenant'], $world['project'], $world['sprint']];
    $in = [];
    foreach (['TODO' => 1, 'IN_REVIEW' => 1, 'DONE' => 0, 'CANCELLED' => 0] as $status => $remaining) {
        $in[Fx::task($tenant, $project, ['sprint_id' => $sprint, 'status' => $status])] = [1, $remaining];
    }
    Fx::task($tenant, $project, ['sprint_id' => $sprint, 'deleted_at' => now()]);
    Fx::task($tenant, $project, ['sprint_id' => $world['next']]);
    Fx::task($tenant, $project);

    burnDo($world, 'start');

    $events = Fx::db()->table('sprint_task_events')->get();
    expect($events->mapWithKeys(fn ($event) => [$event->task_id => [$event->total_delta, $event->remaining_delta]])->all())->toEqual($in)
        ->and($events->pluck('occurred_at')->unique()->values()->all())->toBe([Fx::db()->table('sprints')->where('id', $sprint)->value('started_at')])
        ->and($events->pluck('tenant_id')->unique()->all())->toBe([$tenant]);
})->group('auth', 'tenant');

it('writes what a change means for the running sprint, and nothing when it means nothing', function (array $task, string $what, mixed $with, array $events) {
    $world = burnWorld();
    $where = fn (mixed $value) => is_string($value) && isset($world[$value]) ? $world[$value] : $value;
    $id = Fx::task($world['tenant'], $world['project'], [...$task, 'sprint_id' => $where($task['sprint_id'] ?? null)]);
    burnDo($world, 'start');
    $before = burnEvents($world['sprint']);

    burnDo($world, $what, $id, $where($with));

    expect(array_slice(burnEvents($world['sprint']), count($before)))->toBe($events)
        ->and(burnSum($world['sprint']))->toBe(burnLive($world['sprint']))
        ->and(burnEvents($world['next']))->toBe([]);
})->with([
    'made in it' => [[], 'make', 'sprint', [[1, 1]]],
    'made in the backlog' => [[], 'make', null, []],
    'made in a planned one' => [[], 'make', 'next', []],
    'comes in from the backlog' => [[], 'sprint', 'sprint', [[1, 1]]],
    'comes in done' => [['status' => 'DONE'], 'sprint', 'sprint', [[1, 0]]],
    'comes in from a planned one' => [['sprint_id' => 'next'], 'sprint', 'sprint', [[1, 1]]],
    'goes to the backlog' => [['sprint_id' => 'sprint'], 'sprint', null, [[-1, -1]]],
    'goes to a planned one, cancelled' => [['sprint_id' => 'sprint', 'status' => 'CANCELLED'], 'sprint', 'next', [[-1, 0]]],
    'renamed' => [['sprint_id' => 'sprint'], 'rename', 'Other', []],
    'done' => [['sprint_id' => 'sprint'], 'status', 'DONE', [[0, -1]]],
    'cancelled' => [['sprint_id' => 'sprint'], 'status', 'CANCELLED', [[0, -1]]],
    'to do again' => [['sprint_id' => 'sprint', 'status' => 'DONE'], 'status', 'IN_PROGRESS', [[0, 1]]],
    'begun' => [['sprint_id' => 'sprint'], 'status', 'IN_PROGRESS', []],
    'done, then cancelled' => [['sprint_id' => 'sprint', 'status' => 'DONE'], 'status', 'CANCELLED', []],
    'done in the backlog' => [[], 'status', 'DONE', []],
    'dragged to done' => [['sprint_id' => 'sprint'], 'drag', 'DONE', [[0, -1]]],
    'dragged back' => [['sprint_id' => 'sprint', 'status' => 'DONE'], 'drag', 'TODO', [[0, 1]]],
    'dragged on' => [['sprint_id' => 'sprint'], 'drag', 'IN_REVIEW', []],
    'deleted' => [['sprint_id' => 'sprint'], 'delete', null, [[-1, -1]]],
    'deleted when done' => [['sprint_id' => 'sprint', 'status' => 'DONE'], 'delete', null, [[-1, 0]]],
    'deleted in the backlog' => [[], 'delete', null, []],
])->group('auth');

it('writes nothing about a sprint that is planned or completed, so its burndown stays as it was closed', function () {
    $world = burnWorld();
    $tasks = array_map(fn () => Fx::task($world['tenant'], $world['project'], ['sprint_id' => $world['sprint']]), range(1, 3));
    burnDo($world, 'status', $tasks[0], 'DONE', '2027-01-03T02:00:00Z');
    expect(burnEvents($world['sprint']))->toBe([]);

    burnDo($world, 'start', at: '2027-01-04T02:00:00Z');
    burnDo($world, 'complete', null, $world['next'], '2027-01-06T02:00:00Z');
    $closed = burnGet($world)->assertOk()->json('data');
    expect([$closed['total'], $closed['remaining']])->toBe([3, 2])
        ->and(array_column($closed['days'], 'remaining'))->toBe([2, 2, 2, null, null]);

    // Done again, taken out, deleted: later, elsewhere.
    burnDo($world, 'status', $tasks[0], 'TODO', '2027-01-07T02:00:00Z');
    burnDo($world, 'sprint', $tasks[0], $world['next']);
    burnDo($world, 'delete', $tasks[1]);
    expect(burnGet($world)->json('data'))->toBe($closed);
})->group('auth');

it('gives the numbers worked out by hand, by the days of the time zone asked for', function (string $timezone, array $total, array $remaining) {
    $world = burnWorld();
    [$tenant, $project, $sprint] = [$world['tenant'], $world['project'], $world['sprint']];
    [$a, $b, $d] = array_map(fn () => Fx::task($tenant, $project, ['sprint_id' => $sprint]), range(1, 3));
    $c = Fx::task($tenant, $project, ['sprint_id' => $sprint, 'status' => 'DONE']);

    //                                                                        total  to do   day in UTC / in Vietnam (+7)
    burnDo($world, 'start', at: '2027-01-04T02:00:00Z');                   //   4      3     4 / 4
    burnDo($world, 'status', $a, 'DONE', '2027-01-04T10:00:00Z');          //   4      2     4 / 4
    $e = burnDo($world, 'make', null, $sprint, '2027-01-05T03:00:00Z');    //   5      3     5 / 5
    burnDo($world, 'status', $b, 'CANCELLED', '2027-01-05T16:59:59Z');     //   5      2     5 / 5, the last second
    burnDo($world, 'drag', $d, 'DONE', '2027-01-05T17:00:00Z');            //   5      1     5 / 6, the first
    burnDo($world, 'status', $a, 'TODO', '2027-01-06T05:00:00Z');          //   5      2     6 / 6
    burnDo($world, 'sprint', $c, null, '2027-01-07T02:00:00Z');            //   4      2     7 / 7
    burnDo($world, 'delete', $e, null, '2027-01-07T03:00:00Z');            //   3      1     7 / 7

    Carbon::setTestNow('2027-01-07T12:00:00Z');
    $burndown = burnGet($world, $timezone === '' ? '' : "?timezone={$timezone}")->assertOk()->json('data');

    expect($burndown['timezone'])->toBe($timezone === '' ? 'UTC' : $timezone)
        ->and(array_column($burndown['days'], 'date'))->toBe(['2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08'])
        ->and(array_column($burndown['days'], 'total'))->toBe($total)
        ->and(array_column($burndown['days'], 'remaining'))->toBe($remaining)
        // 3 to do at the start, over 5 days.
        ->and(array_column($burndown['days'], 'ideal'))->toEqual([2.4, 1.8, 1.2, 0.6, 0.0])
        ->and([$burndown['total'], $burndown['remaining']])->toBe([3, 1])
        ->and(burnLive($sprint))->toBe([3, 1]);
})->with([
    'UTC when left out' => ['', [4, 5, 5, 3, null], [2, 1, 2, 1, null]],
    'UTC' => ['UTC', [4, 5, 5, 3, null], [2, 1, 2, 1, null]],
    'Vietnam' => ['Asia/Ho_Chi_Minh', [4, 5, 5, 3, null], [2, 2, 2, 1, null]],
    'Vietnam, as browsers call it' => ['Asia/Saigon', [4, 5, 5, 3, null], [2, 2, 2, 1, null]],
])->group('auth');

it('takes what happened before the first day into it, and what happens after the last into the totals', function () {
    $world = burnWorld();
    $tasks = array_map(fn () => Fx::task($world['tenant'], $world['project'], ['sprint_id' => $world['sprint']]), range(1, 3));
    burnDo($world, 'start', at: '2027-01-02T08:00:00Z');
    burnDo($world, 'status', $tasks[0], 'DONE', '2027-01-03T08:00:00Z');

    Carbon::setTestNow('2027-01-03T09:00:00Z');
    $early = burnGet($world)->json('data');
    expect(array_unique(array_column($early['days'], 'remaining')))->toBe([null])->and([$early['total'], $early['remaining']])->toBe([3, 2]);

    burnDo($world, 'status', $tasks[1], 'DONE', '2027-01-10T08:00:00Z');
    $late = burnGet($world)->json('data');
    expect(array_column($late['days'], 'remaining'))->toBe([2, 2, 2, 2, 2])
        ->and([$late['total'], $late['remaining']])->toBe([3, 1])
        ->and($late['days'][0]['ideal'])->toEqual(2.4);
})->group('auth');

it('has no numbers for the days before a sprint that started late, nor for one not started', function () {
    $world = burnWorld();
    Fx::task($world['tenant'], $world['project'], ['sprint_id' => $world['sprint']]);

    $planned = burnGet($world)->assertOk()->json('data');
    expect([$planned['total'], $planned['remaining']])->toBe([null, null])->and($planned['days'])->toHaveCount(5)
        ->and($planned['days'][0])->toBe(['date' => '2027-01-04', 'total' => null, 'remaining' => null, 'ideal' => null]);

    burnDo($world, 'start', at: '2027-01-06T08:00:00Z');
    Carbon::setTestNow('2027-01-07T08:00:00Z');
    expect(array_column((array) burnGet($world)->json('data.days'), 'remaining'))->toBe([null, null, 1, 1, null]);
})->group('auth');

it('ends the days at midnight also where the clock goes forward at midnight', function () {
    $world = burnWorld();
    // In Cairo 2027-04-30 begins at 1:00, so 2027-05-01 begins at 21:00 UTC the day before, as those after it do.
    $sprint = Fx::sprint($world['tenant'], $world['project'], '2027-04-30', '2027-05-02');
    $world['sprint'] = $sprint;
    $task = Fx::task($world['tenant'], $world['project'], ['sprint_id' => $sprint]);
    burnDo($world, 'start', at: '2027-04-30T08:00:00Z');
    burnDo($world, 'status', $task, 'DONE', '2027-05-01T21:30:00Z');
    Carbon::setTestNow('2027-05-02T08:00:00Z');

    expect(array_column((array) burnGet($world, '?timezone=Africa/Cairo')->assertOk()->json('data.days'), 'remaining'))->toBe([1, 1, 0]);

    // The same with that day in the middle of the sprint.
    Fx::db()->table('sprints')->where('id', $sprint)->update(['start_date' => '2027-04-29']);
    expect(array_column((array) burnGet($world, '?timezone=Africa/Cairo')->json('data.days'), 'remaining'))->toBe([null, 1, 1, 0]);
})->group('auth');

it('adds up to the live tasks whatever happens to them, in any order', function () {
    $world = burnWorld();
    // A generator of its own: mt_rand() is shared by the whole process, so any other call would change the steps.
    $random = new Randomizer(new Mt19937(20261224));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $tasks = array_map(fn () => Fx::task($world['tenant'], $world['project'], ['sprint_id' => $pick([null, $world['sprint'], $world['next']]), 'status' => $pick(Task::STATUSES)]), range(1, 8));
    burnDo($world, 'start');

    foreach (range(1, 80) as $step) {
        $what = $pick(['make', 'sprint', 'sprint', 'status', 'status', 'drag', 'drag', 'delete']);
        if ($what === 'make' || count($tasks) < 4) {
            $tasks[] = (string) burnDo($world, 'make', null, $pick([null, $world['sprint'], $world['next']]));
        } else {
            $task = $pick($tasks);
            burnDo($world, $what, $task, $what === 'sprint' ? $pick([null, $world['sprint'], $world['next']]) : $pick(Task::STATUSES));
            $tasks = $what === 'delete' ? array_values(array_diff($tasks, [$task])) : $tasks;
        }
        expect(burnSum($world['sprint']))->toBe(burnLive($world['sprint']), "step {$step}: {$what}");
    }
    expect(count(burnEvents($world['sprint'])))->toBeGreaterThan(20);
})->group('auth');

it('counts from the task as it is, not as whoever changes it had read it', function (string $what, array $last) {
    $world = burnWorld();
    $task = Fx::task($world['tenant'], $world['project'], ['sprint_id' => $world['sprint']]);
    burnDo($world, 'start');
    $read = TenantRun::as($world['tenant'], fn () => Task::query()->findOrFail($task));
    burnDo($world, 'status', $task, 'DONE');

    TenantRun::as($world['tenant'], fn () => match ($what) {
        'cancel' => app(ManageTasks::class)->changeStatus($read, 'CANCELLED'),
        'take out' => app(ManageTasks::class)->update($read, ['sprint_id' => null]),
        default => app(ManageTasks::class)->delete($read),
    });

    expect(burnEvents($world['sprint']))->toBe([[1, 1], [0, -1], ...$last])
        ->and(burnSum($world['sprint']))->toBe(burnLive($world['sprint']));
})->with(['cancelled' => ['cancel', []], 'taken out' => ['take out', [[-1, 0]]], 'deleted' => ['delete', [[-1, 0]]]])->group('auth');

it('shows the numbers of the whole sprint to who sees the project, whatever tasks they see', function () {
    $world = burnWorld();
    array_map(fn () => Fx::task($world['tenant'], $world['project'], ['sprint_id' => $world['sprint']]), range(1, 2));
    burnDo($world, 'start');

    burnGet($world, grants: ['project.view' => 'TENANT', 'task.view' => 'OWN'])->assertOk()->assertJsonPath('data.total', 2);
    burnGet($world, grants: ['project.view' => 'PARTICIPANT'])->assertForbidden();
    burnGet($world, grants: ['task.view' => 'TENANT'])->assertForbidden();
    burnGet($world, sprint: Fx::sprint($world['tenant'], Fx::project($world['tenant'], Fx::workspace($world['tenant'], 'other'), 'Q', 'ACTIVE')))->assertNotFound();
})->group('auth', 'scope', 'rbac');

it('knows a time zone by the name PHP has on every server, whatever name the client has for it', function (string $name, ?string $known) {
    expect(SprintBurndown::timezone($name))->toBe($known);
})->with([
    'UTC' => ['UTC', 'UTC'],
    'a current name' => ['Asia/Ho_Chi_Minh', 'Asia/Ho_Chi_Minh'],
    // Some servers know these too and some do not, so the answer is never the old name itself.
    'the old name of Vietnam' => ['Asia/Saigon', 'Asia/Ho_Chi_Minh'],
    'the old name of India' => ['Asia/Calcutta', 'Asia/Kolkata'],
    'an old name of another area' => ['US/Pacific', 'America/Los_Angeles'],
    'an old name without an area' => ['Japan', 'Asia/Tokyo'],
    'an offset with a name' => ['Etc/GMT-7', 'Etc/GMT-7'],
    'three letters with one meaning' => ['CET', 'Europe/Brussels'],
    'a place newer than ICU' => ['America/Coyhaique', 'America/Coyhaique'],
    'no such place' => ['Asia/Hanoi', null],
    'letters that mean several places' => ['CST', null],
    'not as it is written' => ['asia/saigon', null],
    'an offset' => ['+07:00', null],
    'an offset from a name' => ['GMT+7', null],
    'the name ICU has for none' => ['Etc/Unknown', null],
    'a name only ICU has' => ['SystemV/EST5', null],
    'nothing' => ['', null],
    'a NUL after a name' => ["Asia/Saigon\0", null],
    'a line break after a name' => ["Asia/Saigon\n", null],
    // Files beside the time zones, which PHP lists as time zones where it reads those of the system.
    'a file' => ['leapseconds', null],
    'another file' => ['tzdata.zi', null],
])->group('auth');

it('counts summer time in the time zones with a name of three letters', function (string $name, int $hoursInJuly) {
    $zone = new DateTimeZone((string) SprintBurndown::timezone($name));

    expect($zone->getOffset(new DateTime('2026-07-15T12:00:00Z')) / 3600)->toBe($hoursInJuly);
})->with([
    ['CET', 2], ['MET', 2], ['EET', 3], ['WET', 1], ['EST', -5], ['MST', -7], ['HST', -10], ['PRC', 8], ['ROC', 8], ['ROK', 9], ['UCT', 0], ['UTC', 0], ['GMT', 0],
])->group('auth');

it('refuses a time zone that is none', function (string $query) {
    burnGet(burnWorld(), "?{$query}")->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['timezone']]]]);
})->with(['unknown' => ['timezone=Asia/Hanoi'], 'an offset' => ['timezone=%2B07:00'], 'empty' => ['timezone='], 'a list' => ['timezone[]=UTC'], 'SQL' => ["timezone=UTC'%3B--"], 'several places' => ['timezone=CST'], 'a NUL inside' => ['timezone=Asia/Saigon%00x'], 'a file' => ['timezone=leapseconds']])->group('auth');
