<?php

use App\Modules\Organization\Application\Positions\ManagePositions;
use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Shared\Exceptions\BusinessException;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-02: the positions of a workspace. On/off permissions (position.*), no data scope: a position belongs to no
// department. Every case goes through the HTTP API, as a person with a phone token.

const POSITIONS_URI = '/api/v1/positions';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function positionCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of a new workspace holding the given position permissions (all four by default), with a phone token.
 *
 * @param  list<string>|null  $permissions  null for all four
 * @return array{0: string, 1: string} tenant, token
 */
function positionPerson(?array $permissions = null, ?string $tenant = null): array
{
    $tenant ??= Fx::tenant();
    $grants = array_fill_keys($permissions ?? ['position.view', 'position.create', 'position.update', 'position.delete'], 'TENANT');

    return [$tenant, ScopeFixtures::token(ScopeFixtures::person($tenant, null, $grants))];
}

it('creates a position with a level, and defaults the level to 1', function () {
    [$tenant, $token] = positionPerson();

    $created = positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Senior developer', 'code' => 'DEV-SR', 'level' => 5])->assertCreated();
    $plain = positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Intern', 'code' => 'INTERN'])->assertCreated();

    expect(array_keys($created->json('data')))->toBe(['id', 'name', 'code', 'level', 'created_at'])
        ->and($created->json('data'))->toMatchArray(['name' => 'Senior developer', 'code' => 'DEV-SR', 'level' => 5])
        ->and($plain->json('data.level'))->toBe(1)
        ->and(Fx::db()->table('positions')->where('id', $created->json('data.id'))->value('tenant_id'))->toBe($tenant);
})->group('auth', 'tenant');

it('refuses bad input with validation_failed', function (array $body) {
    [$tenant, $token] = positionPerson();

    positionCall($token, $tenant, 'POST', POSITIONS_URI, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Fx::db()->table('positions')->count())->toBe(0);
})->with([
    'no name' => [['code' => 'DEV']],
    'no code' => [['name' => 'Developer']],
    'lower-case code' => [['name' => 'Developer', 'code' => 'dev']],
    'code of 51 characters' => [['name' => 'Developer', 'code' => str_repeat('A', 51)]],
    'control character in the name' => [['name' => "De\x00v", 'code' => 'DEV']],
    'name of 256 characters' => [['name' => str_repeat('a', 256), 'code' => 'DEV']],
    'level 0' => [['name' => 'Developer', 'code' => 'DEV', 'level' => 0]],
    'level 100' => [['name' => 'Developer', 'code' => 'DEV', 'level' => 100]],
    'level as text' => [['name' => 'Developer', 'code' => 'DEV', 'level' => '5']],
    'level with a fraction' => [['name' => 'Developer', 'code' => 'DEV', 'level' => 1.5]],
    'level true' => [['name' => 'Developer', 'code' => 'DEV', 'level' => true]],
    'level an array' => [['name' => 'Developer', 'code' => 'DEV', 'level' => [1]]],
])->group('auth', 'tenant', 'sec');

it('answers 409 position_code_taken for a live code, and lets a soft-deleted or another workspace code be used', function () {
    [$tenant, $token] = positionPerson();
    $taken = Fx::position($tenant, 'DEV');
    Fx::position(Fx::tenant(), 'QA');

    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Again', 'code' => 'DEV'])
        ->assertStatus(409)->assertJsonPath('error.code', 'position_code_taken');
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Quality', 'code' => 'QA'])->assertCreated();

    Fx::db()->table('positions')->where('id', $taken)->update(['deleted_at' => now()]);
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Developer again', 'code' => 'DEV'])->assertCreated();
})->group('auth', 'tenant');

it('lists the positions of the workspace only, with filter, sort and pages', function () {
    [$tenant, $token] = positionPerson();
    Fx::position($tenant, 'C-LEAD', 4);
    Fx::position($tenant, 'A-DEV', 2);
    Fx::position($tenant, 'B-INTERN', 1);
    $gone = Fx::position($tenant, 'Z-GONE', 9);
    Fx::db()->table('positions')->where('id', $gone)->update(['deleted_at' => now()]);
    Fx::position(Fx::tenant(), 'OTHER', 3);
    $list = fn (string $query = '') => positionCall($token, $tenant, 'GET', POSITIONS_URI.$query)->assertOk();

    expect($list()->json('data.*.code'))->toBe(['A-DEV', 'B-INTERN', 'C-LEAD'])
        ->and($list()->json('meta.total'))->toBe(3)
        ->and($list('?sort=-level')->json('data.*.code'))->toBe(['C-LEAD', 'A-DEV', 'B-INTERN'])
        ->and($list('?sort=code')->json('data.*.code'))->toBe(['A-DEV', 'B-INTERN', 'C-LEAD'])
        ->and($list('?filter[code]=A-DEV')->json('data.*.code'))->toBe(['A-DEV'])
        ->and($list('?per_page=2&page=2')->json('data.*.code'))->toBe(['C-LEAD'])
        ->and($list('?per_page=500')->json('meta.per_page'))->toBe(100);
    positionCall($token, $tenant, 'GET', POSITIONS_URI.'?sort=tenant_id')->assertStatus(422);
    positionCall($token, $tenant, 'GET', POSITIONS_URI.'?filter[level]=1')->assertStatus(422);
})->group('auth', 'tenant');

it('reads the list with a constant number of queries', function () {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    [$tenant, $token] = positionPerson();
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($token, $tenant, &$log): array {
        $before = count($log);
        positionCall($token, $tenant, 'GET', POSITIONS_URI.'?per_page=100')->assertOk();

        return array_slice($log, $before);
    };

    // An empty page skips the select of the rows, so the baseline already has a few.
    Fx::position($tenant, 'FIRST');
    Fx::position($tenant, 'SECOND');
    $queries();
    $few = $queries();
    foreach (range(1, 30) as $i) {
        Fx::position($tenant, "P{$i}", 1 + $i % 9);
    }
    $many = $queries();
    Carbon::setTestNow();

    expect($many)->toBe($few);
})->group('auth', 'tenant');

it('renames a position, changes its code and level, and audits only what changed', function () {
    [$tenant, $token] = positionPerson();
    $id = Fx::position($tenant, 'DEV', 2);

    $response = positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['name' => 'Engineer', 'code' => 'ENG', 'level' => 3])->assertOk();
    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['level' => 4])->assertOk()->assertJsonPath('data.code', 'ENG');

    expect($response->json('data'))->toMatchArray(['id' => $id, 'name' => 'Engineer', 'code' => 'ENG', 'level' => 3]);
    $entries = Fx::db()->table('audit_logs')->where('action', 'position.updated')->orderBy('id')->get()->all();
    expect($entries)->toHaveCount(2)
        ->and(json_decode($entries[0]->old_values, true))->toEqual(['name' => 'Position DEV', 'code' => 'DEV', 'level' => 2])
        ->and(json_decode($entries[0]->new_values, true))->toEqual(['name' => 'Engineer', 'code' => 'ENG', 'level' => 3])
        ->and(json_decode($entries[1]->old_values, true))->toEqual(['level' => 3])
        ->and(json_decode($entries[1]->new_values, true))->toEqual(['level' => 4])
        ->and($entries[1]->resource_id)->toBe($id);
})->group('auth', 'tenant');

it('writes no audit entry for a PATCH that changes nothing', function () {
    [$tenant, $token] = positionPerson();
    $id = Fx::position($tenant, 'DEV', 2);

    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['name' => 'Position DEV', 'code' => 'DEV', 'level' => 2])->assertOk();

    expect(Fx::db()->table('audit_logs')->where('action', 'position.updated')->count())->toBe(0);
})->group('auth', 'tenant');

it('answers 422 for a PATCH with nothing to change or bad values', function (array $body) {
    [$tenant, $token] = positionPerson();
    $id = Fx::position($tenant, 'DEV');

    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'empty body' => [[]],
    'only unknown fields' => [['tenant_id' => 'x']],
    'lower-case code' => [['code' => 'dev']],
    'empty name' => [['name' => '']],
    'level 0' => [['level' => 0]],
    'level 100' => [['level' => 100]],
    'level as text' => [['level' => '3']],
])->group('auth', 'tenant', 'sec');

it('answers 409 when the new code belongs to another live position, and lets a position keep its own', function () {
    [$tenant, $token] = positionPerson();
    $dev = Fx::position($tenant, 'DEV');
    Fx::position($tenant, 'QA');
    $gone = Fx::position($tenant, 'OLD');
    Fx::db()->table('positions')->where('id', $gone)->update(['deleted_at' => now()]);

    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$dev, ['code' => 'QA'])->assertStatus(409)->assertJsonPath('error.code', 'position_code_taken');
    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$dev, ['name' => 'Dev', 'code' => 'DEV'])->assertOk();
    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$dev, ['code' => 'OLD'])->assertOk();
})->group('auth', 'tenant');

it('answers 404 for an unknown, soft-deleted or foreign position, before looking at the body', function () {
    [$tenant, $token] = positionPerson();
    $gone = Fx::position($tenant, 'GONE');
    Fx::db()->table('positions')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::position(Fx::tenant(), 'THEIRS');

    foreach ([(string) Str::uuid(), $gone, $foreign] as $id) {
        positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['name' => 'X'])->assertNotFound();
        positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['code' => 'bad'])->assertNotFound();
        positionCall($token, $tenant, 'DELETE', POSITIONS_URI.'/'.$id)->assertNotFound();
    }
    expect(Fx::db()->table('positions')->where('id', $foreign)->value('name'))->toBe('Position THEIRS')
        ->and(Fx::db()->table('positions')->where('id', $foreign)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant');

it('deletes an unused position softly and frees its code', function () {
    [$tenant, $token] = positionPerson();
    $id = Fx::position($tenant, 'DEV', 3);

    positionCall($token, $tenant, 'DELETE', POSITIONS_URI.'/'.$id)->assertNoContent();

    expect(Fx::db()->table('positions')->where('id', $id)->value('deleted_at'))->not->toBeNull()
        ->and(positionCall($token, $tenant, 'GET', POSITIONS_URI)->json('data'))->toBe([]);
    $audit = Fx::db()->table('audit_logs')->where('action', 'position.deleted')->firstOrFail();
    expect($audit->resource_id)->toBe($id)
        ->and(json_decode($audit->old_values, true))->toEqual(['name' => 'Position DEV', 'code' => 'DEV', 'level' => 3]);
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Dev again', 'code' => 'DEV'])->assertCreated();
})->group('auth', 'tenant');

it('refuses to delete a position an employee holds, but not one only deleted employees hold', function () {
    [$tenant, $token] = positionPerson();
    $id = Fx::position($tenant, 'DEV');
    $employee = Fx::employee($tenant, 'E-1', null, $id);

    positionCall($token, $tenant, 'DELETE', POSITIONS_URI.'/'.$id)->assertStatus(409)->assertJsonPath('error.code', 'position_in_use');
    expect(Fx::db()->table('positions')->where('id', $id)->value('deleted_at'))->toBeNull()
        ->and(Fx::db()->table('audit_logs')->where('action', 'position.deleted')->count())->toBe(0);

    Fx::db()->table('employees')->where('id', $employee)->update(['deleted_at' => now()]);
    positionCall($token, $tenant, 'DELETE', POSITIONS_URI.'/'.$id)->assertNoContent();
})->group('auth', 'tenant');

it('keeps each permission to its own endpoint', function () {
    $tenant = Fx::tenant();
    $id = Fx::position($tenant, 'DEV');
    $call = fn (array $permissions, string $method, string $uri, array $body = []) => positionCall(positionPerson(array_values($permissions), $tenant)[1], $tenant, $method, $uri, $body)->getStatusCode();
    $endpoints = [
        ['position.view', 'GET', POSITIONS_URI, [], 200],
        ['position.create', 'POST', POSITIONS_URI, ['name' => 'New', 'code' => 'NEW'], 201],
        ['position.update', 'PATCH', POSITIONS_URI.'/'.$id, ['name' => 'Renamed'], 200],
        ['position.delete', 'DELETE', POSITIONS_URI.'/'.$id, [], 204],
    ];

    $wrong = [];
    foreach ($endpoints as [$permission, $method, $uri, $body, $status]) {
        $others = array_values(array_diff(array_column($endpoints, 0), [$permission]));
        if ($call($others, $method, $uri, $body) !== 403) {
            $wrong[] = "{$method} {$uri} opened for someone without {$permission}";
        }
        if ($call([$permission], $method, $uri, $body) !== $status) {
            $wrong[] = "{$method} {$uri} stayed shut for someone with {$permission}";
        }
    }

    expect($wrong)->toBe([]);
})->group('auth', 'tenant', 'rbac', 'sec');

it('refuses someone not signed in and an integration token', function () {
    [$tenant] = positionPerson();
    $id = Fx::position($tenant, 'DEV');
    $secret = Fx::integrationToken($tenant, 'ERP', null, 'position-secret').'|position-secret';
    $calls = [['GET', POSITIONS_URI, []], ['POST', POSITIONS_URI, ['name' => 'N', 'code' => 'N']], ['PATCH', POSITIONS_URI.'/'.$id, ['name' => 'N']], ['DELETE', POSITIONS_URI.'/'.$id, []]];

    foreach ($calls as [$method, $uri, $body]) {
        Http::send($method, $uri, ['X-Tenant-ID' => $tenant], $body)->assertUnauthorized();
        positionCall($secret, $tenant, $method, $uri, $body)->assertForbidden();
    }
    expect(Fx::db()->table('positions')->where('id', $id)->value('name'))->toBe('Position DEV');
})->group('auth', 'tenant', 'sec');

it('does not let a client set the workspace, the id or the deletion of a position it creates', function () {
    [$tenant, $token] = positionPerson();
    $other = Fx::tenant();
    $id = (string) Str::uuid();

    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Sneaky', 'code' => 'SNEAKY', 'id' => $id, 'tenant_id' => $other, 'deleted_at' => now()->toIso8601String()])->assertCreated();

    $row = Fx::db()->table('positions')->where('code', 'SNEAKY')->sole();
    expect($row->tenant_id)->toBe($tenant)->and($row->id)->not->toBe($id)->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('positions')->where('tenant_id', $other)->count())->toBe(0);
})->group('auth', 'sec', 'tenant');

it('refuses a forged tenant header, for reads and writes alike, and changes nothing', function () {
    [$mine, $token] = positionPerson();
    $theirs = Fx::tenant();
    $id = Fx::position($mine, 'DEV');
    $other = Fx::position($theirs, 'THEIRS');

    foreach ([['GET', POSITIONS_URI, []], ['POST', POSITIONS_URI, ['name' => 'N', 'code' => 'N']], ['PATCH', POSITIONS_URI.'/'.$other, ['name' => 'N']], ['DELETE', POSITIONS_URI.'/'.$other, []]] as [$method, $uri, $body]) {
        positionCall($token, $theirs, $method, $uri, $body)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    }
    expect(Fx::db()->table('positions')->where('id', $other)->value('name'))->toBe('Position THEIRS')
        ->and(Fx::db()->table('positions')->where('code', 'N')->exists())->toBeFalse()
        ->and(Fx::db()->table('positions')->where('id', $id)->exists())->toBeTrue();
})->group('sec', 'tenant');

it('treats SQL in the fields and filters as plain text', function () {
    [$tenant, $token] = positionPerson();
    Fx::position($tenant, 'DEV');

    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => "x'); DROP TABLE positions; --", 'code' => 'SQLN'])->assertCreated();
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'X', 'code' => "A'; DROP TABLE positions; --"])->assertStatus(422);
    $found = positionCall($token, $tenant, 'GET', POSITIONS_URI.'?filter[code]='.urlencode("' OR '1'='1"));

    expect($found->status())->toBeIn([200, 422]);
    if ($found->status() === 200) {
        expect($found->json('data'))->toBe([]);
    }
    expect(Fx::db()->table('positions')->count())->toBe(2);
})->group('sec', 'tenant');

it('records the life of a position, each entry by the person who did it', function () {
    $tenant = Fx::tenant();
    $user = ScopeFixtures::person($tenant, null, array_fill_keys(['position.view', 'position.create', 'position.update', 'position.delete'], 'TENANT'));
    $token = ScopeFixtures::token($user);

    $id = (string) positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Developer', 'code' => 'DEV', 'level' => 2])->assertCreated()->json('data.id');
    positionCall($token, $tenant, 'PATCH', POSITIONS_URI.'/'.$id, ['level' => 3])->assertOk();
    positionCall($token, $tenant, 'DELETE', POSITIONS_URI.'/'.$id)->assertNoContent();
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Again', 'code' => 'DEV2'])->assertCreated();
    positionCall($token, $tenant, 'POST', POSITIONS_URI, ['name' => 'Dup', 'code' => 'DEV2'])->assertStatus(409);

    $rows = Fx::db()->table('audit_logs')->where('action', 'like', 'position.%')->orderBy('id')->get()->all();
    expect(array_column($rows, 'action'))->toBe(['position.created', 'position.updated', 'position.deleted', 'position.created']);
    foreach ($rows as $row) {
        expect([$row->tenant_id, $row->actor_id, $row->resource_type])->toBe([$tenant, (string) $user->id, 'position']);
    }
    expect(json_decode($rows[0]->new_values, true))->toEqual(['name' => 'Developer', 'code' => 'DEV', 'level' => 2]);
})->group('auth', 'audit');

it('answers a code taken between the check and the write with the same 409, for create and for update', function () {
    [$tenant] = positionPerson();
    $mine = Fx::position($tenant, 'MINE');
    $armed = ['creating' => true, 'updating' => true];
    // Another writer, on its own connection, wins the code after this request has looked and before it writes.
    Position::creating(function () use (&$armed, $tenant) {
        if ($armed['creating']) {
            $armed['creating'] = false;
            Fx::position($tenant, 'RACE-NEW');
        }
    });
    Position::updating(function () use (&$armed, $tenant) {
        if ($armed['updating']) {
            $armed['updating'] = false;
            Fx::position($tenant, 'RACE-OLD');
        }
    });
    $manage = fn (Closure $use) => fn () => TenantRun::as($tenant, fn () => $use(app(ManagePositions::class)));

    expect($manage(fn (ManagePositions $m) => $m->create('Racer', 'RACE-NEW', 1)))->toThrow(BusinessException::class, 'already uses the code [RACE-NEW]')
        ->and($manage(fn (ManagePositions $m) => $m->update(Position::query()->findOrFail($mine), null, 'RACE-OLD', null)))->toThrow(BusinessException::class, 'already uses the code [RACE-OLD]');
    expect(Fx::db()->table('positions')->where('tenant_id', $tenant)->whereIn('code', ['RACE-NEW', 'RACE-OLD'])->count())->toBe(2)
        ->and(Fx::db()->table('positions')->where('id', $mine)->value('code'))->toBe('MINE');
})->group('auth', 'tenant');
