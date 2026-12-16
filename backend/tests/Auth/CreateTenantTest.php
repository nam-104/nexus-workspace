<?php

use App\Shared\Contracts\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P1-12, step 12.4b: POST /admin/tenants creates a workspace, its built-in roles and its first owner in one
// transaction, then mails the owner; the owner chooses a password from the mail and signs in to the new workspace.

const CREATE_TENANT_URI = '/api/v1/admin/tenants';
const OWNER_PASSWORD = 'a fine new password';

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A signed-in platform administrator.
 *
 * @return array{id: string, headers: array<string, string>}
 */
function tenantCreator(): array
{
    $user = ScopeFixtures::person(Fx::tenant(), null, []);
    Fx::db()->table('platform_admins')->insert(['user_id' => $user->id]);

    return ['id' => (string) $user->id, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($user)]];
}

/**
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $overrides
 * @return TestResponse<Response>
 */
function createTenantAs(array $headers, array $overrides = []): TestResponse
{
    return Http::send('POST', CREATE_TENANT_URI, $headers, $overrides + ['name' => 'Acme Corp', 'slug' => 'acme', 'owner_email' => 'Owner@Acme.test', 'owner_name' => 'Jane Doe']);
}

/**
 * Chooses a password from the link of the mail.
 *
 * @return TestResponse<Response>
 */
function chooseOwnerPassword(string $email, string $token): TestResponse
{
    return Http::send('POST', '/api/v1/auth/reset-password', [], ['email' => $email, 'token' => $token, 'password' => OWNER_PASSWORD, 'password_confirmation' => OWNER_PASSWORD]);
}

/**
 * @return TestResponse<Response>
 */
function signInWith(string $email, string $password): TestResponse
{
    return Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $email, 'password' => $password, 'device_name' => 'phone']);
}

function tenantRows(string $slug): int
{
    return Fx::db()->table('tenants')->where('slug', $slug)->count();
}

it('creates the workspace, its roles and a new owner, and lets the owner choose a password and sign in to it', function () {
    $admin = tenantCreator();

    $created = createTenantAs($admin['headers'])->assertCreated();
    $tenant = (string) $created->json('data.id');

    expect($created->json('data'))->toBe([
        'id' => $tenant,
        'name' => 'Acme Corp',
        'slug' => 'acme',
        'status' => 'ACTIVE',
        'plan_code' => 'STARTER',
        'created_at' => $created->json('data.created_at'),
        'owner' => ['email' => 'owner@acme.test', 'is_new_account' => true],
    ]);

    $owner = Fx::db()->table('users')->where('email', 'owner@acme.test')->sole();
    $membership = Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->sole();
    $roles = Fx::db()->table('roles')->where('tenant_id', $tenant)->orderBy('code')->pluck('code')->all();
    expect($owner->full_name)->toBe('Jane Doe')
        ->and($owner->status)->toBe('ACTIVE')
        ->and([$membership->user_id, $membership->status, $membership->is_owner])->toBe([$owner->id, 'ACTIVE', true])
        ->and($roles)->toBe(['admin', 'member', 'owner'])
        // The owner is the flag on the membership, never a role row.
        ->and(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->count())->toBe(0);

    // Nobody can sign in yet: the password is random and unknown.
    signInWith('owner@acme.test', 'password')->assertUnprocessable();

    $mails = Mailbox::sent();
    expect($mails)->toHaveCount(1)
        ->and(Mailbox::recipient($mails[0]))->toBe('owner@acme.test')
        ->and(Mailbox::body($mails[0]))->toContain('Acme Corp')->toContain('72 hours')->toContain(config('app.frontend_url').'/reset-password?token=');

    chooseOwnerPassword('owner@acme.test', Mailbox::token(Mailbox::body($mails[0])))->assertSuccessful();
    $signedIn = signInWith('owner@acme.test', OWNER_PASSWORD)->assertCreated();
    $headers = ['Authorization' => 'Bearer '.$signedIn->json('data.token'), 'X-Tenant-ID' => $tenant];

    $seen = Http::send('GET', '/api/v1/roles', $headers)->assertOk();
    expect(collect((array) $seen->json('data'))->pluck('code')->sort()->values()->all())->toBe(['admin', 'member', 'owner']);

    // The creation is the first entry of the new workspace's own audit log, made by the platform administrator.
    $log = Http::send('GET', '/api/v1/audit-logs?filter[action]=tenant.created', $headers)->assertOk();
    expect($log->json('meta.total'))->toBe(1)
        ->and($log->json('data.0.actor_id'))->toBe($admin['id'])
        ->and($log->json('data.0.resource_id'))->toBe($tenant)
        ->and($log->json('data.0.new_values'))->toBe([
            'name' => 'Acme Corp',
            'slug' => 'acme',
            'owner_id' => $owner->id,
            'owner_email' => 'owner@acme.test',
            'owner_is_new' => true,
        ]);
})->group('auth', 'admin', 'tenant');

it('makes an existing active account the owner, tells it by mail without a link, and leaves its password alone', function () {
    $admin = tenantCreator();
    $existing = ScopeFixtures::person(Fx::tenant(), null, []);
    $users = Fx::db()->table('users')->count();

    $created = createTenantAs($admin['headers'], ['owner_email' => strtoupper($existing->email)])->assertCreated();
    $tenant = (string) $created->json('data.id');

    $membership = Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->sole();
    $mails = Mailbox::sent();
    expect($created->json('data.owner'))->toBe(['email' => $existing->email, 'is_new_account' => false])
        ->and(Fx::db()->table('users')->count())->toBe($users)
        ->and([$membership->user_id, $membership->status, $membership->is_owner])->toBe([(string) $existing->id, 'ACTIVE', true])
        ->and($mails)->toHaveCount(1)
        ->and(Mailbox::recipient($mails[0]))->toBe($existing->email)
        ->and(Mailbox::body($mails[0]))->toContain('Acme Corp')
        ->and(preg_match('/token=|reset-password/', Mailbox::body($mails[0])))->toBe(0);

    $headers = ['Authorization' => 'Bearer '.signInWith($existing->email, 'password')->assertCreated()->json('data.token'), 'X-Tenant-ID' => $tenant];
    Http::send('GET', '/api/v1/roles', $headers)->assertOk();

    $entry = Http::send('GET', '/api/v1/audit-logs?filter[action]=tenant.created', $headers)->assertOk()->json('data.0.new_values');
    expect($entry['owner_is_new'] ?? null)->toBeFalse()->and($entry['owner_id'] ?? null)->toBe((string) $existing->id);
})->group('auth', 'admin', 'tenant');

it('refuses an owner whose account is not active, and leaves nothing behind', function (string $status) {
    $admin = tenantCreator();
    $account = Fx::user($status);
    $email = (string) Fx::db()->table('users')->where('id', $account)->value('email');
    $tenants = Fx::db()->table('tenants')->count();

    createTenantAs($admin['headers'], ['owner_email' => $email])->assertUnprocessable()->assertJsonPath('error.code', 'owner_not_active');

    expect(Fx::db()->table('tenants')->count())->toBe($tenants)
        ->and(Fx::db()->table('tenant_users')->where('user_id', $account)->count())->toBe(0)
        ->and(Mailbox::sent())->toHaveCount(0);
})->with(['inactive' => 'INACTIVE', 'blocked' => 'BLOCKED'])->group('auth', 'admin', 'tenant');

it('answers 409 to a slug that is taken, and creates nothing', function () {
    $admin = tenantCreator();
    createTenantAs($admin['headers'])->assertCreated();
    $tenants = Fx::db()->table('tenants')->count();
    $users = Fx::db()->table('users')->count();

    createTenantAs($admin['headers'], ['owner_email' => 'someone.else@example.test'])->assertConflict()->assertJsonPath('error.code', 'slug_taken');

    expect(Fx::db()->table('tenants')->count())->toBe($tenants)
        ->and(Fx::db()->table('users')->count())->toBe($users)
        ->and(Mailbox::sent())->toHaveCount(1);
})->group('auth', 'admin', 'tenant');

it('accepts the shortest and the longest slug and refuses the rest', function (string $slug, bool $accepted) {
    $admin = tenantCreator();

    $response = createTenantAs($admin['headers'], ['slug' => $slug, 'owner_email' => 'o'.random_int(1000, 9999).'@example.test']);

    if ($accepted) {
        $response->assertCreated();
        expect(tenantRows($slug))->toBe(1);
    } else {
        $response->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['slug']]]]);
        expect(tenantRows($slug))->toBe(0);
    }
})->with([
    'three characters' => ['abc', true],
    'forty characters' => [str_repeat('a', 40), true],
    'with hyphens and digits' => ['acme-2-corp', true],
    'two characters' => ['ab', false],
    'forty-one characters' => [str_repeat('a', 41), false],
    'two hyphens in a row' => ['acme--corp', false],
    'hyphen first' => ['-acme', false],
    'hyphen last' => ['acme-', false],
    'capital letters' => ['Acme', false],
    'underscore' => ['acme_corp', false],
    'a dot' => ['acme.corp', false],
    'a space' => ['acme corp', false],
    'reserved: www' => ['www', false],
    'reserved: admin' => ['admin', false],
    'reserved: api' => ['api', false],
    'reserved: webhooks' => ['webhooks', false],
])->group('auth', 'admin', 'tenant');

it('refuses what is missing or malformed in the rest of the body', function (array $overrides, string $field) {
    $admin = tenantCreator();
    $tenants = Fx::db()->table('tenants')->count();

    createTenantAs($admin['headers'], $overrides)->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);

    expect(Fx::db()->table('tenants')->count())->toBe($tenants);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a line break in the name' => [['name' => "Acme\nBcc: x@example.test"], 'name'],
    'no owner email' => [['owner_email' => ''], 'owner_email'],
    'an owner email that is not one' => [['owner_email' => 'not-an-email'], 'owner_email'],
    'no owner name' => [['owner_name' => ''], 'owner_name'],
    'a control character in the owner name' => [['owner_name' => "Jane\x00Doe"], 'owner_name'],
])->group('auth', 'admin', 'tenant');

it('leaves nothing behind, and mails nobody, when a step fails half way', function () {
    $admin = tenantCreator();
    $tenants = Fx::db()->table('tenants')->count();
    $users = Fx::db()->table('users')->count();
    // The last step of the transaction (the audit entry) fails, after the tenant, roles, account and membership exist.
    app()->bind(AuditLogger::class, fn () => new class implements AuditLogger
    {
        public function record(string $action, ?string $resourceType = null, ?string $resourceId = null, array $oldValues = [], array $newValues = [], ?string $connection = null, ?string $actorId = null): void
        {
            throw new RuntimeException('the audit log is down');
        }
    });

    createTenantAs($admin['headers'])->assertStatus(500);

    expect(Fx::db()->table('tenants')->count())->toBe($tenants)
        ->and(Fx::db()->table('users')->count())->toBe($users)
        ->and(Fx::db()->table('roles')->count())->toBe(0)
        ->and(Fx::db()->table('tenant_users')->where('is_owner', true)->count())->toBe(0)
        ->and(Mailbox::sent())->toHaveCount(0);
})->group('auth', 'admin', 'tenant');

it('keeps the invitation for 72 hours, and no longer', function (int $hours, bool $works) {
    $admin = tenantCreator();
    createTenantAs($admin['headers'])->assertCreated();
    $token = Mailbox::token(Mailbox::body(Mailbox::sent()[0]));

    Carbon::setTestNow(Carbon::now()->addHours($hours)->addMinutes(-1));
    $response = chooseOwnerPassword('owner@acme.test', $token);

    $works ? $response->assertSuccessful() : $response->assertUnprocessable();
})->with([
    'a day later' => [24, true],
    'just before 72 hours' => [72, true],
    'after 72 hours' => [74, false],
])->group('auth', 'admin', 'tenant');

it('is for platform administrators only: anyone else gets 404 and nothing is created', function () {
    $person = ScopeFixtures::person(Fx::tenant(), null, []);
    $owner = ScopeFixtures::person(Fx::tenant(), null, []);
    Fx::db()->table('tenant_users')->where('user_id', $owner->id)->update(['is_owner' => true]);
    $workspace = (string) Fx::db()->table('tenant_users')->where('user_id', $owner->id)->value('tenant_id');
    $integration = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.ScopeFixtures::token($owner), 'X-Tenant-ID' => $workspace], ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    createTenantAs(['Authorization' => 'Bearer '.ScopeFixtures::token($person)])->assertNotFound();
    createTenantAs(['Authorization' => 'Bearer '.ScopeFixtures::token($owner)])->assertNotFound();
    createTenantAs(['Authorization' => 'Bearer '.$integration])->assertNotFound();
    createTenantAs([])->assertUnauthorized();

    expect(tenantRows('acme'))->toBe(0)->and(Mailbox::sent())->toHaveCount(0);
})->group('auth', 'admin', 'rbac');

it('ignores a tenant header: creation still runs outside any workspace', function () {
    $admin = tenantCreator();
    $workspace = Fx::tenant();

    // A tenant header on an /admin route is ignored: creation still runs outside any tenant and works.
    createTenantAs($admin['headers'] + ['X-Tenant-ID' => $workspace])->assertCreated();

    expect(tenantRows('acme'))->toBe(1)
        ->and(Fx::db()->table('audit_logs')->where('action', 'tenant.created')->value('tenant_id'))->not->toBe($workspace);
})->group('auth', 'admin', 'tenant');
