<?php

use App\Modules\Audit\Infrastructure\Persistence\Models\AuditLog;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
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

// Task P1-12, step 12.3: GET /audit-logs shows the entries of the current workspace to whoever has audit.view, with
// filters, order and pages, and nothing else: no other workspace, no entry without one, no integration token.

const AUDIT_LOGS_URI = '/api/v1/audit-logs';

/**
 * A workspace with a reader (audit.view) and a plain member, each with a phone token.
 *
 * @return array{tenant: string, reader: array<string, string>, member: array<string, string>}
 */
function auditReaders(): array
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    $reader = ScopeFixtures::person($tenant, null, ['audit.view' => 'TENANT']);
    $member = ScopeFixtures::person($tenant, null, ['employee.view' => 'OWN']);

    return [
        'tenant' => $tenant,
        'reader' => ['Authorization' => 'Bearer '.ScopeFixtures::token($reader), 'X-Tenant-ID' => $tenant, 'id' => (string) $reader->id],
        'member' => ['Authorization' => 'Bearer '.ScopeFixtures::token($member), 'X-Tenant-ID' => $tenant],
    ];
}

/**
 * One entry, written past the logger (as set-up).
 *
 * @param  array<string, mixed>  $values
 */
function auditEntryRow(?string $tenant, string $action, array $values = []): string
{
    $id = (string) Str::uuid7();
    Fx::db()->table('audit_logs')->insert(['id' => $id, 'tenant_id' => $tenant, 'action' => $action] + $values);

    return $id;
}

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function readAudit(array $headers, string $query = ''): TestResponse
{
    return Http::send('GET', AUDIT_LOGS_URI.$query, array_diff_key($headers, ['id' => 1]));
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function auditIds(TestResponse $response): array
{
    return array_values(array_map(strval(...), (array) $response->json('data.*.id')));
}

it('lets in only a person with audit.view', function () {
    $ws = auditReaders();
    auditEntryRow($ws['tenant'], 'role.created');
    $owner = ScopeFixtures::person($ws['tenant'], null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $ws['tenant'])->where('user_id', $owner->id)->update(['is_owner' => true]);
    $integration = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.ScopeFixtures::token($owner), 'X-Tenant-ID' => $ws['tenant']], ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    readAudit($ws['reader'])->assertOk();
    readAudit($ws['member'])->assertForbidden();
    Http::send('GET', AUDIT_LOGS_URI, ['X-Tenant-ID' => $ws['tenant']])->assertUnauthorized();
    // A workspace token carries every ability and still may not read the log: people only.
    Http::send('GET', AUDIT_LOGS_URI, ['Authorization' => 'Bearer '.$integration, 'X-Tenant-ID' => $ws['tenant']])->assertForbidden();
})->group('auth', 'audit', 'rbac');

it('shows the entries of this workspace only, never another one or one without a workspace', function () {
    $ws = auditReaders();
    $other = Fx::tenant();
    $mine = auditEntryRow($ws['tenant'], 'role.created', ['resource_type' => 'role', 'resource_id' => 'r-1', 'new_values' => json_encode(['name' => 'HR']), 'ip_address' => '203.0.113.9', 'user_agent' => 'Phone/1.0']);
    auditEntryRow($other, 'role.created');
    auditEntryRow(null, 'auth.lockout');

    $response = readAudit($ws['reader'])->assertOk();

    // The sign-ins of the set-up wrote entries without a workspace (device_token.created): none is listed.
    expect(auditIds($response))->toBe([$mine])
        ->and($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0'))->toBe([
            'id' => $mine,
            'action' => 'role.created',
            'actor_id' => null,
            'resource_type' => 'role',
            'resource_id' => 'r-1',
            'old_values' => null,
            'new_values' => ['name' => 'HR'],
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Phone/1.0',
            'created_at' => $response->json('data.0.created_at'),
        ]);
})->group('auth', 'audit', 'tenant');

it('filters by action, person, kind of resource and resource', function () {
    $ws = auditReaders();
    $actor = $ws['reader']['id'];
    $a = auditEntryRow($ws['tenant'], 'role.created', ['actor_id' => $actor, 'resource_type' => 'role', 'resource_id' => 'r-1']);
    $b = auditEntryRow($ws['tenant'], 'role.deleted', ['resource_type' => 'role', 'resource_id' => 'r-2']);
    $c = auditEntryRow($ws['tenant'], 'integration_token.created', ['actor_id' => $actor, 'resource_type' => 'integration_token', 'resource_id' => 't-1']);

    $ids = fn (string $query) => collect(auditIds(readAudit($ws['reader'], $query)->assertOk()))->sort()->values()->all();
    $sorted = fn (string ...$ids) => collect($ids)->sort()->values()->all();

    expect($ids('?filter[action]=role.created'))->toBe([$a])
        ->and($ids("?filter[actor_id]={$actor}"))->toBe($sorted($a, $c))
        ->and($ids('?filter[resource_type]=role'))->toBe($sorted($a, $b))
        ->and($ids('?filter[resource_id]=t-1'))->toBe([$c])
        ->and($ids("?filter[resource_type]=role&filter[actor_id]={$actor}"))->toBe([$a])
        ->and($ids('?filter[action]=nothing'))->toBe([]);
})->group('auth', 'audit');

it('filters by time, both ends included, a date alone meaning the whole day', function () {
    $ws = auditReaders();
    $at = fn (string $when) => auditEntryRow($ws['tenant'], 'role.created', ['created_at' => $when]);
    $early = $at('2026-11-01 00:00:00+00');
    $late = $at('2026-11-02 23:59:59+00');
    $next = $at('2026-11-03 00:00:00+00');

    $ids = fn (string $query) => collect(auditIds(readAudit($ws['reader'], $query)->assertOk()))->sort()->values()->all();
    $sorted = fn (string ...$ids) => collect($ids)->sort()->values()->all();

    expect($ids('?from=2026-11-02'))->toBe($sorted($late, $next))
        ->and($ids('?to=2026-11-02'))->toBe($sorted($early, $late))
        ->and($ids('?from=2026-11-01&to=2026-11-02'))->toBe($sorted($early, $late))
        ->and($ids('?from=2026-11-03T00:00:00Z&to=2026-11-03T00:00:00Z'))->toBe([$next])
        ->and($ids('?to=2026-11-02T23:59:58Z'))->toBe([$early]);
})->group('auth', 'audit');

it('lists the newest first, by default and on request, and pages without overlap', function () {
    $ws = auditReaders();
    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids[$i] = auditEntryRow($ws['tenant'], 'role.created', ['created_at' => "2026-11-0{$i} 10:00:00+00"]);
    }
    // Two entries at the very same moment: the tie-breaker (id, ascending) keeps the pages stable.
    $tie = auditEntryRow($ws['tenant'], 'role.created', ['created_at' => '2026-11-05 10:00:00+00']);

    $newest = [$ids[5], $tie];
    sort($newest);
    $descending = [...$newest, $ids[4], $ids[3], $ids[2], $ids[1]];

    expect(auditIds(readAudit($ws['reader'])->assertOk()))->toBe($descending)
        ->and(auditIds(readAudit($ws['reader'], '?sort=created_at')->assertOk())[0])->toBe($ids[1]);

    $pages = [];
    foreach ([1, 2, 3] as $page) {
        $response = readAudit($ws['reader'], "?per_page=2&page={$page}")->assertOk();
        $pages[] = auditIds($response);
        expect($response->json('meta.total'))->toBe(6);
    }
    expect(array_merge(...$pages))->toBe($descending);
})->group('auth', 'audit');

it('refuses what it cannot read: a bad filter, date, order or page', function (string $query, string $field) {
    $ws = auditReaders();

    readAudit($ws['reader'], $query)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
})->with([
    'person that is not a uuid' => ['?filter[actor_id]=nobody', 'filter.actor_id'],
    'filter outside the whitelist' => ['?filter[ip_address]=203.0.113.9', 'filter'],
    'from that is not a date' => ['?from=yesterday-ish', 'from'],
    'to before from' => ['?from=2026-11-05&to=2026-11-01', 'to'],
    'sort outside the whitelist' => ['?sort=action', 'sort'],
    'page of zero' => ['?page=0', 'page'],
])->group('auth', 'audit');

it('cuts per_page down to 100', function () {
    $ws = auditReaders();

    expect(readAudit($ws['reader'], '?per_page=500')->assertOk()->json('meta.per_page'))->toBe(100);
})->group('auth', 'audit');

it('asks the database the same number of questions whatever the size of the log', function () {
    $ws = auditReaders();
    Carbon::setTestNow(Carbon::now());
    $count = function () use ($ws): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });
        readAudit($ws['reader'], '?per_page=100')->assertOk();

        return $queries;
    };

    auditEntryRow($ws['tenant'], 'role.created');
    $count(); // the first call fills the caches (permissions, token)
    $few = $count();
    foreach (range(1, 30) as $i) {
        auditEntryRow($ws['tenant'], 'role.created');
    }

    expect($count())->toBe($few);
})->group('auth', 'audit');

it('does not write an entry for reading the log', function () {
    $ws = auditReaders();
    auditEntryRow($ws['tenant'], 'role.created');
    $before = Fx::db()->table('audit_logs')->count();

    readAudit($ws['reader'])->assertOk();
    readAudit($ws['reader'], '?filter[action]=role.created')->assertOk();

    expect(Fx::db()->table('audit_logs')->count())->toBe($before);
})->group('auth', 'audit');

it('shows what the actions wrote, with the secret of a token nowhere in it', function () {
    $ws = auditReaders();
    $issued = Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => $ws['reader']['Authorization'], 'X-Tenant-ID' => $ws['tenant']], ['name' => 'ERP', 'abilities' => ['*']]);
    // The reader has audit.view only: issuing needs integration.manage, so the call is refused and logs nothing.
    $issued->assertForbidden();

    $owner = ScopeFixtures::person($ws['tenant'], null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $ws['tenant'])->where('user_id', $owner->id)->update(['is_owner' => true]);
    $ownerHeaders = ['Authorization' => 'Bearer '.ScopeFixtures::token($owner), 'X-Tenant-ID' => $ws['tenant']];
    $created = Http::send('POST', '/api/v1/integration-tokens', $ownerHeaders, ['name' => 'ERP', 'abilities' => ['*']])->assertCreated();
    $secret = explode('|', (string) $created->json('data.token'))[1];

    $response = readAudit($ws['reader'], '?filter[action]=integration_token.created')->assertOk();

    expect($response->json('data.0.actor_id'))->toBe((string) $owner->id)
        ->and($response->json('data.0.new_values.name'))->toBe('ERP')
        ->and($response->getContent())->not->toContain($secret);
})->group('auth', 'audit', 'sec');

it('also narrows the model itself to the workspace, beside row-level security', function () {
    $tenant = Fx::tenant();

    $sql = TenantRun::as($tenant, fn () => AuditLog::query()->toRawSql());

    expect($sql)->toContain($tenant);
})->group('audit', 'tenant');
