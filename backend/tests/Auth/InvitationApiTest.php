<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Tenant\Application\Invitations\InvitationNotifier;
use App\Modules\Tenant\Application\Invitations\ManageInvitations;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DatabaseScan;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-05, step 5.2: making, listing, sending again and withdrawing invitations. Every case runs through the HTTP API
// as a person with a phone token. What the mail will carry is caught by a notifier that records it, so a test can see the
// token that left the system and compare it with what was kept.

const INVITATIONS_URI = '/api/v1/invitations';

/**
 * A notifier that only remembers what it was asked to send.
 *
 * @return object{sent: list<array{id: string, email: string, token: string}>}
 */
function inviteNotifier(): object
{
    $notifier = new class implements InvitationNotifier
    {
        /** @var list<array{id: string, email: string, token: string}> */
        public array $sent = [];

        public function send(Invitation $invitation, string $token): void
        {
            $this->sent[] = ['id' => $invitation->id, 'email' => $invitation->email, 'token' => $token];
        }
    };
    app()->instance(InvitationNotifier::class, $notifier);

    return $notifier;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function inviteCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A workspace, the built-in roles in it, and a person who may invite (and more, when grants are given).
 *
 * @param  array<string, string>  $grants  permission => scope
 * @return array{tenant: string, token: string, user: string}
 */
function inviteWorkspace(array $grants = ['member.invite' => 'TENANT'], bool $owner = false): array
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    $person = ScopeFixtures::person($tenant, null, $grants);
    if ($owner) {
        Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $person->id)->update(['is_owner' => true]);
    }

    return ['tenant' => $tenant, 'token' => ScopeFixtures::token($person), 'user' => (string) $person->id];
}

/**
 * A role of the workspace holding the given permissions, as a custom role would.
 *
 * @param  array<string, string>  $grants  permission => scope
 */
function inviteRole(string $tenant, string $code, array $grants = []): string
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
 * @param  list<string>  $roles
 * @return array<string, mixed>
 */
function inviteBody(string $email = 'binh@example.test', string $name = 'Binh Tran', array $roles = []): array
{
    return ['email' => $email, 'full_name' => $name] + ($roles === [] ? [] : ['role_ids' => $roles]);
}

// --- Making an invitation --------------------------------------------------------------------------------------

it('invites an address that has no account: an account for it, a waiting member, an invitation that keeps only the hash', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();

    $response = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('Binh@Example.TEST ', 'Binh Tran'))->assertCreated();

    $user = Fx::db()->table('users')->where('email', 'binh@example.test')->sole();
    $member = Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $user->id)->sole();
    $invitation = Fx::db()->table('invitations')->where('id', $response->json('data.id'))->sole();

    expect(array_keys($response->json('data')))->toBe(['id', 'email', 'status', 'expires_at', 'invited_by_user_id', 'role_ids', 'link_employee_by_email', 'created_at'])
        ->and($response->json('data.email'))->toBe('binh@example.test')
        ->and($response->json('data.status'))->toBe('open')
        ->and($response->json('data.invited_by_user_id'))->toBe($w['user'])
        ->and($response->json('data.role_ids'))->toBe([])
        ->and($user->full_name)->toBe('Binh Tran')
        ->and($user->password_set_at)->toBeNull()
        ->and($member->status)->toBe('INVITED')
        ->and((bool) $member->is_owner)->toBeFalse()
        ->and($member->employee_id)->toBeNull()
        ->and($invitation->tenant_user_id)->toBe($member->id)
        ->and($invitation->tenant_id)->toBe($w['tenant']);

    // The token went to the notifier once and is nowhere else: what is kept is its SHA-256.
    expect($notifier->sent)->toHaveCount(1)
        ->and($notifier->sent[0]['id'])->toBe($invitation->id)
        ->and($notifier->sent[0]['email'])->toBe('binh@example.test')
        ->and($notifier->sent[0]['token'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $notifier->sent[0]['token']))
        ->and($response->getContent())->not->toContain($notifier->sent[0]['token']);
    expect($response->getContent())->not->toContain($invitation->token_hash);

    $days = abs(now()->addDays(7)->diffInSeconds($invitation->expires_at, false));
    expect($days)->toBeLessThan(60);

    $audit = Fx::db()->table('audit_logs')->where('action', 'invitation.created')->sole();
    expect($audit->resource_id)->toBe($invitation->id)
        ->and($audit->actor_id)->toBe($w['user'])
        ->and(json_decode($audit->new_values, true)['email'])->toBe('binh@example.test')
        ->and($audit->new_values)->not->toContain($notifier->sent[0]['token']);
    expect($audit->new_values)->not->toContain($invitation->token_hash);
})->group('auth', 'tenant');

it('invites an address that has an account without touching it, and answers as it does for one that has none', function () {
    inviteNotifier();
    $w = inviteWorkspace();
    $existing = User::factory()->create(['full_name' => 'Real Name']);

    $new = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('fresh@example.test', 'Fresh Person'))->assertCreated();
    $known = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($existing->email, 'Another Name'))->assertCreated();

    $after = Fx::db()->table('users')->where('id', $existing->id)->sole();
    expect($after->full_name)->toBe('Real Name')
        ->and($after->password_set_at)->not->toBeNull()
        ->and(Fx::db()->table('users')->where('email', $existing->email)->count())->toBe(1)
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $existing->id)->value('status'))->toBe('INVITED')
        // Same status and same shape: whoever invites learns nothing about which addresses had an account.
        ->and($known->getStatusCode())->toBe($new->getStatusCode())
        ->and(array_keys($known->json('data')))->toBe(array_keys($new->json('data')));
})->group('auth', 'tenant', 'sec');

it('answers 409 already_member for an active or suspended member, and sends nothing', function (string $status) {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $member = User::factory()->create();
    Fx::membership($w['tenant'], (string) $member->id, $status);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($member->email))->assertStatus(409)->assertJsonPath('error.code', 'already_member');

    expect($notifier->sent)->toBe([])->and(Fx::db()->table('invitations')->count())->toBe(0);
})->with(['ACTIVE', 'SUSPENDED'])->group('auth', 'tenant');

it('invites again someone who was removed from the workspace', function () {
    inviteNotifier();
    $w = inviteWorkspace();
    $gone = User::factory()->create();
    Fx::membership($w['tenant'], (string) $gone->id, 'ACTIVE', null, true);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($gone->email))->assertCreated();

    expect(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $gone->id)->whereNull('deleted_at')->value('status'))->toBe('INVITED');
})->group('auth', 'tenant');

it('answers 422 invitation_not_possible for an account that is not active', function (string $status) {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $account = User::factory()->create(['status' => $status]);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($account->email))->assertUnprocessable()->assertJsonPath('error.code', 'invitation_not_possible');

    expect($notifier->sent)->toBe([])->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->count())->toBe(1); // the inviter only
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'tenant');

it('answers 409 invitation_exists while an invitation can still be accepted', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated();
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('BINH@example.test'))->assertStatus(409)->assertJsonPath('error.code', 'invitation_exists');

    expect($notifier->sent)->toHaveCount(1)->and(Fx::db()->table('invitations')->count())->toBe(1);
})->group('auth', 'tenant');

it('replaces an invitation that expired when the same person is invited again, so the person is never stuck', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $first = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated();
    Fx::db()->table('invitations')->where('id', $first->json('data.id'))->update(['expires_at' => now()->subMinute()]);

    $again = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated();

    $old = Fx::db()->table('invitations')->where('id', $first->json('data.id'))->sole();
    $new = Fx::db()->table('invitations')->where('id', $again->json('data.id'))->sole();
    expect($again->json('data.id'))->not->toBe($first->json('data.id'))
        ->and($old->revoked_at)->not->toBeNull()
        ->and($new->revoked_at)->toBeNull()
        ->and($new->tenant_user_id)->toBe($old->tenant_user_id) // the same waiting member
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('status', 'INVITED')->count())->toBe(1)
        ->and(Fx::db()->table('invitations')->whereNull('accepted_at')->whereNull('revoked_at')->count())->toBe(1)
        ->and($notifier->sent)->toHaveCount(2)
        // The expired link is dead and the new one is not the same.
        ->and($notifier->sent[0]['token'])->not->toBe($notifier->sent[1]['token'])
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.replaced')->where('resource_id', $first->json('data.id'))->exists())->toBeTrue();
})->group('auth', 'tenant');

it('counts only invitations that can still be accepted against the limit', function () {
    inviteNotifier();
    config(['invitations.max_open' => 2]);
    $w = inviteWorkspace();
    $invite = fn (string $email) => inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($email));

    $first = $invite('a@example.test')->assertCreated();
    $invite('b@example.test')->assertCreated();
    $invite('c@example.test')->assertStatus(409)->assertJsonPath('error.code', 'invitation_limit_reached');

    // One lapses: it holds no place any more, so the workspace can invite again ...
    Fx::db()->table('invitations')->where('id', $first->json('data.id'))->update(['expires_at' => now()->subSecond()]);
    $invite('c@example.test')->assertCreated();
    // ... and is full again.
    $invite('d@example.test')->assertStatus(409)->assertJsonPath('error.code', 'invitation_limit_reached');

    // Sending the lapsed one again takes a place, which there is none of; withdrawing another one makes room.
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI.'/'.$first->json('data.id').'/resend')->assertStatus(409)->assertJsonPath('error.code', 'invitation_limit_reached');
    $b = Fx::db()->table('invitations')->where('email', 'b@example.test')->value('id');
    inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI.'/'.$b)->assertNoContent();
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI.'/'.$first->json('data.id').'/resend')->assertOk()->assertJsonPath('data.status', 'open');
})->group('auth', 'tenant');

it('uses the limit of the configuration, a hundred by default', function () {
    expect(config('invitations.max_open'))->toBe(100)->and(config('invitations.expire_days'))->toBe(7);
})->group('auth');

it('counts the invitations of one workspace only', function () {
    inviteNotifier();
    config(['invitations.max_open' => 1]);
    $a = inviteWorkspace();
    $b = inviteWorkspace();

    inviteCall($a['token'], $a['tenant'], 'POST', INVITATIONS_URI, inviteBody('same@example.test'))->assertCreated();
    // The workspace of B is empty; the same address may be invited there too.
    inviteCall($b['token'], $b['tenant'], 'POST', INVITATIONS_URI, inviteBody('same@example.test'))->assertCreated();

    expect(Fx::db()->table('users')->where('email', 'same@example.test')->count())->toBe(1)
        ->and(Fx::db()->table('tenant_users')->where('status', 'INVITED')->count())->toBe(2);
})->group('auth', 'tenant');

// --- Roles ----------------------------------------------------------------------------------------------------

it('keeps the roles with the invitation and gives none of them yet', function () {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT', 'workspace.view' => 'TENANT']);
    $viewer = inviteRole($w['tenant'], 'viewer', ['workspace.view' => 'TENANT']);
    $plain = inviteRole($w['tenant'], 'plain');

    $response = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('binh@example.test', 'Binh', [$viewer, $plain]))->assertCreated();

    expect($response->json('data.role_ids'))->toBe(collect([$viewer, $plain])->sort()->values()->all())
        ->and(Fx::db()->table('invitation_roles')->where('invitation_id', $response->json('data.id'))->pluck('role_id')->all())->toEqualCanonicalizing([$viewer, $plain])
        ->and(Fx::db()->table('user_roles')->where('tenant_id', $w['tenant'])->whereIn('role_id', [$viewer, $plain])->count())->toBe(0);
})->group('auth', 'rbac', 'tenant');

it('needs role.assign to name roles, and refuses without it, creating nothing', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $role = inviteRole($w['tenant'], 'viewer');

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('binh@example.test', 'Binh', [$role]))->assertForbidden()->assertJsonPath('error.code', 'forbidden');

    expect($notifier->sent)->toBe([])
        ->and(Fx::db()->table('users')->where('email', 'binh@example.test')->exists())->toBeFalse()
        ->and(Fx::db()->table('invitations')->count())->toBe(0);
    // Without roles the same person may invite.
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated();
})->group('auth', 'rbac', 'tenant', 'sec');

it('applies the rules of the role screens to the roles of an invitation', function () {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT', 'workspace.view' => 'TENANT']);
    $wide = inviteRole($w['tenant'], 'wide', ['workspace.view' => 'TENANT', 'audit.view' => 'TENANT']);
    $admin = (string) Fx::db()->table('roles')->where('tenant_id', $w['tenant'])->where('code', 'admin')->value('id');
    $owner = (string) Fx::db()->table('roles')->where('tenant_id', $w['tenant'])->where('code', 'owner')->value('id');

    // A role that reaches further than the person who invites.
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('a@example.test', 'A', [$wide]))
        ->assertForbidden()->assertJsonPath('error.code', 'role_exceeds_your_permissions')->assertJsonPath('error.details.permissions', ['audit.view']);
    // The admin role only the owner gives, the owner role nobody.
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('b@example.test', 'B', [$admin]))->assertForbidden()->assertJsonPath('error.code', 'role_owner_only');
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('c@example.test', 'C', [$owner]))->assertUnprocessable()->assertJsonPath('error.code', 'owner_role_not_assignable');

    expect(Fx::db()->table('invitations')->count())->toBe(0)->and(Fx::db()->table('users')->whereIn('email', ['a@example.test', 'b@example.test', 'c@example.test'])->count())->toBe(0);

    // The owner of the workspace may give the admin role.
    $ownerActor = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT'], true);
    $ownerAdmin = (string) Fx::db()->table('roles')->where('tenant_id', $ownerActor['tenant'])->where('code', 'admin')->value('id');
    inviteCall($ownerActor['token'], $ownerActor['tenant'], 'POST', INVITATIONS_URI, inviteBody('d@example.test', 'D', [$ownerAdmin]))->assertCreated();
})->group('auth', 'rbac', 'tenant', 'sec');

it('answers 422 for a role that is not one of this workspace, a foreign one included', function () {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT']);
    $foreignTenant = Fx::tenant();
    $foreign = inviteRole($foreignTenant, 'foreign');
    $unknown = '0198a1c2-0000-7000-8000-0000000000ff';

    foreach ([$foreign, $unknown] as $role) {
        $response = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('binh@example.test', 'Binh', [$role]))->assertUnprocessable();
        expect($response->json('error.code'))->toBe('validation_failed')
            ->and($response->json('error.details.fields.role_ids.0'))->toContain($role);
    }

    expect(Fx::db()->table('invitations')->count())->toBe(0)->and(Fx::db()->table('users')->where('email', 'binh@example.test')->exists())->toBeFalse();
})->group('auth', 'rbac', 'tenant', 'sec');

// --- Input -----------------------------------------------------------------------------------------------------

it('refuses bad input with validation_failed, creating nothing', function (array $body) {
    $notifier = inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT']);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, $body)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    expect($notifier->sent)->toBe([])->and(Fx::db()->table('invitations')->count())->toBe(0);
})->with([
    'nothing' => [[]],
    'no address' => [['full_name' => 'Binh']],
    'no name' => [['email' => 'binh@example.test']],
    'not an address' => [['email' => 'binh', 'full_name' => 'Binh']],
    'address too long' => [['email' => str_repeat('a', 250).'@x.test', 'full_name' => 'Binh']],
    'address not a string' => [['email' => ['binh@example.test'], 'full_name' => 'Binh']],
    'empty name' => [['email' => 'binh@example.test', 'full_name' => '']],
    'name too long' => [['email' => 'binh@example.test', 'full_name' => str_repeat('a', 256)]],
    'control character in the name' => [['email' => 'binh@example.test', 'full_name' => "Bin\x07h"]],
    'roles not a list' => [['email' => 'binh@example.test', 'full_name' => 'Binh', 'role_ids' => 'x']],
    'role not a uuid' => [['email' => 'binh@example.test', 'full_name' => 'Binh', 'role_ids' => ['admin']]],
    'more than ten roles' => [['email' => 'binh@example.test', 'full_name' => 'Binh', 'role_ids' => array_map(fn (int $i) => sprintf('0198a1c2-0000-7000-8000-0000000001%02d', $i), range(1, 11))]],
])->group('auth', 'tenant', 'sec');

it('refuses someone without member.invite, someone not signed in and an integration token, on every route', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace(['member.view' => 'TENANT']);
    $invitation = Fx::invitation($w['tenant'], Fx::membership($w['tenant'], Fx::user(), 'INVITED'));
    $routes = [['GET', INVITATIONS_URI], ['POST', INVITATIONS_URI], ['POST', INVITATIONS_URI."/{$invitation}/resend"], ['DELETE', INVITATIONS_URI."/{$invitation}"]];
    $secret = 'invitation-secret';
    $integration = Fx::integrationToken($w['tenant'], 'ERP', null, $secret).'|'.$secret;

    foreach ($routes as [$method, $uri]) {
        inviteCall($w['token'], $w['tenant'], $method, $uri, inviteBody())->assertForbidden();
        inviteCall($integration, $w['tenant'], $method, $uri, inviteBody())->assertForbidden();
        Http::send($method, $uri, ['X-Tenant-ID' => $w['tenant']], inviteBody())->assertUnauthorized();
    }

    expect($notifier->sent)->toBe([])->and(Fx::db()->table('invitations')->whereNotNull('revoked_at')->exists())->toBeFalse();
})->group('auth', 'tenant', 'sec');

it('does not let a client set the workspace, the token, the expiry or the state of what it makes', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $other = Fx::tenant();
    $id = '0198a1c2-0000-7000-8000-0000000000aa';

    $response = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody() + [
        'id' => $id, 'tenant_id' => $other, 'token_hash' => str_repeat('a', 64), 'token' => str_repeat('b', 64), 'expires_at' => now()->addYears(5)->toIso8601String(),
        'accepted_at' => now()->toIso8601String(), 'revoked_at' => now()->toIso8601String(), 'invited_by_user_id' => $id, 'status' => 'ACTIVE',
    ])->assertCreated();

    $row = Fx::db()->table('invitations')->where('id', $response->json('data.id'))->sole();
    expect($row->id)->not->toBe($id)
        ->and($row->tenant_id)->toBe($w['tenant'])
        ->and($row->token_hash)->toBe(hash('sha256', $notifier->sent[0]['token']))
        ->and($row->accepted_at)->toBeNull()
        ->and($row->revoked_at)->toBeNull()
        ->and($row->invited_by_user_id)->toBe($w['user'])
        ->and(now()->addDays(8)->greaterThan($row->expires_at))->toBeTrue()
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $other)->count())->toBe(0);
})->group('auth', 'tenant', 'sec');

// --- Listing ---------------------------------------------------------------------------------------------------

it('lists the invitations, newest first, by state, with nothing secret in them', function () {
    inviteNotifier();
    $w = inviteWorkspace();
    $make = fn (string $email) => inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody($email))->assertCreated()->json('data.id');
    $open = $make('open@example.test');
    $lapsed = $make('lapsed@example.test');
    $withdrawn = $make('withdrawn@example.test');
    $accepted = $make('accepted@example.test');
    // They were made within one second: say which was first, so "newest first" is a fact and not a tie.
    foreach ([$open, $lapsed, $withdrawn, $accepted] as $minutesAgo => $id) {
        Fx::db()->table('invitations')->where('id', $id)->update(['created_at' => now()->subMinutes(10 - $minutesAgo)]);
    }
    Fx::db()->table('invitations')->where('id', $lapsed)->update(['expires_at' => now()->subHour()]);
    inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI.'/'.$withdrawn)->assertNoContent();
    Fx::db()->table('invitations')->where('id', $accepted)->update(['accepted_at' => now()]);
    $list = fn (string $query = '') => inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI.$query)->assertOk();

    $all = $list();
    expect($all->json('meta.total'))->toBe(4)
        ->and($all->json('data.*.id'))->toBe([$accepted, $withdrawn, $lapsed, $open])
        ->and(array_keys($all->json('data.0')))->toBe(['id', 'email', 'status', 'expires_at', 'invited_by_user_id', 'role_ids', 'link_employee_by_email', 'created_at'])
        ->and($all->getContent())->not->toContain('token')
        ->and($list('?filter[status]=open')->json('data.*.id'))->toBe([$open])
        ->and($list('?filter[status]=expired')->json('data.*.id'))->toBe([$lapsed])
        ->and($list('?filter[status]=accepted')->json('data.*.id'))->toBe([$accepted])
        ->and($list('?filter[status]=revoked')->json('data.*.id'))->toBe([$withdrawn])
        ->and($list('?sort=email&filter[status]=open')->json('data.*.email'))->toBe(['open@example.test'])
        ->and($list('?sort=email')->json('data.*.email'))->toBe(['accepted@example.test', 'lapsed@example.test', 'open@example.test', 'withdrawn@example.test'])
        ->and($list('?per_page=2&page=2')->json('data'))->toHaveCount(2);
})->group('auth', 'tenant');

it('refuses a state or a sort it does not know, and shows only the invitations of the own workspace', function () {
    inviteNotifier();
    $w = inviteWorkspace();
    $other = inviteWorkspace();
    inviteCall($other['token'], $other['tenant'], 'POST', INVITATIONS_URI, inviteBody('theirs@example.test'))->assertCreated();
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('mine@example.test'))->assertCreated();

    inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI.'?filter[status]=nope')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI.'?filter[email]=mine@example.test')->assertUnprocessable();
    inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI.'?sort=token_hash')->assertUnprocessable();

    expect(inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI)->assertOk()->json('data.*.email'))->toBe(['mine@example.test']);
})->group('auth', 'tenant', 'sec');

// --- Sending again -------------------------------------------------------------------------------------------

it('sends an invitation again with a new token and a new expiry, and the earlier token stops being the one kept', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $made = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated();
    $id = $made->json('data.id');
    Fx::db()->table('invitations')->where('id', $id)->update(['expires_at' => now()->addHour()]);
    $before = Fx::db()->table('invitations')->where('id', $id)->sole();

    $response = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI."/{$id}/resend")->assertOk();

    $after = Fx::db()->table('invitations')->where('id', $id)->sole();
    expect($response->json('data.id'))->toBe($id)
        ->and($response->json('data.status'))->toBe('open')
        ->and($after->token_hash)->not->toBe($before->token_hash)
        ->and($after->token_hash)->toBe(hash('sha256', $notifier->sent[1]['token']))
        ->and($notifier->sent)->toHaveCount(2)
        ->and($notifier->sent[1]['token'])->not->toBe($notifier->sent[0]['token'])
        ->and(abs(now()->addDays(7)->diffInSeconds($after->expires_at, false)))->toBeLessThan(60)
        ->and(Fx::db()->table('invitations')->where('token_hash', hash('sha256', $notifier->sent[0]['token']))->exists())->toBeFalse()
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.resent')->where('resource_id', $id)->exists())->toBeTrue();
})->group('auth', 'tenant');

it('brings an invitation that expired back to life when it is sent again', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $id = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated()->json('data.id');
    Fx::db()->table('invitations')->where('id', $id)->update(['expires_at' => now()->subDay()]);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI."/{$id}/resend")->assertOk()->assertJsonPath('data.status', 'open');

    expect($notifier->sent)->toHaveCount(2);
})->group('auth', 'tenant');

it('refuses to send again, or withdraw, an invitation that was accepted or withdrawn, and answers 404 for one that is not there', function () {
    $notifier = inviteNotifier();
    $w = inviteWorkspace();
    $foreignTenant = Fx::tenant();
    $foreign = Fx::invitation($foreignTenant, Fx::membership($foreignTenant, Fx::user(), 'INVITED'));
    $accepted = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('a@example.test'))->assertCreated()->json('data.id');
    $revoked = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('b@example.test'))->assertCreated()->json('data.id');
    Fx::db()->table('invitations')->where('id', $accepted)->update(['accepted_at' => now()]);
    inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI.'/'.$revoked)->assertNoContent();
    $sentBefore = count($notifier->sent);

    foreach ([$accepted, $revoked] as $id) {
        inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI."/{$id}/resend")->assertStatus(409)->assertJsonPath('error.code', 'invitation_not_open');
        inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI."/{$id}")->assertStatus(409)->assertJsonPath('error.code', 'invitation_not_open');
    }
    foreach (['0198a1c2-0000-7000-8000-0000000000ff', $foreign] as $id) {
        inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI."/{$id}/resend")->assertNotFound()->assertJsonPath('error.code', 'not_found');
        inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI."/{$id}")->assertNotFound();
    }

    expect($notifier->sent)->toHaveCount($sentBefore)
        ->and(Fx::db()->table('invitations')->where('id', $foreign)->value('revoked_at'))->toBeNull();
})->group('auth', 'tenant', 'sec');

// --- Withdrawing -----------------------------------------------------------------------------------------------

it('withdraws an invitation: it ends, the waiting member goes, the account and the audit stay', function () {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'role.assign' => 'TENANT']);
    $role = inviteRole($w['tenant'], 'plain');
    $id = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('binh@example.test', 'Binh', [$role]))->assertCreated()->json('data.id');
    $user = Fx::db()->table('users')->where('email', 'binh@example.test')->value('id');

    inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI.'/'.$id)->assertNoContent();

    expect(Fx::db()->table('invitations')->where('id', $id)->value('revoked_at'))->not->toBeNull()
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $user)->value('deleted_at'))->not->toBeNull()
        ->and(Fx::db()->table('users')->where('id', $user)->exists())->toBeTrue()
        // Nothing of the roles reached user_roles, so there is nothing to take back.
        ->and(Fx::db()->table('user_roles')->where('tenant_id', $w['tenant'])->where('user_id', $user)->count())->toBe(0)
        ->and(Fx::db()->table('audit_logs')->where('action', 'invitation.revoked')->where('resource_id', $id)->exists())->toBeTrue();

    // The same person can be invited again, as a new waiting member.
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('binh@example.test'))->assertCreated();
    expect(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $user)->whereNull('deleted_at')->value('status'))->toBe('INVITED');
})->group('auth', 'rbac', 'tenant');

it('withdraws an invitation that expired too', function () {
    inviteNotifier();
    $w = inviteWorkspace();
    $id = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated()->json('data.id');
    Fx::db()->table('invitations')->where('id', $id)->update(['expires_at' => now()->subDay()]);

    inviteCall($w['token'], $w['tenant'], 'DELETE', INVITATIONS_URI.'/'.$id)->assertNoContent();

    expect(Fx::db()->table('invitations')->where('id', $id)->value('revoked_at'))->not->toBeNull();
})->group('auth', 'tenant');

it('sends nothing when the invitation is refused', function () {
    $notifier = inviteNotifier();
    config(['invitations.max_open' => 1]);
    $w = inviteWorkspace();

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('a@example.test'))->assertCreated();
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('b@example.test'))->assertStatus(409);

    // Only the first reached the notifier; the second one's account and member were rolled back with it.
    expect($notifier->sent)->toHaveCount(1)
        ->and(Fx::db()->table('users')->where('email', 'b@example.test')->exists())->toBeFalse();
})->group('auth', 'tenant');

it('keeps the address in lower case in the use case itself, for a caller that is not the API', function () {
    inviteNotifier();
    $w = inviteWorkspace();

    $invitation = TenantRun::as($w['tenant'], fn () => app(ManageInvitations::class)->invite($w['user'], '  Mixed.Case@Example.TEST ', 'Mixed Case', []));

    expect($invitation->email)->toBe('mixed.case@example.test')
        ->and(Fx::db()->table('users')->where('email', 'mixed.case@example.test')->exists())->toBeTrue()
        ->and(Fx::db()->table('users')->where('email', 'Mixed.Case@Example.TEST')->exists())->toBeFalse();
})->group('auth', 'tenant');

// --- Asking to link the person to the employee with their email (task P2-06, step 6.3) -----------------------------

it('keeps the request to link with the invitation: off unless it is asked, and kept when the invitation is sent again', function () {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => 'TENANT']);

    $plain = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('plain@example.test'))->assertCreated();
    $asked = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('asked@example.test') + ['link_employee_by_email' => true])->assertCreated();

    expect($plain->json('data.link_employee_by_email'))->toBeFalse()
        ->and($asked->json('data.link_employee_by_email'))->toBeTrue()
        ->and(Fx::db()->table('invitations')->where('id', $asked->json('data.id'))->value('link_employee_by_email'))->toBeTrue()
        ->and(json_decode((string) Fx::db()->table('audit_logs')->where('resource_id', $asked->json('data.id'))->where('action', 'invitation.created')->value('new_values'), true)['link_employee_by_email'])->toBeTrue();

    $again = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI.'/'.$asked->json('data.id').'/resend')->assertOk();
    $list = inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI)->assertOk();

    expect($again->json('data.link_employee_by_email'))->toBeTrue()
        // By email: the list is newest first by the second, so the two may come in either order.
        ->and(collect((array) $list->json('data'))->pluck('link_employee_by_email', 'email')->sortKeys()->all())->toBe(['asked@example.test' => true, 'plain@example.test' => false]);
})->group('auth', 'tenant');

it('needs member.update and employee.view to ask for the link, and refuses without them, creating nothing', function (array $grants) {
    $notifier = inviteNotifier();
    $w = inviteWorkspace($grants);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody() + ['link_employee_by_email' => true])->assertForbidden();

    expect(Fx::db()->table('invitations')->where('tenant_id', $w['tenant'])->count())->toBe(0)
        ->and($notifier->sent)->toBe([])
        // Without asking, the same person invites as before.
        ->and(inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody())->assertCreated()->json('data.link_employee_by_email'))->toBeFalse();
})->with([
    'only member.invite' => [['member.invite' => 'TENANT']],
    'no member.update' => [['member.invite' => 'TENANT', 'employee.view' => 'TENANT']],
    'no employee.view' => [['member.invite' => 'TENANT', 'member.update' => 'TENANT']],
])->group('auth', 'tenant', 'sec');

it('answers 422 to a request to link that is not true or false', function (mixed $value) {
    inviteNotifier();
    $w = inviteWorkspace(['member.invite' => 'TENANT', 'member.update' => 'TENANT', 'employee.view' => 'TENANT']);

    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody() + ['link_employee_by_email' => $value])
        ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['link_employee_by_email']]]]);
})->with(['a word' => ['yes please'], 'an array' => [[true]], 'a number' => [7]])->group('auth', 'tenant', 'sec');

// --- Queries ----------------------------------------------------------------------------------------------------

it('reads the list with a constant number of queries, the roles of every invitation included', function () {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $w = inviteWorkspace();
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($w, &$log): array {
        $before = count($log);
        inviteCall($w['token'], $w['tenant'], 'GET', INVITATIONS_URI.'?per_page=100')->assertOk();

        return array_slice($log, $before);
    };
    $invite = function (int $i) use ($w): void {
        $role = Fx::role($w['tenant'], "list-role-{$i}");
        $invitation = Fx::invitation($w['tenant'], Fx::membership($w['tenant'], Fx::user(), 'INVITED'), "list{$i}@example.test");
        Fx::invitationRole($w['tenant'], $invitation, $role);
        Fx::invitationRole($w['tenant'], $invitation, Fx::role($w['tenant'], "list-extra-{$i}"));
    };

    // An empty page skips the select of the rows, so the baseline already has a few.
    $invite(1);
    $invite(2);
    $queries();
    $few = $queries();
    foreach (range(3, 32) as $i) {
        $invite($i);
    }
    $many = $queries();
    Carbon::setTestNow();

    // The rows are read with one query for the invitations and one for all their roles, whatever the page holds; only the
    // number of ? in that second query grows, so the statements are counted, not compared as text.
    expect(count($many))->toBe(count($few));
})->group('auth', 'tenant');

it('keeps the token of an invitation out of the whole database: only its hash is stored, when it is made and when it is sent again', function () {
    $w = inviteWorkspace();
    $notifier = inviteNotifier();

    $id = inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI, inviteBody('scan@example.test', 'Scan Person'))->assertCreated()->json('data.id');
    $first = $notifier->sent[0]['token'];
    // Looked at at once, not after the second token has taken the place of the first in the same column.
    $madeLeak = DatabaseScan::hits($first);
    Fx::db()->table('invitations')->where('id', $id)->update(['created_at' => now()->subMinutes(10)]);
    inviteCall($w['token'], $w['tenant'], 'POST', INVITATIONS_URI.'/'.$id.'/resend')->assertOk();
    $second = $notifier->sent[1]['token'];

    // The scan finds what is stored (the hash), so finding nothing for the token means something.
    expect($madeLeak)->toBe([])
        ->and(DatabaseScan::hits(hash('sha256', $second)))->toBe(['invitations.token_hash'])
        ->and($first)->not->toBe($second)
        ->and(DatabaseScan::hits($first))->toBe([])
        ->and(DatabaseScan::hits($second))->toBe([])
        // The token that was replaced no longer opens anything.
        ->and(Fx::db()->table('invitations')->where('id', $id)->value('token_hash'))->toBe(hash('sha256', $second));
})->group('auth', 'tenant', 'sec');
