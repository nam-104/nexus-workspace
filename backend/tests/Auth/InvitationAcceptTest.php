<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Tenant\Application\Invitations\AcceptInvitation;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Security\Token;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-05, step 5.3: looking at an invitation and accepting it with nothing but its token. The invitations here are
// made straight in the database with a token of the test's own, so what is sent is what was "mailed".

const ACCEPT_URI = '/api/v1/invitations/accept';
const INSPECT_URI = '/api/v1/invitations/inspect';
const ACCEPT_PASSWORD = 'a password of my own';

beforeEach(function () {
    AuthFlow::reset();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 * @param  array<string, string>  $server
 * @return TestResponse<Response>
 */
function acceptCall(string $uri, array $body, array $headers = [], array $server = []): TestResponse
{
    return Http::send('POST', $uri, $headers, $body, server: $server);
}

/**
 * @return array<string, mixed>
 */
function acceptBody(string $token, ?string $password = ACCEPT_PASSWORD): array
{
    return ['token' => $token] + ($password === null ? [] : ['password' => $password, 'password_confirmation' => $password]);
}

/** A workspace with its built-in roles. */
function acceptWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A member of the workspace who may invite and give roles (the owner flag when asked).
 *
 * @param  array<string, string>  $grants  permission => scope
 */
function acceptInviter(string $tenant, array $grants = ['member.invite' => 'TENANT', 'role.assign' => 'TENANT', 'workspace.view' => 'TENANT'], bool $owner = false): User
{
    $person = ScopeFixtures::person($tenant, null, $grants);
    if ($owner) {
        Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $person->id)->update(['is_owner' => true]);
    }

    return $person;
}

/**
 * A role of the workspace holding the given permissions.
 *
 * @param  array<string, string>  $grants  permission => scope
 */
function acceptRole(string $tenant, string $code, array $grants = []): string
{
    $role = Fx::role($tenant, $code);
    foreach ($grants as $permission => $scope) {
        Fx::db()->table('role_permissions')->insert([
            'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
            'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
        ]);
    }

    return $role;
}

/**
 * An open invitation for a person who is waiting as a member: an account with no password unless it is said to have one.
 *
 * @param  list<string>  $roleIds
 * @return array{tenant: string, token: string, invitation: string, member: string, user: string, email: string, hash: string}
 */
function acceptInvitation(string $tenant, ?string $invitedBy, bool $hasPassword = false, array $roleIds = [], string $email = 'invited@example.test'): array
{
    $account = User::factory()->state(['email' => $email, 'password_hash' => 'the old password']);
    $user = ($hasPassword ? $account : $account->withoutPassword())->create();
    $member = Fx::membership($tenant, (string) $user->id, 'INVITED');
    $token = bin2hex(random_bytes(32));
    $invitation = Fx::invitation($tenant, $member, $email, hash('sha256', $token));
    Fx::db()->table('invitations')->where('id', $invitation)->update(['invited_by_user_id' => $invitedBy]);
    foreach ($roleIds as $roleId) {
        Fx::invitationRole($tenant, $invitation, $roleId);
    }

    return ['tenant' => $tenant, 'token' => $token, 'invitation' => $invitation, 'member' => $member, 'user' => (string) $user->id, 'email' => $email, 'hash' => hash('sha256', $token)];
}

// --- Looking ---------------------------------------------------------------------------------------------------

it('tells a screen whether a password has to be chosen and until when, and nothing else', function (bool $hasPassword) {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null, $hasPassword);

    $response = acceptCall(INSPECT_URI, ['token' => $inv['token']])->assertOk();

    expect(array_keys($response->json('data')))->toBe(['needs_password', 'expires_at'])
        ->and($response->json('data.needs_password'))->toBe(! $hasPassword)
        ->and($response->json('data.expires_at'))->toBe(Fx::db()->table('invitations')->where('id', $inv['invitation'])->value('expires_at') !== null ? now()->parse(Fx::db()->table('invitations')->where('id', $inv['invitation'])->value('expires_at'))->toIso8601String() : '')
        // Not the workspace, not the address, not the account.
        ->and($response->getContent())->not->toContain($inv['email'])
        ->and($response->getContent())->not->toContain((string) Fx::db()->table('tenants')->where('id', $tenant)->value('name'))
        ->and($response->getContent())->not->toContain($tenant);
})->with([true, false])->group('auth', 'tenant', 'sec');

it('looking changes nothing', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    $before = [Fx::db()->table('invitations')->where('id', $inv['invitation'])->first(), Fx::db()->table('tenant_users')->where('id', $inv['member'])->first(), Fx::db()->table('users')->where('id', $inv['user'])->first()];

    acceptCall(INSPECT_URI, ['token' => $inv['token']])->assertOk();

    expect([Fx::db()->table('invitations')->where('id', $inv['invitation'])->first(), Fx::db()->table('tenant_users')->where('id', $inv['member'])->first(), Fx::db()->table('users')->where('id', $inv['user'])->first()])->toEqual($before);
})->group('auth', 'tenant');

it('gives every wrong token the same 404, to look at it and to accept it, and says nothing of why', function () {
    $tenant = acceptWorkspace();
    $expired = acceptInvitation($tenant, null, false, [], 'expired@example.test');
    $used = acceptInvitation($tenant, null, false, [], 'used@example.test');
    $withdrawn = acceptInvitation($tenant, null, false, [], 'withdrawn@example.test');
    $suspended = acceptInvitation($tenant, null, false, [], 'suspended@example.test');
    $good = acceptInvitation($tenant, null, false, [], 'good@example.test');
    Fx::db()->table('invitations')->where('id', $expired['invitation'])->update(['expires_at' => now()->subSecond()]);
    Fx::db()->table('invitations')->where('id', $used['invitation'])->update(['accepted_at' => now()]);
    Fx::db()->table('invitations')->where('id', $withdrawn['invitation'])->update(['revoked_at' => now()]);
    Fx::db()->table('tenant_users')->where('id', $suspended['member'])->update(['status' => 'SUSPENDED']);

    $wrong = [
        'expired' => $expired['token'], 'used' => $used['token'], 'withdrawn' => $withdrawn['token'], 'membership no longer waiting' => $suspended['token'],
        'unknown' => bin2hex(random_bytes(32)), 'the hash instead of the token' => $good['hash'], 'upper case' => strtoupper($good['token']),
        // (A newline after a good token is no case: the framework trims what is sent, so it is the good token.)
        'too short' => 'abc', 'SQL' => "' OR '1'='1", 'too long' => str_repeat('a', 200),
    ];

    $answers = [];
    foreach ($wrong as $name => $token) {
        foreach ([INSPECT_URI, ACCEPT_URI] as $uri) {
            $response = acceptCall($uri, acceptBody($token));
            $answers[$name.' '.$uri] = [$response->getStatusCode(), $response->json()];
        }
    }

    // Every one is the same 404 with the same body; the shape of the body is the generic one, with no model or table in it.
    expect(array_values(array_unique(array_map(fn (array $a) => $a[0], $answers))))->toBe([404])
        ->and(count(array_unique(array_map(fn (array $a) => json_encode($a[1]), $answers))))->toBe(1)
        ->and(json_encode(reset($answers)[1]))->not->toContain('Invitation')
        // None of this touched the invitation that is good.
        ->and(Fx::db()->table('invitations')->where('id', $good['invitation'])->whereNull('accepted_at')->exists())->toBeTrue()
        ->and(Fx::db()->table('tenant_users')->where('id', $good['member'])->value('status'))->toBe('INVITED');
})->group('auth', 'tenant', 'sec');

it('refuses a request with no token or a token that is not text', function (array $body) {
    foreach ([INSPECT_URI, ACCEPT_URI] as $uri) {
        acceptCall($uri, $body)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
})->with([
    'nothing' => [[]],
    'an empty token' => [['token' => '']],
    'a list' => [['token' => ['a']]],
    'a token of 201 characters' => [['token' => str_repeat('a', 201)]],
])->group('auth', 'tenant', 'sec');

// --- Accepting -------------------------------------------------------------------------------------------------

it('lets the person of an account made for the invitation choose a password and join, and then sign in', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    $workspace = Fx::db()->table('tenants')->where('id', $tenant)->sole();

    $response = acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    $user = Fx::db()->table('users')->where('id', $inv['user'])->sole();
    expect($response->json('data'))->toBe(['tenant_id' => $tenant, 'name' => $workspace->name, 'slug' => $workspace->slug])
        ->and(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('invitations')->where('id', $inv['invitation'])->value('accepted_at'))->not->toBeNull()
        ->and($user->password_set_at)->not->toBeNull()
        ->and(Hash::check(ACCEPT_PASSWORD, $user->password_hash))->toBeTrue();

    // The person can now sign in with it, and sees the workspace.
    $signedIn = Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $inv['email'], 'password' => ACCEPT_PASSWORD, 'device_name' => 'phone'])->assertSuccessful();
    $workspaces = Http::send('GET', '/api/v1/workspaces', ['Authorization' => 'Bearer '.$signedIn->json('data.token')])->assertOk();
    expect($workspaces->json('data.*.id'))->toContain($tenant);
})->group('auth', 'tenant');

it('lets the person of an account that has a password join without sending one, and leaves the password as it was', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null, true);
    $before = Fx::db()->table('users')->where('id', $inv['user'])->first(['password_hash', 'password_set_at']);

    acceptCall(ACCEPT_URI, acceptBody($inv['token'], null))->assertOk();

    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('users')->where('id', $inv['user'])->first(['password_hash', 'password_set_at']))->toEqual($before);
})->group('auth', 'tenant');

it('never replaces a password somebody chose: 422, and nothing changes', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null, true);
    $before = Fx::db()->table('users')->where('id', $inv['user'])->first(['password_hash', 'password_set_at']);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertUnprocessable()->assertJsonPath('error.code', 'invitation_password_not_needed');

    expect(Fx::db()->table('users')->where('id', $inv['user'])->first(['password_hash', 'password_set_at']))->toEqual($before)
        ->and(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED')
        ->and(Fx::db()->table('invitations')->where('id', $inv['invitation'])->value('accepted_at'))->toBeNull();
})->group('auth', 'tenant', 'sec');

it('asks for a password when the account has none, and the invitation stays open for another try', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);

    $response = acceptCall(ACCEPT_URI, acceptBody($inv['token'], null))->assertUnprocessable();

    expect($response->json('error.code'))->toBe('validation_failed')
        ->and($response->json('error.details.fields.password.0'))->toBe('Choose a password to accept this invitation.')
        ->and(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED')
        ->and(Fx::db()->table('users')->where('id', $inv['user'])->value('password_set_at'))->toBeNull();

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();
})->group('auth', 'tenant');

it('refuses a password that is too short, too long or not confirmed, changing nothing', function (array $extra) {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);

    acceptCall(ACCEPT_URI, ['token' => $inv['token']] + $extra)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    expect(Fx::db()->table('users')->where('id', $inv['user'])->value('password_set_at'))->toBeNull()
        ->and(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED');
})->with([
    'eleven characters' => [['password' => str_repeat('a', 11), 'password_confirmation' => str_repeat('a', 11)]],
    'more than 1024 characters' => [['password' => str_repeat('a', 1025), 'password_confirmation' => str_repeat('a', 1025)]],
    'not confirmed' => [['password' => ACCEPT_PASSWORD]],
    'confirmed differently' => [['password' => ACCEPT_PASSWORD, 'password_confirmation' => 'another password']],
    'not text' => [['password' => ['a'], 'password_confirmation' => ['a']]],
])->group('auth', 'tenant', 'sec');

it('works once: the same token a second time is a 404 and cannot change the password', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();
    $chosen = Fx::db()->table('users')->where('id', $inv['user'])->value('password_hash');

    acceptCall(ACCEPT_URI, acceptBody($inv['token'], 'a different password'))->assertNotFound();
    acceptCall(INSPECT_URI, ['token' => $inv['token']])->assertNotFound();

    expect(Fx::db()->table('users')->where('id', $inv['user'])->value('password_hash'))->toBe($chosen)
        ->and(Hash::check(ACCEPT_PASSWORD, (string) $chosen))->toBeTrue();
})->group('auth', 'tenant', 'sec');

it('does not accept an invitation for an account that is no longer active', function (string $status) {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    Fx::db()->table('users')->where('id', $inv['user'])->update(['status' => $status]);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertUnprocessable()->assertJsonPath('error.code', 'invitation_not_possible');

    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED')
        ->and(Fx::db()->table('users')->where('id', $inv['user'])->value('password_set_at'))->toBeNull();
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'tenant', 'sec');

it('activates only the workspace of the invitation, for a person invited to two', function () {
    $a = acceptWorkspace();
    $b = acceptWorkspace();
    $first = acceptInvitation($a, null, true, [], 'two@example.test');
    // The same account, waiting in the second workspace too.
    $member = Fx::membership($b, $first['user'], 'INVITED');
    $token = bin2hex(random_bytes(32));
    Fx::invitation($b, $member, 'two@example.test', hash('sha256', $token));

    acceptCall(ACCEPT_URI, acceptBody($first['token'], null))->assertOk();

    expect(Fx::db()->table('tenant_users')->where('tenant_id', $a)->where('user_id', $first['user'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $b)->where('user_id', $first['user'])->value('status'))->toBe('INVITED');

    acceptCall(ACCEPT_URI, acceptBody($token, null))->assertOk();
    expect(Fx::db()->table('tenant_users')->where('tenant_id', $b)->where('user_id', $first['user'])->value('status'))->toBe('ACTIVE');
})->group('auth', 'tenant');

it('ignores a workspace named by the caller: the invitation decides', function () {
    $tenant = acceptWorkspace();
    $other = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']), ['X-Tenant-ID' => $other])->assertOk()->assertJsonPath('data.tenant_id', $tenant);

    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $other)->where('user_id', $inv['user'])->exists())->toBeFalse();
})->group('auth', 'tenant', 'sec');

it('writes an audit entry of the acceptance with no token and no password in it', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    $audit = Fx::db()->table('audit_logs')->where('action', 'invitation.accepted')->sole();
    expect($audit->tenant_id)->toBe($tenant)
        ->and($audit->resource_id)->toBe($inv['invitation'])
        ->and(json_decode($audit->new_values, true))->toEqual(['user_id' => $inv['user'], 'email' => $inv['email'], 'role_ids' => []])
        ->and($audit->new_values.$audit->old_values)->not->toContain($inv['token'])
        ->and($audit->new_values.$audit->old_values)->not->toContain($inv['hash'])
        ->and($audit->new_values.$audit->old_values)->not->toContain(ACCEPT_PASSWORD)
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.roles_skipped')->exists())->toBeFalse();
})->group('auth', 'tenant');

// --- Who is signed in --------------------------------------------------------------------------------------------

it('accepts for the person who is signed in when it is the one invited, and refuses someone else', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null, true);
    $invited = User::query()->findOrFail($inv['user']);
    $stranger = User::factory()->create();

    $asStranger = ['Authorization' => 'Bearer '.ScopeFixtures::token($stranger)];
    acceptCall(ACCEPT_URI, acceptBody($inv['token'], null), $asStranger)->assertUnprocessable()->assertJsonPath('error.code', 'invitation_wrong_account');
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED')
        ->and(Fx::db()->table('invitations')->where('id', $inv['invitation'])->value('accepted_at'))->toBeNull();

    $asInvited = ['Authorization' => 'Bearer '.ScopeFixtures::token($invited)];
    acceptCall(ACCEPT_URI, acceptBody($inv['token'], null), $asInvited)->assertOk();
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE');
})->group('auth', 'tenant', 'sec');

it('refuses an integration token as the caller, and treats a bad token header as nobody', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null, true);
    $secret = 'accept-secret';
    $integration = Fx::integrationToken($tenant, 'ERP', null, $secret).'|'.$secret;

    acceptCall(ACCEPT_URI, acceptBody($inv['token'], null), ['Authorization' => 'Bearer '.$integration])->assertForbidden();
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED');

    // A header that opens nothing is no sign-in: the token alone decides.
    acceptCall(ACCEPT_URI, acceptBody($inv['token'], null), ['Authorization' => 'Bearer not-a-token'])->assertOk();
})->group('auth', 'tenant', 'sec');

// --- Roles ----------------------------------------------------------------------------------------------------

it('gives the roles of the invitation when the person who invited may still give them', function () {
    $tenant = acceptWorkspace();
    $inviter = acceptInviter($tenant);
    $viewer = acceptRole($tenant, 'viewer', ['workspace.view' => 'TENANT']);
    $plain = acceptRole($tenant, 'plain');
    $inv = acceptInvitation($tenant, (string) $inviter->id, false, [$viewer, $plain]);
    expect(Fx::db()->table('user_roles')->where('user_id', $inv['user'])->count())->toBe(0);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    expect(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->where('user_id', $inv['user'])->pluck('role_id')->all())->toEqualCanonicalizing([$viewer, $plain])
        ->and(TenantRun::as($tenant, fn () => app(PermissionChecker::class)->allows($inv['user'], 'workspace.view')))->toBeTrue()
        ->and(json_decode(Fx::db()->table('audit_logs')->where('action', 'invitation.accepted')->value('new_values'), true)['role_ids'])->toEqualCanonicalizing([$viewer, $plain])
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.roles_skipped')->exists())->toBeFalse();
})->group('auth', 'rbac', 'tenant');

it('lets the owner who invited give the admin role', function () {
    $tenant = acceptWorkspace();
    $owner = acceptInviter($tenant, ['member.invite' => 'TENANT', 'role.assign' => 'TENANT'], true);
    $admin = (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'admin')->value('id');
    $inv = acceptInvitation($tenant, (string) $owner->id, false, [$admin]);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    expect(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->where('user_id', $inv['user'])->pluck('role_id')->all())->toBe([$admin]);
})->group('auth', 'rbac', 'tenant');

it('gives no role, and still accepts, when the person who invited can no longer give roles', function (string $case, string $reason) {
    $tenant = acceptWorkspace();
    $inviter = acceptInviter($tenant);
    $role = acceptRole($tenant, 'plain'); // no permissions in it: the rules of the role screens would let anyone give it
    $inv = acceptInvitation($tenant, (string) $inviter->id, false, [$role]);

    match ($case) {
        'suspended' => Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $inviter->id)->update(['status' => 'SUSPENDED']),
        'left the workspace' => Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $inviter->id)->update(['deleted_at' => now()]),
        'account gone' => Fx::db()->table('users')->where('id', $inviter->id)->delete(),
        'lost role.assign' => (function () use ($tenant) {
            $assign = Fx::db()->table('permissions')->where('action', 'role.assign')->value('id');
            Fx::db()->table('role_permissions')->where('tenant_id', $tenant)->where('permission_id', $assign)->delete();
            app(PermissionCacheVersion::class)->bumpGlobal();
        })(),
        'suspended owner' => Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $inviter->id)->update(['is_owner' => true, 'status' => 'SUSPENDED']),
        default => throw new LogicException("Unknown case [{$case}]."),
    };

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    $skipped = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'invitation.roles_skipped')->value('new_values'), true);
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->where('user_id', $inv['user'])->count())->toBe(0)
        ->and($skipped['skipped'])->toEqual([['role_id' => $role, 'reason' => $reason]])
        ->and($skipped['user_id'])->toBe($inv['user'])
        ->and(json_decode(Fx::db()->table('audit_logs')->where('action', 'invitation.accepted')->value('new_values'), true)['role_ids'])->toBe([]);
})->with([
    'suspended' => ['suspended', 'inviter_may_not_assign'],
    'left the workspace' => ['left the workspace', 'inviter_may_not_assign'],
    'account gone' => ['account gone', 'inviter_unknown'],
    'lost role.assign' => ['lost role.assign', 'inviter_may_not_assign'],
    'suspended owner' => ['suspended owner', 'inviter_may_not_assign'],
])->group('auth', 'rbac', 'tenant', 'sec');

it('gives the roles the person who invited may still give and leaves out the one that grew past them', function () {
    $tenant = acceptWorkspace();
    $inviter = acceptInviter($tenant);
    $fine = acceptRole($tenant, 'fine', ['workspace.view' => 'TENANT']);
    $grew = acceptRole($tenant, 'grew', ['workspace.view' => 'TENANT']);
    $inv = acceptInvitation($tenant, (string) $inviter->id, false, [$fine, $grew]);
    // After the invitation was sent, a permission the inviter does not hold was added to one of the roles.
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenant, 'role_id' => $grew, 'data_scope' => 'TENANT', 'permission_id' => Fx::db()->table('permissions')->where('action', 'audit.view')->value('id')]);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    $skipped = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'invitation.roles_skipped')->value('new_values'), true);
    expect(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->where('user_id', $inv['user'])->pluck('role_id')->all())->toBe([$fine])
        ->and($skipped['skipped'])->toEqual([['role_id' => $grew, 'reason' => 'role_exceeds_your_permissions']]);
})->group('auth', 'rbac', 'tenant', 'sec');

it('leaves out the admin role when the person who invited was not the owner, and the owner role always', function () {
    $tenant = acceptWorkspace();
    $inviter = acceptInviter($tenant);
    $admin = (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'admin')->value('id');
    $owner = (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'owner')->value('id');
    $inv = acceptInvitation($tenant, (string) $inviter->id, false, [$admin, $owner]);

    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();

    $skipped = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'invitation.roles_skipped')->value('new_values'), true);
    expect(Fx::db()->table('user_roles')->where('tenant_id', $tenant)->where('user_id', $inv['user'])->count())->toBe(0)
        ->and(array_column($skipped['skipped'], 'reason', 'role_id'))->toEqual([$admin => 'role_owner_only', $owner => 'owner_role_not_assignable']);
})->group('auth', 'rbac', 'tenant', 'sec');

// --- Limits ------------------------------------------------------------------------------------------------------

it('stops one address after a few calls a minute, looking and accepting alike, and not another address', function () {
    config(['invitations.public_per_ip' => 3]);
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    $busy = ['REMOTE_ADDR' => '203.0.113.50'];
    $other = ['REMOTE_ADDR' => '203.0.113.51'];

    acceptCall(INSPECT_URI, ['token' => $inv['token']], [], $busy)->assertOk();
    acceptCall(INSPECT_URI, ['token' => bin2hex(random_bytes(32))], [], $busy)->assertNotFound();
    acceptCall(ACCEPT_URI, ['token' => 'abc'], [], $busy)->assertNotFound();

    $refused = acceptCall(INSPECT_URI, ['token' => $inv['token']], [], $busy)->assertStatus(429);
    acceptCall(ACCEPT_URI, acceptBody($inv['token']), [], $busy)->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull()
        ->and(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED');

    // Somebody else is not held back by it, and the invitation is still there.
    acceptCall(ACCEPT_URI, acceptBody($inv['token']), [], $other)->assertOk();
})->group('auth', 'tenant', 'sec');

it('uses the limits of the configuration, thirty a minute by default', function () {
    expect(config('invitations.public_per_ip'))->toBe(30)->and(config('invitations.public_decay_seconds'))->toBe(60);
})->group('auth');

it('makes two acceptances at once wait for each other, so a token works once even when it races', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();

    try {
        // Another request has the invitation: it is read for update, so this one has to wait, and here waiting is an error.
        $holder->select('select id from invitations where id = ? for update', [$inv['invitation']]);
        DB::statement("set lock_timeout = '300ms'");

        $state = null;
        try {
            app(AcceptInvitation::class)->accept($inv['token'], ACCEPT_PASSWORD, null);
        } catch (QueryException $e) {
            $state = (string) $e->getCode();
        }
        expect($state)->toBe('55P03');
    } finally {
        DB::statement('set lock_timeout = 0');
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('lock_holder');
    }

    // Nothing was done while it waited, and once the lock is gone the same call goes through.
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('INVITED');
    app(AcceptInvitation::class)->accept($inv['token'], ACCEPT_PASSWORD, null);
    expect(Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('status'))->toBe('ACTIVE');
})->group('auth', 'tenant');

it('reads the invitation for update when it accepts, and not when it only looks', function () {
    $tenant = acceptWorkspace();
    $inv = acceptInvitation($tenant, null);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    // By reference: an arrow function would keep the (empty) list it saw when it was made.
    $locked = function () use (&$queries): int {
        return count(array_filter($queries, fn (string $sql) => str_contains($sql, 'from "invitations"') && str_contains($sql, 'for update')));
    };

    acceptCall(INSPECT_URI, ['token' => $inv['token']])->assertOk();
    expect($locked())->toBe(0);

    // The lock is what makes the second of two acceptances see that the first one happened (a 404, not a second welcome).
    acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();
    expect($locked())->toBe(1);
})->group('auth', 'tenant');

// --- Linking the person to the employee with their email (task P2-06, step 6.3) -----------------------------------

/**
 * A workspace with an employee whose email is the one of an open invitation that asked to link, sent by a person who may
 * link (the grants of the inviter can be narrowed).
 *
 * @param  array<string, string>  $grants  what the inviter holds: permission => scope
 * @return array{tenant: string, inviter: User, employee: string, inv: array{tenant: string, token: string, invitation: string, member: string, user: string, email: string, hash: string}}
 */
function acceptLinkWorld(array $grants = ['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => 'TENANT'], bool $ask = true): array
{
    $tenant = acceptWorkspace();
    $inviter = acceptInviter($tenant, $grants);
    $employee = Fx::employee($tenant, 'E-1');
    Fx::db()->table('employees')->where('id', $employee)->update(['email' => 'invited@example.test']);
    $inv = acceptInvitation($tenant, (string) $inviter->id);
    Fx::db()->table('invitations')->where('id', $inv['invitation'])->update(['link_employee_by_email' => $ask]);

    return ['tenant' => $tenant, 'inviter' => $inviter, 'employee' => $employee, 'inv' => $inv];
}

/** Takes a permission from everyone of the workspace who holds it through a role, and makes the change count at once. */
function acceptWithdraw(string $tenant, string $permission): void
{
    Fx::db()->table('role_permissions')->where('tenant_id', $tenant)
        ->where('permission_id', Fx::db()->table('permissions')->where('action', $permission)->value('id'))->delete();
    app(PermissionCacheVersion::class)->bumpGlobal();
}

it('links the person to the employee who has their email when the invitation asked for it', function () {
    $w = acceptLinkWorld();
    // The comparison is in lower case, on both sides.
    Fx::db()->table('employees')->where('id', $w['employee'])->update(['email' => 'Invited@Example.TEST']);

    acceptCall(ACCEPT_URI, acceptBody($w['inv']['token']))->assertOk();

    $linked = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'member.employee_linked')->value('new_values'), true);
    expect(Fx::db()->table('tenant_users')->where('id', $w['inv']['member'])->value('employee_id'))->toBe($w['employee'])
        ->and(Fx::db()->table('employees')->where('id', $w['employee'])->value('user_id'))->toBe($w['inv']['user'])
        ->and($linked)->toEqual(['user_id' => $w['inv']['user'], 'employee_id' => $w['employee'], 'source' => 'invitation', 'invitation_id' => $w['inv']['invitation']])
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.employee_link_skipped')->exists())->toBeFalse();
})->group('auth', 'tenant');

it('does not link when the invitation did not ask for it, even if an employee has that email', function () {
    $w = acceptLinkWorld(ask: false);

    acceptCall(ACCEPT_URI, acceptBody($w['inv']['token']))->assertOk();

    expect(Fx::db()->table('tenant_users')->where('id', $w['inv']['member'])->value('employee_id'))->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $w['employee'])->value('user_id'))->toBeNull()
        ->and(Fx::db()->table('audit_logs')->whereIn('action', ['member.employee_linked', 'invitation.employee_link_skipped'])->exists())->toBeFalse();
})->group('auth', 'tenant');

it('accepts all the same, with no link and the reason in the audit log, when the person cannot be linked', function (string $case, string $reason) {
    $grants = ['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => $case === 'inviter reaches only their own department' ? 'DEPARTMENT' : 'TENANT'];
    $w = acceptLinkWorld($grants);
    $tenant = $w['tenant'];

    match ($case) {
        'no employee has that email' => Fx::db()->table('employees')->where('id', $w['employee'])->update(['email' => 'someone.else@example.test']),
        'the employee was deleted' => Fx::db()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => now()]),
        'the employee has left' => Fx::db()->table('employees')->where('id', $w['employee'])->update(['status' => 'TERMINATED']),
        'the employee is linked to someone else' => Fx::membership($tenant, Fx::user(), 'ACTIVE', $w['employee']),
        'the inviter lost member.update' => acceptWithdraw($tenant, 'member.update'),
        'the inviter lost employee.view' => acceptWithdraw($tenant, 'employee.view'),
        'the inviter is suspended' => Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $w['inviter']->id)->update(['status' => 'SUSPENDED']),
        'the inviter left the workspace' => Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $w['inviter']->id)->update(['deleted_at' => now()]),
        'there is no inviter any more' => Fx::db()->table('invitations')->where('id', $w['inv']['invitation'])->update(['invited_by_user_id' => null]),
        'inviter reaches only their own department' => null,
        default => throw new LogicException("Unknown case [{$case}]."),
    };

    acceptCall(ACCEPT_URI, acceptBody($w['inv']['token']))->assertOk();

    $skipped = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'invitation.employee_link_skipped')->value('new_values'), true);
    expect(Fx::db()->table('tenant_users')->where('id', $w['inv']['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('tenant_users')->where('id', $w['inv']['member'])->value('employee_id'))->toBeNull()
        ->and($skipped)->toEqual(['user_id' => $w['inv']['user'], 'reason' => $reason])
        ->and(Fx::db()->table('audit_logs')->where('action', 'member.employee_linked')->exists())->toBeFalse()
        ->and(Fx::db()->table('employees')->where('id', $w['employee'])->whereNotNull('user_id')->count())->toBe($case === 'the employee is linked to someone else' ? 1 : 0);
})->with([
    'no employee has that email' => ['no employee has that email', 'no_matching_employee'],
    'the employee was deleted' => ['the employee was deleted', 'no_matching_employee'],
    'the employee has left' => ['the employee has left', 'employee_terminated'],
    'the employee is linked to someone else' => ['the employee is linked to someone else', 'employee_already_linked'],
    'the inviter lost member.update' => ['the inviter lost member.update', 'inviter_cannot_link'],
    'the inviter lost employee.view' => ['the inviter lost employee.view', 'inviter_cannot_reach_employee'],
    'the inviter is suspended' => ['the inviter is suspended', 'inviter_cannot_link'],
    'the inviter left the workspace' => ['the inviter left the workspace', 'inviter_cannot_link'],
    'there is no inviter any more' => ['there is no inviter any more', 'inviter_cannot_link'],
    'inviter reaches only their own department' => ['inviter reaches only their own department', 'inviter_cannot_reach_employee'],
])->group('auth', 'tenant', 'sec');

it('lets an inviter with department scope link an employee of their own department, and no other', function () {
    $tenant = acceptWorkspace();
    $mine = Fx::department($tenant, 'MINE');
    $other = Fx::department($tenant, 'OTHER');
    $own = Fx::employee($tenant, 'E-own', $mine);
    $inviter = ScopeFixtures::person($tenant, $own, ['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => 'DEPARTMENT']);

    $linked = [];
    foreach ([['mine@example.test', $mine], ['other@example.test', $other]] as [$email, $department]) {
        $employee = Fx::employee($tenant, 'E-'.$email, $department);
        Fx::db()->table('employees')->where('id', $employee)->update(['email' => $email]);
        $inv = acceptInvitation($tenant, (string) $inviter->id, false, [], $email);
        Fx::db()->table('invitations')->where('id', $inv['invitation'])->update(['link_employee_by_email' => true]);

        acceptCall(ACCEPT_URI, acceptBody($inv['token']))->assertOk();
        $linked[$email] = Fx::db()->table('tenant_users')->where('id', $inv['member'])->value('employee_id') === $employee;
    }

    expect($linked)->toBe(['mine@example.test' => true, 'other@example.test' => false]);
})->group('auth', 'tenant', 'sec');

it('gives the same 404 to a token that is one character off at any position, and to one cut short or made longer', function () {
    config(['invitations.public_per_ip' => 100000]);
    $tenant = acceptWorkspace();
    $good = acceptInvitation($tenant, null, false, [], 'near@example.test');
    // Made the way the application makes them, so that the hash is the one the lookup computes.
    $made = Token::make();
    Fx::db()->table('invitations')->where('id', $good['invitation'])->update(['token_hash' => $made['hash']]);
    $good['token'] = $made['plain'];

    $near = [];
    foreach (range(0, strlen($good['token']) - 1) as $position) {
        $other = $good['token'];
        $other[$position] = $other[$position] === '0' ? '1' : '0';
        $near["position {$position}"] = $other;
    }
    foreach (range(1, strlen($good['token']) - 1) as $length) {
        $near["cut to {$length}"] = substr($good['token'], 0, $length);
    }
    $near['one more'] = $good['token'].'0';
    $near['the token twice'] = $good['token'].$good['token'];

    $answers = [];
    foreach ($near as $name => $token) {
        foreach ([INSPECT_URI, ACCEPT_URI] as $uri) {
            $response = acceptCall($uri, acceptBody($token));
            $answers[] = [$name, $uri, $response->getStatusCode(), json_encode($response->json())];
        }
    }

    // The invitation was never touched, and no answer is different from the first.
    expect(array_values(array_unique(array_column($answers, 2))))->toBe([404])
        ->and(count(array_unique(array_column($answers, 3))))->toBe(1)
        ->and(Fx::db()->table('invitations')->where('id', $good['invitation'])->whereNull('accepted_at')->exists())->toBeTrue()
        ->and(Fx::db()->table('tenant_users')->where('id', $good['member'])->value('status'))->toBe('INVITED');
})->group('auth', 'tenant', 'sec');
