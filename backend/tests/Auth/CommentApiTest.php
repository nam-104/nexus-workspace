<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Work\Infrastructure\Services\CommentHtml;
use App\Shared\Infrastructure\Cache\TenantCache;
use App\Shared\Security\Sanitization\SafeMarkdown;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\RedisFixture;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\XssPayloads;

// Task P3-06, steps 6.3 and 6.4: comments on tasks and projects (list, write, reply, mention, change, delete), over HTTP as people with a
// phone token, so the middleware, the validation, the scope and the roles all count. Expectations are typed in.

const CMT_MISSING = '0198a1c2-0000-7000-8000-0000000000fe';

const CMT_GRANTS = ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT', 'comment.create' => 'TENANT'];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function cmtCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * @param  array<string, string>  $grants
 * @return array{user: string, tu: string, token: string}
 */
function cmtPerson(string $tenant, array $grants = CMT_GRANTS): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/**
 * Projects P (ACTIVE), A (ARCHIVED) and G (deleted) of one workspace, with tasks P1 (made by mem), P2 (made by mgr), Pd (deleted), A1, G1.
 *
 * People: mgr MANAGER, mem and mem2 MEMBER, vie VIEWER of all three; own OWNER of the workspace; out in nothing; solo
 * (task.view OWN) MEMBER of P; see (views at TENANT) in nothing; mod (views at TENANT, comment.moderate only) in nothing;
 * mute (views, no comment.create) MEMBER; adm (views and updates at TENANT) VIEWER of P.
 *
 * @return array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}
 */
function cmtWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = [
        'P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'),
        'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'ACTIVE'),
        'G' => Fx::project($tenant, $ws, 'G', 'ACTIVE'),
    ];
    $views = ['task.view' => 'TENANT', 'project.view' => 'TENANT'];
    $who = [];
    foreach (['mgr', 'mem', 'mem2', 'vie', 'own', 'out'] as $name) {
        $who[$name] = cmtPerson($tenant);
    }
    $who['solo'] = cmtPerson($tenant, ['task.view' => 'OWN'] + CMT_GRANTS);
    $who['see'] = cmtPerson($tenant, $views + CMT_GRANTS);
    $who['mod'] = cmtPerson($tenant, $views + ['comment.moderate' => 'TENANT']);
    $who['mute'] = cmtPerson($tenant, array_diff_key(CMT_GRANTS, ['comment.create' => 1]));
    $who['adm'] = cmtPerson($tenant, $views + ['task.update' => 'TENANT', 'project.update' => 'TENANT'] + CMT_GRANTS);

    Fx::workspaceMember($tenant, $ws, $who['own']['tu'], 'OWNER');
    foreach ($p as $id) {
        foreach (['mgr' => 'MANAGER', 'mem' => 'MEMBER', 'mem2' => 'MEMBER', 'vie' => 'VIEWER', 'mute' => 'MEMBER'] as $name => $role) {
            Fx::projectMember($tenant, $id, $who[$name]['tu'], $role);
        }
    }
    Fx::projectMember($tenant, $p['P'], $who['solo']['tu'], 'MEMBER');
    Fx::projectMember($tenant, $p['P'], $who['adm']['tu'], 'VIEWER');

    $t = [
        'P1' => Fx::task($tenant, $p['P'], ['created_by' => $who['mem']['user']]),
        'P2' => Fx::task($tenant, $p['P'], ['created_by' => $who['mgr']['user']]),
        'Pd' => Fx::task($tenant, $p['P'], ['created_by' => $who['mem']['user'], 'deleted_at' => now()]),
        'A1' => Fx::task($tenant, $p['A'], ['created_by' => $who['mem']['user']]),
        'G1' => Fx::task($tenant, $p['G'], ['created_by' => $who['mem']['user']]),
    ];
    Fx::db()->table('projects')->where('id', $p['G'])->update(['deleted_at' => now()]);

    return compact('tenant', 'p', 't', 'who');
}

/** @return object{body: string, deleted_at: string|null, edited_at: string|null, created_by: string|null, task_id: string|null, parent_comment_id: string|null} */
function cmtRow(string $id): object
{
    /** @var object{body: string, deleted_at: string|null, edited_at: string|null, created_by: string|null, task_id: string|null, parent_comment_id: string|null} */
    return Fx::db()->table('comments')->where('id', $id)->sole();
}

/** @return list<string> */
function cmtActions(string $id): array
{
    return array_values(array_map('strval', Fx::db()->table('audit_logs')->where('resource_type', 'comment')->where('resource_id', $id)->orderBy('created_at')->pluck('action')->all()));
}

/** @return list<string> the memberships mentioned by a comment, sorted */
function cmtMentions(string $id): array
{
    return cmtSorted(array_values(array_map('strval', Fx::db()->table('comment_mentions')->where('comment_id', $id)->pluck('tenant_user_id')->all())));
}

/**
 * @param  list<string>  $ids
 * @return list<string>
 */
function cmtSorted(array $ids): array
{
    sort($ids);

    return $ids;
}

// --- Write -----------------------------------------------------------------------------------------------------

it('writes a comment on a task and on a project, as Markdown and as safe HTML, with its writer', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $name = (string) User::query()->whereKey($mem['user'])->value('full_name');

    foreach (["tasks/{$w['t']['P1']}" => $w['t']['P1'], "projects/{$w['p']['P']}" => null] as $on => $task) {
        $response = cmtCall($mem['token'], $w['tenant'], 'POST', "/api/v1/{$on}/comments", ['body' => 'Works on **iOS** <b>now</b>']);
        $id = (string) $response->assertCreated()->json('data.id');

        expect(array_diff_key((array) $response->json('data'), ['id' => 1, 'created_at' => 1]))->toBe([
            'project_id' => $w['p']['P'], 'task_id' => $task, 'parent_id' => null,
            'body' => 'Works on **iOS** <b>now</b>', 'body_html' => "<p>Works on <strong>iOS</strong> &lt;b&gt;now&lt;/b&gt;</p>\n",
            'mentions' => [], 'author' => ['id' => $mem['user'], 'full_name' => $name], 'attachments' => [], 'reply_count' => 0, 'edited_at' => null, 'deleted_at' => null,
        ])->and([cmtRow($id)->created_by, cmtRow($id)->task_id, cmtRow($id)->body])->toBe([$mem['user'], $task, 'Works on **iOS** <b>now</b>']);
    }
})->group('auth');

it('lets those write who see the place and do more than look there', function (string $name, int $task, int $project) {
    $w = cmtWorld();
    $token = $w['who'][$name]['token'];

    expect([
        cmtCall($token, $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P2']}/comments", ['body' => 'x'])->getStatusCode(),
        cmtCall($token, $w['tenant'], 'POST', "/api/v1/projects/{$w['p']['P']}/comments", ['body' => 'x'])->getStatusCode(),
    ])->toBe([$task, $project])
        ->and(Fx::db()->table('comments')->count())->toBe(count(array_filter([$task, $project], fn (int $status) => $status === 201)));
})->with([
    'manager' => ['mgr', 201, 201],
    'member' => ['mem', 201, 201],
    'viewer' => ['vie', 403, 403],
    'owner of the workspace' => ['own', 201, 201],
    'outside the project' => ['out', 403, 403],
    'OWN scope, a task of another' => ['solo', 403, 201],
    'sees the whole tenant' => ['see', 201, 201],
    'without comment.create' => ['mute', 403, 403],
    'moderates only' => ['mod', 403, 403],
    'viewer who may change every task and project' => ['adm', 201, 201],
])->group('auth', 'scope', 'rbac');

it('answers 404 on a task or project that is gone and 409 on an archived project', function () {
    $w = cmtWorld();
    $mgr = $w['who']['mgr']['token'];

    foreach (["tasks/{$w['t']['Pd']}", "tasks/{$w['t']['G1']}", "projects/{$w['p']['G']}", 'tasks/'.CMT_MISSING, 'projects/'.CMT_MISSING] as $on) {
        cmtCall($mgr, $w['tenant'], 'GET', "/api/v1/{$on}/comments")->assertNotFound();
        cmtCall($mgr, $w['tenant'], 'POST', "/api/v1/{$on}/comments", ['body' => 'x'])->assertNotFound();
    }
    foreach (["tasks/{$w['t']['A1']}", "projects/{$w['p']['A']}"] as $on) {
        cmtCall($mgr, $w['tenant'], 'GET', "/api/v1/{$on}/comments")->assertOk();
        cmtCall($mgr, $w['tenant'], 'POST', "/api/v1/{$on}/comments", ['body' => 'x'])->assertConflict()->assertJsonPath('error.code', 'project_archived');
    }
    expect(Fx::db()->table('comments')->count())->toBe(0);
})->group('auth');

it('refuses a text that is empty, too long, not text or that the database cannot hold', function (mixed $body) {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $mem['user']]);

    foreach ([['POST', "tasks/{$w['t']['P1']}/comments"], ['PATCH', "comments/{$id}"]] as [$method, $uri]) {
        $response = cmtCall($mem['token'], $w['tenant'], $method, "/api/v1/{$uri}", $body === 'left out' ? [] : ['body' => $body]);
        expect($response->assertUnprocessable()->json('error.details.fields'))->toHaveKey('body');
    }
    expect(cmtRow($id)->body)->toBe('A comment');
})->with([
    'left out' => ['left out'],
    'null' => [null],
    'empty' => [''],
    'spaces and new lines' => [" \n\t "],
    'a list' => [['x']],
    'a number' => [5],
    'a NUL' => ["a\0b"],
    'a NUL at the end of a line' => ["a\n\0b"],
    'one character too many' => [str_repeat('ế', 10001)],
])->group('auth', 'sec');

it('takes the longest text and any other character', function () {
    $w = cmtWorld();
    foreach ([str_repeat('ế', 10000), "a\x01b\u{202E}c\u{FDD0}\nd 👩‍👩‍👧"] as $body) {
        $response = cmtCall($w['who']['mem']['token'], $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P1']}/comments", ['body' => $body])->assertCreated();
        expect($response->json('data.body'))->toBe($body);
    }
})->group('auth');

it('refuses a body that is not UTF-8 instead of failing on it', function () {
    $w = cmtWorld();
    // A form can carry such bytes, JSON cannot.
    Http::upload("/api/v1/tasks/{$w['t']['P1']}/comments", ['Authorization' => 'Bearer '.$w['who']['mem']['token'], 'X-Tenant-ID' => $w['tenant']], ['body' => "a\xFFb"], '')
        ->assertUnprocessable();
    expect(Fx::db()->table('comments')->count())->toBe(0);
})->group('auth', 'sec');

it('gives no text that tries to run a script a way out', function () {
    $w = cmtWorld();
    $n = 0;
    foreach (XssPayloads::all() as $name => $payload) {
        if (trim($payload) === '' || str_contains($payload, "\0")) {
            continue;
        }
        $n++;
        Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'body' => $payload]);
    }
    expect($n)->toBeGreaterThan(150);

    $seen = 0;
    foreach ([1, 2] as $page) {
        foreach ((array) cmtCall($w['who']['mem']['token'], $w['tenant'], 'GET', "/api/v1/tasks/{$w['t']['P1']}/comments?per_page=100&page={$page}")->assertOk()->json('data') as $comment) {
            $seen++;
            // Only bare elements of the list, and links of one exact shape to http, https or mailto.
            $left = preg_replace('~</?(?:p|strong|em|del|code|pre|blockquote|ul|ol|li)>|<br ?/?>|<li value="\d+">|<a href="(?:https?:|mailto:)[^"<>]*" rel="noopener noreferrer nofollow" target="_blank">|</a>|<a rel="noopener noreferrer nofollow" target="_blank">~', '', $comment['body_html']);
            expect($left)->not->toContain('<');
        }
    }
    expect($seen)->toBe($n);
})->group('auth', 'sec');

it('lets a viewer write only by what reaches further than their role: the workspace, or changing everything of that kind', function (array $grants, bool $owns, int $task, int $project) {
    $w = cmtWorld();
    $viewer = cmtPerson($w['tenant'], $grants + CMT_GRANTS);
    Fx::projectMember($w['tenant'], $w['p']['P'], $viewer['tu'], 'VIEWER');
    if ($owns) {
        Fx::workspaceMember($w['tenant'], (string) Fx::db()->table('projects')->where('id', $w['p']['P'])->value('workspace_id'), $viewer['tu'], 'OWNER');
    }

    expect([
        cmtCall($viewer['token'], $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P1']}/comments", ['body' => 'x'])->getStatusCode(),
        cmtCall($viewer['token'], $w['tenant'], 'POST', "/api/v1/projects/{$w['p']['P']}/comments", ['body' => 'x'])->getStatusCode(),
    ])->toBe([$task, $project]);
})->with([
    'owner of the workspace' => [[], true, 201, 201],
    'changes every task' => [['task.update' => 'TENANT'], false, 201, 403],
    'changes every project' => [['project.update' => 'TENANT'], false, 403, 201],
    'changes the tasks and projects they are in' => [['task.update' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT'], false, 403, 403],
    'sees every task and project' => [['task.view' => 'TENANT', 'project.view' => 'TENANT'], false, 403, 403],
])->group('auth', 'rbac', 'scope');

// --- Replies ---------------------------------------------------------------------------------------------------

it('replies one level deep, only to a live comment of the same place', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $p = $w['p']['P'];
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $root = Fx::comment($w['tenant'], $p, ['task_id' => $w['t']['P1']]);

    $reply = (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'r', 'parent_id' => strtoupper($root)])->assertCreated()->assertJsonPath('data.parent_id', $root)->json('data.id');

    $other = Fx::tenant();
    $wrong = [
        'a reply' => $reply,
        'on another task' => Fx::comment($w['tenant'], $p, ['task_id' => $w['t']['P2']]),
        'on the project' => Fx::comment($w['tenant'], $p),
        'of another project' => Fx::comment($w['tenant'], $w['p']['A'], ['task_id' => $w['t']['A1']]),
        'deleted' => Fx::comment($w['tenant'], $p, ['task_id' => $w['t']['P1'], 'deleted_at' => now()]),
        'of another tenant' => Fx::comment($other, Fx::project($other, Fx::workspace($other))),
        'missing' => CMT_MISSING,
    ];
    foreach ($wrong as $parent) {
        cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'r', 'parent_id' => $parent])->assertUnprocessable()->assertJsonPath('error.code', 'comment_parent_invalid');
    }
    // And the other way round: a comment of a task is no parent on the project.
    cmtCall($mem['token'], $w['tenant'], 'POST', "/api/v1/projects/{$p}/comments", ['body' => 'r', 'parent_id' => $root])->assertUnprocessable()->assertJsonPath('error.code', 'comment_parent_invalid');
    cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'r', 'parent_id' => 'x'])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
})->group('auth', 'tenant');

// --- List ------------------------------------------------------------------------------------------------------

it('lists the comments of one place with the number of live replies, and the replies apart', function () {
    $w = cmtWorld();
    $p = $w['p']['P'];
    $make = fn (string $body, int $minute, array $columns = []) => Fx::comment($w['tenant'], $p, ['task_id' => $w['t']['P1'], 'body' => $body, 'created_at' => "2026-12-01 10:0{$minute}:00+00", ...$columns]);
    $a = $make('a', 1);
    $b = $make('b', 2);
    $make('a1', 3, ['parent_comment_id' => $a]);
    $make('a2', 4, ['parent_comment_id' => $a]);
    $make('a3 gone', 5, ['parent_comment_id' => $a, 'deleted_at' => now()]);
    $c = $make('c secret', 6, ['deleted_at' => now(), 'created_by' => $w['who']['mem']['user']]);
    $make('c1', 7, ['parent_comment_id' => $c]);
    $d = $make('d secret', 8, ['deleted_at' => now()]);
    $make('d1 gone', 9, ['parent_comment_id' => $d, 'deleted_at' => now()]);
    Fx::comment($w['tenant'], $p, ['body' => 'on the project']);
    Fx::comment($w['tenant'], $p, ['task_id' => $w['t']['P2'], 'body' => 'on P2']);

    $get = fn (string $query = '', ?string $on = null) => cmtCall($w['who']['vie']['token'], $w['tenant'], 'GET', '/api/v1/'.($on ?? "tasks/{$w['t']['P1']}").'/comments'.$query);
    $short = fn (TestResponse $response) => array_map(fn (array $row) => [$row['body'], $row['reply_count']], (array) $response->assertOk()->json('data'));

    $list = $get();
    expect($short($list))->toBe([['a', 2], ['b', 0], [null, 1]])
        ->and($list->json('meta'))->toBe(['current_page' => 1, 'per_page' => 20, 'total' => 3])
        ->and($list->json('data.2.body_html'))->toBeNull()
        ->and($list->json('data.2.deleted_at'))->toBeString()
        ->and(preg_match('/secret|gone/', (string) $list->getContent()))->toBe(0)
        ->and($short($get('?sort=-created_at&per_page=2')))->toBe([[null, 1], ['b', 0]])
        ->and($short($get("?filter[parent_id]={$a}")))->toBe([['a1', 0], ['a2', 0]])
        ->and($short($get("?filter[parent_id]={$c}")))->toBe([['c1', 0]])
        ->and($short($get("?filter[parent_id]={$b}")))->toBe([])
        ->and($short($get(on: "projects/{$p}")))->toBe([['on the project', 0]])
        ->and($short($get("?filter[parent_id]={$a}", "projects/{$p}")))->toBe([])
        ->and($short($get("?filter[parent_id]={$a}", "tasks/{$w['t']['P2']}")))->toBe([]);

    foreach (['?filter[parent_id]=x', '?filter[parent_id]=', '?filter[parent_id][]=x', '?filter=x', '?filter[body]=x', '?sort=body', '?page=0'] as $bad) {
        expect([$bad, $get($bad)->getStatusCode()])->toBe([$bad, 422]);
    }
})->group('auth');

it('keeps the order of comments written within the same second, both ways and over pages', function () {
    $w = cmtWorld();
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $second = now()->startOfSecond();
    try {
        foreach (['a' => 100, 'b' => 200, 'c' => 300] as $body => $milliseconds) {
            Carbon::setTestNow($second->copy()->addMilliseconds($milliseconds));
            cmtCall($w['who']['mem']['token'], $w['tenant'], 'POST', $uri, ['body' => $body])->assertCreated();
        }
    } finally {
        Carbon::setTestNow();
    }
    $bodies = fn (string $query) => array_column((array) cmtCall($w['who']['mem']['token'], $w['tenant'], 'GET', $uri.$query)->assertOk()->json('data'), 'body');

    expect($bodies(''))->toBe(['a', 'b', 'c'])
        ->and($bodies('?sort=-created_at'))->toBe(['c', 'b', 'a'])
        ->and($bodies('?sort=-created_at&per_page=1&page=2'))->toBe(['b']);
})->group('auth');

it('shows the comments to who sees the task or the project, and to nobody else', function (string $name, int $mine, int $others, int $project) {
    $w = cmtWorld();
    if ($name === 'solo') {
        Fx::db()->table('tasks')->where('id', $w['t']['P1'])->update(['assignee_tenant_user_id' => $w['who']['solo']['tu']]);
    }
    $get = fn (string $on) => cmtCall($w['who'][$name]['token'], $w['tenant'], 'GET', "/api/v1/{$on}/comments")->getStatusCode();

    expect([$get("tasks/{$w['t']['P1']}"), $get("tasks/{$w['t']['P2']}"), $get("projects/{$w['p']['P']}")])->toBe([$mine, $others, $project]);
})->with([
    'viewer' => ['vie', 200, 200, 200],
    'member' => ['mem', 200, 200, 200],
    'outside' => ['out', 403, 403, 403],
    'OWN scope' => ['solo', 200, 403, 200],
    'without comment.create' => ['mute', 200, 200, 200],
    'owner of the workspace' => ['own', 200, 200, 200],
])->group('auth', 'scope');

it('reads a page in the same number of statements, however many comments, writers and people mentioned', function () {
    $w = cmtWorld();
    $count = function () use ($w): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        cmtCall($w['who']['mgr']['token'], $w['tenant'], 'GET', "/api/v1/tasks/{$w['t']['P1']}/comments?per_page=100")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $add = function (int $i, string $by) use ($w): void {
        $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'body' => "c{$i} @{{$w['who'][$by]['user']}}", 'created_by' => $w['who']['mem']['user']]);
        Fx::commentMention($w['tenant'], $id, $w['who'][$by]['tu']);
    };
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    try {
        $add(0, 'mem');
        $count(); // warms the permissions
        $one = $count();
        foreach (range(1, 40) as $i) {
            $add($i, ['mgr', 'mem', 'mem2', 'own', 'see'][$i % 5]);
        }
        $many = $count();
    } finally {
        Carbon::setTestNow();
    }

    expect($one)->toBeGreaterThan(3)->and($many)->toBe($one);
})->group('auth');

// --- Change ----------------------------------------------------------------------------------------------------

it('changes the text of the writer, says when, and writes nothing when it is the same', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $id = (string) cmtCall($mem['token'], $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P1']}/comments", ['body' => 'first secret'])->json('data.id');

    cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'first secret'])->assertOk()->assertJsonPath('data.edited_at', null);
    expect(cmtActions($id))->toBe(['comment.created']);

    $changed = cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => '*second* secret'])->assertOk();
    expect($changed->json('data.body_html'))->toBe("<p><em>second</em> secret</p>\n")
        ->and($changed->json('data.edited_at'))->not->toBeNull()
        ->and(cmtRow($id)->body)->toBe('*second* secret')
        ->and(cmtActions($id))->toBe(['comment.created', 'comment.updated']);

    cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'x', 'parent_id' => CMT_MISSING])->assertUnprocessable();
    cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$id}")->assertNoContent();

    // Who did what, where, and never what it said.
    $log = Fx::db()->table('audit_logs')->where('resource_id', $id)->orderBy('created_at')->get();
    expect($log->pluck('action')->all())->toBe(['comment.created', 'comment.updated', 'comment.deleted'])
        ->and($log->pluck('actor_id')->unique()->values()->all())->toBe([$mem['user']])
        ->and($log->toJson())->not->toContain('secret')->toContain($w['t']['P1']);
})->group('auth');

it('lets nobody but the writer change a comment, and only while they may write there', function (string $name, int $status) {
    $w = cmtWorld();
    $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $w['who']['mem']['user']]);

    expect(cmtCall($w['who'][$name]['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'x'])->getStatusCode())->toBe($status)
        ->and(cmtRow($id)->body)->toBe($status === 200 ? 'x' : 'A comment');
})->with([
    'the writer' => ['mem', 200],
    'another member' => ['mem2', 403],
    'the manager' => ['mgr', 403],
    'the owner of the workspace' => ['own', 403],
    'a moderator' => ['mod', 403],
    'who may change every task' => ['adm', 403],
])->group('auth', 'rbac');

it('takes changing and deleting away from a writer who only looks, has left or lost comment.create', function (string $what, int $patch, int $delete) {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P2'], 'created_by' => $mem['user']]);
    $membership = Fx::db()->table('project_members')->where('project_id', $w['p']['P'])->where('tenant_user_id', $mem['tu']);
    match ($what) {
        'viewer' => $membership->update(['role' => 'VIEWER']),
        'left' => $membership->delete(),
        default => $mem = $w['who']['mute'],
    };
    if ($what === 'muted') {
        Fx::db()->table('comments')->where('id', $id)->update(['created_by' => $mem['user']]);
    }

    expect([
        cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'x'])->getStatusCode(),
        cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$id}")->getStatusCode(),
    ])->toBe([$patch, $delete])->and(cmtRow($id)->deleted_at)->toBeNull();
})->with([
    'became a viewer' => ['viewer', 403, 403],
    'left the project' => ['left', 403, 403],
    'lost comment.create' => ['muted', 403, 403],
])->group('auth', 'rbac', 'scope');

// --- Delete ----------------------------------------------------------------------------------------------------

it('lets the writer, who runs the project and a moderator delete a comment', function (string $name, int $status) {
    $w = cmtWorld();
    foreach ([['task_id' => $w['t']['P1']], []] as $on) {
        $id = Fx::comment($w['tenant'], $w['p']['P'], ['created_by' => $w['who']['mem']['user'], ...$on]);

        expect(cmtCall($w['who'][$name]['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$id}")->getStatusCode())->toBe($status)
            ->and(cmtRow($id)->deleted_at === null)->toBe($status !== 204);
    }
})->with([
    'the writer' => ['mem', 204],
    'another member' => ['mem2', 403],
    'the viewer' => ['vie', 403],
    'the manager' => ['mgr', 204],
    'the owner of the workspace' => ['own', 204],
    'a moderator' => ['mod', 204],
    'outside' => ['out', 403],
    'who only sees the tenant' => ['see', 403],
    'who may change every task, without comment.moderate' => ['adm', 403],
])->group('auth', 'rbac');

it('does not let a moderator reach a comment they do not see', function () {
    $w = cmtWorld();
    $blind = cmtPerson($w['tenant'], ['comment.moderate' => 'TENANT', 'task.view' => 'PARTICIPANT']);
    $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1']]);

    cmtCall($blind['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$id}")->assertForbidden();
    expect(cmtRow($id)->deleted_at)->toBeNull();
})->group('auth', 'scope', 'sec');

it('keeps the place of a deleted comment while it has replies, without what it said, and no longer', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $root = (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'secret'])->json('data.id');
    $reply = (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'r', 'parent_id' => $root])->json('data.id');

    cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$root}")->assertNoContent();
    $list = cmtCall($mem['token'], $w['tenant'], 'GET', $uri);
    expect([$list->json('meta.total'), $list->json('data.0.id'), $list->json('data.0.body'), $list->json('data.0.body_html')])->toBe([1, $root, null, null])
        ->and((string) $list->getContent())->not->toContain('secret');

    // It takes nothing more: no change, no second delete, no reply.
    cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$root}", ['body' => 'x'])->assertNotFound();
    cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$root}")->assertNotFound();
    cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'r', 'parent_id' => $root])->assertUnprocessable()->assertJsonPath('error.code', 'comment_parent_invalid');

    cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$reply}")->assertNoContent();
    cmtCall($mem['token'], $w['tenant'], 'GET', $uri)->assertJsonPath('meta.total', 0);
})->group('auth');

it('changes and deletes nothing in an archived project, nor where the task or the project is gone', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $on = fn (string $project, ?string $task) => Fx::comment($w['tenant'], $w['p'][$project], ['task_id' => $task === null ? null : $w['t'][$task], 'created_by' => $mem['user']]);
    $cases = [[$on('A', 'A1'), 409], [$on('A', null), 409], [$on('P', 'Pd'), 404], [$on('G', 'G1'), 404], [$on('G', null), 404]];

    foreach ($cases as [$id, $status]) {
        foreach ([['PATCH', ['body' => 'x']], ['DELETE', []]] as [$method, $body]) {
            $response = cmtCall($mem['token'], $w['tenant'], $method, "/api/v1/comments/{$id}", $body);
            expect([$response->getStatusCode(), $response->json('error.code')])->toBe([$status, $status === 409 ? 'project_archived' : 'not_found']);
        }
        expect([cmtRow($id)->body, cmtRow($id)->deleted_at])->toBe(['A comment', null]);
    }
})->group('auth');

it('shows a comment whose writer is gone, without a name', function () {
    $w = cmtWorld();
    Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => null]);

    cmtCall($w['who']['mem']['token'], $w['tenant'], 'GET', "/api/v1/tasks/{$w['t']['P1']}/comments")->assertOk()->assertJsonPath('data.0.author', null)->assertJsonPath('data.0.body', 'A comment');
})->group('auth');

// --- Mentions --------------------------------------------------------------------------------------------------

it('mentions people by their id and shows their names, also a new one, though the HTML is cached', function () {
    RedisFixture::useRealCache();
    $w = cmtWorld();
    [$mem, $mgr, $own] = [$w['who']['mem'], $w['who']['mgr'], $w['who']['own']];
    Fx::db()->table('users')->where('id', $mgr['user'])->update(['full_name' => 'Ann <b>']);
    Fx::db()->table('users')->where('id', $own['user'])->update(['full_name' => 'Owen']);
    $body = "@{{$own['user']}} and **@{{$mgr['user']}}**, @{{$own['user']}}";
    $tag = fn (string $id, string $name) => "<bdi class=\"mention\" data-user-id=\"{$id}\">@{$name}</bdi>";

    foreach (["tasks/{$w['t']['P1']}", "projects/{$w['p']['P']}"] as $on) {
        $made = cmtCall($mem['token'], $w['tenant'], 'POST', "/api/v1/{$on}/comments", ['body' => $body])->assertCreated();
        expect($made->json('data.body'))->toBe($body)
            ->and($made->json('data.mentions'))->toBe([['id' => $own['user'], 'full_name' => 'Owen'], ['id' => $mgr['user'], 'full_name' => 'Ann <b>']])
            ->and($made->json('data.body_html'))->toBe("<p>{$tag($own['user'], 'Owen')} and <strong>{$tag($mgr['user'], 'Ann &lt;b&gt;')}</strong>, {$tag($own['user'], 'Owen')}</p>\n")
            ->and(cmtMentions((string) $made->json('data.id')))->toBe(cmtSorted([$own['tu'], $mgr['tu']]));
    }

    Fx::db()->table('users')->where('id', $own['user'])->update(['full_name' => 'Olga']);
    $read = cmtCall($mem['token'], $w['tenant'], 'GET', "/api/v1/tasks/{$w['t']['P1']}/comments");
    expect($read->json('data.0.mentions.0.full_name'))->toBe('Olga')
        ->and((string) $read->json('data.0.body_html'))->toContain('@Olga')
        ->and(str_contains((string) $read->getContent(), 'Owen'))->toBeFalse();
})->group('auth', 'redis');

it('lets only active members of the project and owners of its workspace be mentioned, and says the same of all others', function (string $name, bool $allowed) {
    $w = cmtWorld();
    $w['who']['elsewhere'] = cmtWorld()['who']['mem'];
    $w['who']['nobody'] = ['user' => CMT_MISSING, 'tu' => '', 'token' => ''];
    $w['who']['gone'] = cmtPerson($w['tenant']);
    Fx::projectMember($w['tenant'], $w['p']['P'], $w['who']['gone']['tu'], 'MEMBER');
    $w['who']['exowner'] = cmtPerson($w['tenant']);
    $workspace = (string) Fx::db()->table('projects')->where('id', $w['p']['P'])->value('workspace_id');
    Fx::workspaceMember($w['tenant'], $workspace, $w['who']['exowner']['tu'], 'OWNER');
    Fx::db()->table('tenant_users')->whereIn('id', [$w['who']['gone']['tu'], $w['who']['exowner']['tu']])->update(['status' => 'SUSPENDED']);
    // Removed from the tenant, with the status and the rows of the project and the workspace as they were.
    foreach (['left', 'exleft'] as $removed) {
        $w['who'][$removed] = cmtPerson($w['tenant']);
        $removed === 'left' ? Fx::projectMember($w['tenant'], $w['p']['P'], $w['who'][$removed]['tu'], 'MEMBER') : Fx::workspaceMember($w['tenant'], $workspace, $w['who'][$removed]['tu'], 'OWNER');
        Fx::db()->table('tenant_users')->where('id', $w['who'][$removed]['tu'])->update(['deleted_at' => now()]);
    }
    $w['who']['wsmember'] = cmtPerson($w['tenant']);
    Fx::workspaceMember($w['tenant'], $workspace, $w['who']['wsmember']['tu'], 'MEMBER');
    $user = $w['who'][$name]['user'];
    $mgr = $w['who']['mgr'];
    $kept = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $mgr['user']]);

    foreach ([['POST', "tasks/{$w['t']['P1']}/comments"], ['POST', "projects/{$w['p']['P']}/comments"], ['PATCH', "comments/{$kept}"]] as [$method, $uri]) {
        $response = cmtCall($mgr['token'], $w['tenant'], $method, "/api/v1/{$uri}", ['body' => "@{{$user}} @{{$mgr['user']}}"]);
        if ($allowed) {
            expect($response->getStatusCode())->toBe($method === 'POST' ? 201 : 200);
        } else {
            $response->assertUnprocessable();
            expect($response->json('error.code'))->toBe('comment_mention_invalid')->and($response->json('error.details'))->toBe(['user_ids' => [$user]]);
        }
    }
    // Refused, nothing is kept: no comment, no change, no one of the mentions.
    expect(Fx::db()->table('comments')->where('tenant_id', $w['tenant'])->count())->toBe($allowed ? 3 : 1)
        ->and(Fx::db()->table('comment_mentions')->where('tenant_id', $w['tenant'])->count())->toBe($allowed ? ($name === 'mgr' ? 3 : 6) : 0)
        ->and(cmtRow($kept)->body === 'A comment')->toBe(! $allowed);
})->with([
    'manager, themselves' => ['mgr', true],
    'member' => ['mem', true],
    'viewer' => ['vie', true],
    'owner of the workspace' => ['own', true],
    'member of the workspace only' => ['wsmember', false],
    'in the tenant only' => ['out', false],
    'sees the whole tenant but is no member' => ['see', false],
    'suspended member' => ['gone', false],
    'suspended owner' => ['exowner', false],
    'removed member' => ['left', false],
    'removed owner' => ['exleft', false],
    'in another tenant' => ['elsewhere', false],
    'nobody' => ['nobody', false],
])->group('auth', 'tenant');

it('follows the text when it changes, and asks only about the people added', function () {
    $w = cmtWorld();
    [$mem, $mem2, $mgr, $vie] = [$w['who']['mem'], $w['who']['mem2'], $w['who']['mgr'], $w['who']['vie']];
    $id = (string) cmtCall($mem['token'], $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P1']}/comments", ['body' => "@{{$mem2['user']}} @{{$mgr['user']}}"])->assertCreated()->json('data.id');
    $since = Fx::db()->table('comment_mentions')->where('comment_id', $id)->where('tenant_user_id', $mem2['tu'])->value('created_at');
    Fx::db()->table('project_members')->where('project_id', $w['p']['P'])->where('tenant_user_id', $mem2['tu'])->delete();
    $change = fn (string $body) => cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => $body]);

    // mem2 has left: still named where they were mentioned, and the text can still be corrected.
    $changed = $change("Hi @{{$mem2['user']}} @{{$vie['user']}}")->assertOk();
    expect(array_column((array) $changed->json('data.mentions'), 'id'))->toBe([$mem2['user'], $vie['user']])
        ->and(cmtMentions($id))->toBe(cmtSorted([$mem2['tu'], $vie['tu']]))
        ->and(Fx::db()->table('comment_mentions')->where('comment_id', $id)->where('tenant_user_id', $mem2['tu'])->value('created_at'))->toBe($since);

    // Taken out, they cannot come back.
    $change('Hi')->assertOk()->assertJsonPath('data.mentions', []);
    expect(cmtMentions($id))->toBe([]);
    $change("@{{$mem2['user']}}")->assertUnprocessable();
    expect(cmtRow($id)->body)->toBe('Hi');
})->group('auth');

/** @return list<array{user: string, tu: string}> members of a project, who can all be mentioned there */
function cmtCrowd(string $tenant, string $project, int $count): array
{
    return array_map(function () use ($tenant, $project): array {
        $user = Fx::user();
        $tu = Fx::membership($tenant, $user);
        Fx::projectMember($tenant, $project, $tu);

        return ['user' => $user, 'tu' => $tu];
    }, range(1, $count));
}

/** @param  list<array{user: string, tu: string}>  $people */
function cmtNaming(array $people): string
{
    return implode(' ', array_map(fn (array $person) => "@{{$person['user']}}", $people));
}

it('mentions at most 20 people in one comment, on a task and on a project', function (string $on) {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $crowd = cmtCrowd($w['tenant'], $w['p']['P'], 21);
    $uri = $on === 'task' ? "/api/v1/tasks/{$w['t']['P1']}/comments" : "/api/v1/projects/{$w['p']['P']}/comments";
    $post = fn (string $body) => cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => $body]);
    $twenty = array_slice($crowd, 0, 20);

    $post(cmtNaming($crowd))->assertUnprocessable()->assertJsonPath('error.code', 'comment_mentions_too_many')->assertJsonPath('error.details', ['max' => 20]);
    expect(Fx::db()->table('comments')->where('tenant_id', $w['tenant'])->count())->toBe(0);

    // People count, not marks.
    $id = (string) $post(cmtNaming([...$twenty, ...$twenty]))->assertCreated()->json('data.id');
    expect(cmtMentions($id))->toHaveCount(20);

    // One more is refused and changes nothing; one in the place of another is fine.
    $change = fn (string $body) => cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => $body]);
    $change(cmtNaming($crowd))->assertUnprocessable()->assertJsonPath('error.code', 'comment_mentions_too_many');
    expect(cmtMentions($id))->toBe(cmtSorted(array_column($twenty, 'tu')));
    $change(cmtNaming(array_slice($crowd, 1)))->assertOk();
    expect(cmtMentions($id))->toBe(cmtSorted(array_column(array_slice($crowd, 1), 'tu')));
})->with(['task', 'project'])->group('auth');

it('lets a comment from before the limit be corrected, while nobody new is mentioned', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $crowd = cmtCrowd($w['tenant'], $w['p']['P'], 23);
    $old = array_slice($crowd, 0, 22);
    $id = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $mem['user'], 'body' => cmtNaming($old)]);
    foreach ($old as $person) {
        Fx::commentMention($w['tenant'], $id, $person['tu']);
    }
    $change = fn (string $body) => cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => $body]);

    $change('Hi '.cmtNaming($old))->assertOk();
    $change('Hi '.cmtNaming(array_slice($old, 1)))->assertOk();
    expect(cmtMentions($id))->toHaveCount(21);

    // Still 21 with somebody new in the place of another.
    $change(cmtNaming([...array_slice($old, 2), $crowd[22]]))->assertUnprocessable()->assertJsonPath('error.code', 'comment_mentions_too_many');
    expect(cmtMentions($id))->toHaveCount(21);
})->group('auth');

it('goes on naming somebody whose place in the tenant has ended, until the text drops them', function (array $end) {
    $w = cmtWorld();
    [$mem, $mgr] = [$w['who']['mem'], $w['who']['mgr']];
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $id = (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => "@{{$mgr['user']}}"])->assertCreated()->json('data.id');
    Fx::db()->table('tenant_users')->where('id', $mgr['tu'])->update($end);

    $read = cmtCall($mem['token'], $w['tenant'], 'GET', $uri)->assertOk()->assertJsonPath('data.0.mentions.0.id', $mgr['user']);
    expect((string) $read->json('data.0.body_html'))->toContain('class="mention"');

    cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'x'])->assertOk();
    expect(cmtMentions($id))->toBe([]);
})->with([
    'suspended' => [['status' => 'SUSPENDED']],
    'removed' => [['deleted_at' => '2026-12-25 00:00:00+00']],
])->group('auth');

it('forgets the mentions of a deleted comment, and shows none in its place', function () {
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $write = fn (array $more = []) => (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => "@{{$w['who']['mgr']['user']}}"] + $more)->assertCreated()->json('data.id');
    $root = $write();
    $reply = $write(['parent_id' => $root]);

    cmtCall($mem['token'], $w['tenant'], 'DELETE', "/api/v1/comments/{$root}")->assertNoContent();
    expect([cmtMentions($root), cmtMentions($reply)])->toBe([[], [$w['who']['mgr']['tu']]]);
    cmtCall($mem['token'], $w['tenant'], 'GET', $uri)->assertJsonPath('data.0.id', $root)->assertJsonPath('data.0.mentions', [])->assertJsonPath('data.0.body_html', null);
})->group('auth');

it('names nobody for an id that was never allowed as a mention, and each person only in the comments that mention them', function () {
    $w = cmtWorld();
    [$mem, $out, $mgr] = [$w['who']['mem'], $w['who']['out'], $w['who']['mgr']];
    $body = "@{{$out['user']}} @{{$mgr['user']}}";
    $at = fn (int $minute) => ['task_id' => $w['t']['P1'], 'body' => $body, 'created_by' => $mem['user'], 'created_at' => now()->subMinutes($minute)];
    $first = Fx::comment($w['tenant'], $w['p']['P'], $at(2));
    Fx::comment($w['tenant'], $w['p']['P'], $at(1));
    Fx::commentMention($w['tenant'], $first, $mgr['tu']);

    $read = cmtCall($mem['token'], $w['tenant'], 'GET', "/api/v1/tasks/{$w['t']['P1']}/comments");
    expect(array_column((array) $read->json('data.0.mentions'), 'id'))->toBe([$mgr['user']])
        ->and((string) $read->json('data.0.body_html'))->toContain("&#64;{{$out['user']}}")
        ->and($read->json('data.1.mentions'))->toBe([])
        ->and($read->json('data.1.body_html'))->toBe('<p>'.str_replace('@', '&#64;', $body)."</p>\n");
})->group('auth');

it('keeps the names out of the audit log and the text too', function () {
    $w = cmtWorld();
    $mgr = $w['who']['mgr'];
    $id = (string) cmtCall($w['who']['mem']['token'], $w['tenant'], 'POST', "/api/v1/tasks/{$w['t']['P1']}/comments", ['body' => "secret @{{$mgr['user']}}"])->json('data.id');
    $row = (string) json_encode(Fx::db()->table('audit_logs')->where('resource_id', $id)->sole());

    expect($row)->not->toContain('secret')->and($row)->not->toContain($mgr['user'])->and($row)->not->toContain($mgr['tu']);
})->group('auth');

// --- The cache of the HTML -------------------------------------------------------------------------------------

it('keeps the HTML in Redis for a day, by tenant, version of the rules and text, and reads it from there', function () {
    $prefix = RedisFixture::useRealCache();
    $w = cmtWorld();
    $mem = $w['who']['mem'];
    $uri = "/api/v1/tasks/{$w['t']['P1']}/comments";
    $id = (string) cmtCall($mem['token'], $w['tenant'], 'POST', $uri, ['body' => 'cached'])->assertCreated()->json('data.id');

    $entry = "t:{$w['tenant']}:v0:comment_html:v".SafeMarkdown::VERSION.':'.hash('sha256', 'cached');
    expect(RedisFixture::raw($prefix, $entry))->toContain('<p>cached</p>')
        ->and(RedisFixture::ttl($prefix, $entry))->toBeGreaterThan(86000)->toBeLessThanOrEqual(86400);

    // What is there is what is shown: proof that a second read does not make it again.
    cache()->put($entry, '<p>from the cache</p>', 60);
    cmtCall($mem['token'], $w['tenant'], 'GET', $uri)->assertJsonPath('data.0.body_html', '<p>from the cache</p>');
    expect(RedisFixture::raw($prefix, $entry))->toContain('from the cache');

    // Another text is another entry; another tenant with the same text has its own.
    cmtCall($mem['token'], $w['tenant'], 'PATCH', "/api/v1/comments/{$id}", ['body' => 'new'])->assertJsonPath('data.body_html', "<p>new</p>\n");
    $other = cmtWorld();
    cmtCall($other['who']['mem']['token'], $other['tenant'], 'POST', "/api/v1/tasks/{$other['t']['P1']}/comments", ['body' => 'cached'])->assertJsonPath('data.body_html', "<p>cached</p>\n");
})->group('auth', 'tenant', 'redis');

it('makes the HTML of what is missing or broken in the cache, each text under its own comment', function () {
    $prefix = RedisFixture::useRealCache();
    $tenant = Fx::tenant();
    $bodies = array_combine(array_map(fn (int $i) => "id{$i}", range(1, 25)), array_map(fn (int $i) => 'text '.($i % 23), range(1, 25)));

    $html = TenantRun::as($tenant, function () use ($bodies) {
        app(CommentHtml::class)->of(array_slice($bodies, 3, 5));
        app(TenantCache::class)->put(CommentHtml::key('text 9'), ['no', 'text'], 60);

        return app(CommentHtml::class)->of($bodies);
    });

    expect($html)->toBe(array_map(fn (string $body) => "<p>{$body}</p>\n", $bodies))
        ->and(RedisFixture::raw($prefix, "t:{$tenant}:v0:".CommentHtml::key('text 9')))->toContain('<p>text 9</p>');
})->group('tenant', 'redis');
