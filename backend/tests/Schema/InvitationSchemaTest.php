<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P2-05, step 5.1: the tables of invitations, the function that finds one by the hash of its token, and the column
// that tells an account made for an invitation from one whose person chose a password.

const INVITATION_FOREIGN_KEY = '23503';
const INVITATION_UNIQUE = '23505';
const INVITATION_CHECK = '23514';

/**
 * A workspace with one member (not yet active), an open invitation for them and a role.
 *
 * @return array{tenant: string, user: string, member: string, invitation: string, role: string, hash: string}
 */
function invitationWorld(): array
{
    $tenant = Fx::tenant();
    $user = Fx::user();
    $member = Fx::membership($tenant, $user, 'INVITED');
    $hash = hash('sha256', Str::random(40));

    return [
        'tenant' => $tenant, 'user' => $user, 'member' => $member, 'role' => Fx::role($tenant, 'viewer'), 'hash' => $hash,
        'invitation' => Fx::invitation($tenant, $member, 'invited@example.test', $hash),
    ];
}

it('refuses an invitation, or a role of one, that reaches into another workspace', function () {
    $a = invitationWorld();
    $b = invitationWorld();

    // Control: the same references inside one workspace are accepted.
    expect(Fx::sqlState(fn () => Fx::invitationRole($a['tenant'], $a['invitation'], $a['role'])))->toBeNull();

    expect(Fx::sqlState(fn () => Fx::invitation($a['tenant'], $b['member'])))->toBe(INVITATION_FOREIGN_KEY)
        ->and(Fx::sqlState(fn () => Fx::invitationRole($a['tenant'], $b['invitation'], $a['role'])))->toBe(INVITATION_FOREIGN_KEY)
        ->and(Fx::sqlState(fn () => Fx::invitationRole($a['tenant'], $a['invitation'], $b['role'])))->toBe(INVITATION_FOREIGN_KEY);
})->group('db', 'sec');

it('keeps the email in lower case, the token hash the shape of a SHA-256 and unique, and an invitation from ending twice', function () {
    $w = invitationWorld();
    $other = Fx::membership($w['tenant'], Fx::user(), 'INVITED');

    foreach (['Invited@Example.test', 'MIXED@example.test'] as $email) {
        expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $other, $email)))->toBe(INVITATION_CHECK, $email);
    }
    // 63 digits and a newline are 64 characters, so only the pattern can refuse it; one more is too long for the column.
    foreach (['abc', strtoupper(hash('sha256', 'x')), str_repeat('g', 64), str_repeat('a', 63)."\n", ''] as $shape) {
        expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $other, 'ok@example.test', $shape)))->toBe(INVITATION_CHECK, "token_hash [{$shape}]");
    }
    // The same hash twice, in any workspace.
    expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $other, 'ok@example.test', $w['hash'])))->toBe(INVITATION_UNIQUE);

    $update = fn (array $values) => fn () => Fx::db()->table('invitations')->where('id', $w['invitation'])->update($values);
    expect(Fx::sqlState($update(['accepted_at' => now(), 'revoked_at' => now()])))->toBe(INVITATION_CHECK)
        ->and(Fx::sqlState($update(['accepted_at' => now()])))->toBeNull();
})->group('db');

it('allows one open invitation per member: a new one only after the open one was accepted or revoked', function () {
    $w = invitationWorld();
    $other = Fx::membership($w['tenant'], Fx::user(), 'INVITED');

    expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $w['member'])))->toBe(INVITATION_UNIQUE)
        ->and(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $other)))->toBeNull();

    Fx::db()->table('invitations')->where('id', $w['invitation'])->update(['revoked_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $w['member'])))->toBeNull()
        ->and(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $w['member'])))->toBe(INVITATION_UNIQUE);

    Fx::db()->table('invitations')->where('tenant_user_id', $w['member'])->whereNull('revoked_at')->update(['accepted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::invitation($w['tenant'], $w['member'])))->toBeNull();
})->group('db');

it('takes the invitation of a member with the member, the roles of an invitation with it, and keeps the invitation when a role goes', function () {
    $w = invitationWorld();
    Fx::invitationRole($w['tenant'], $w['invitation'], $w['role']);

    Fx::db()->table('roles')->where('id', $w['role'])->delete();
    expect(Fx::db()->table('invitation_roles')->count())->toBe(0)
        ->and(Fx::db()->table('invitations')->where('id', $w['invitation'])->exists())->toBeTrue();

    $second = Fx::role($w['tenant'], 'second');
    Fx::invitationRole($w['tenant'], $w['invitation'], $second);
    Fx::db()->table('tenant_users')->where('id', $w['member'])->delete();
    expect(Fx::db()->table('invitations')->count())->toBe(0)
        ->and(Fx::db()->table('invitation_roles')->count())->toBe(0);
})->group('db');

it('removes the invitations of a tenant together with the tenant', function () {
    $w = invitationWorld();
    Fx::invitationRole($w['tenant'], $w['invitation'], $w['role']);

    Fx::db()->table('tenants')->where('id', $w['tenant'])->delete();

    expect(Fx::db()->table('invitations')->count())->toBe(0)->and(Fx::db()->table('invitation_roles')->count())->toBe(0);
})->group('db');

it('finds an invitation by the hash of its token with no tenant chosen, and tells only what accepting needs', function () {
    $w = invitationWorld();
    Fx::db()->table('invitations')->where('id', $w['invitation'])->update(['revoked_at' => now()]);
    $app = DB::connection('pgsql');

    // The application role, with no tenant context: the table shows nothing, the function shows the one invitation.
    expect($app->table('invitations')->count())->toBe(0);
    $found = $app->select('select * from find_invitation_by_token(?)', [$w['hash']]);

    expect($found)->toHaveCount(1)
        ->and(array_keys((array) $found[0]))->toBe(['id', 'tenant_id', 'expires_at', 'accepted_at', 'revoked_at'])
        ->and($found[0]->id)->toBe($w['invitation'])
        ->and($found[0]->tenant_id)->toBe($w['tenant'])
        ->and($found[0]->accepted_at)->toBeNull()
        ->and($found[0]->revoked_at)->not->toBeNull();
})->group('db', 'rls', 'sec');

it('finds nothing for a hash it does not know, whatever the text, and nothing by the token itself', function (string $given) {
    invitationWorld();

    expect(DB::connection('pgsql')->select('select * from find_invitation_by_token(?)', [$given]))->toBe([]);
})->with([
    'unknown hash' => [hash('sha256', 'nobody')],
    'empty' => [''],
    'SQL' => ["' OR '1'='1"],
    'a wildcard' => ['%'],
    'a prefix of a real hash' => [substr(hash('sha256', 'x'), 0, 10)],
])->group('db', 'rls', 'sec');

it('finds the invitation of the hash and not the one of the token that made it', function () {
    $token = bin2hex(random_bytes(32));
    $tenant = Fx::tenant();
    Fx::invitation($tenant, Fx::membership($tenant, Fx::user(), 'INVITED'), 'who@example.test', hash('sha256', $token));

    $app = DB::connection('pgsql');

    expect($app->select('select * from find_invitation_by_token(?)', [hash('sha256', $token)]))->toHaveCount(1)
        // Only the hash opens it: a copy of the table holds the hash, and the hash is no use as a token to anything that hashes it again.
        ->and($app->select('select * from find_invitation_by_token(?)', [$token]))->toBe([]);
})->group('db', 'sec');

it('lets the application role run the function and nobody else, and owns it with the BYPASSRLS role', function () {
    $row = Fx::db()->selectOne("select pg_get_userbyid(proowner) as owner, proacl::text as acl, prosecdef from pg_proc where proname = 'find_invitation_by_token'");

    expect($row->owner)->toBe('nexus_rls_bypass')
        ->and((bool) $row->prosecdef)->toBeTrue()
        ->and($row->acl)->toContain('nexus_app=X')
        // No "=X/..." entry: PUBLIC cannot run it.
        ->and($row->acl)->not->toMatch('/(^|[{,])=X/');
})->group('db', 'sec');

it('has a password_set_at that is empty for an account made without one, and filled for every account that existed', function () {
    // Back to before the migration of invitations (and every one after it, which build on its table), with two accounts of that time ...
    expect(Fx::rollbackFrom('2026_12_03_000001_create_invitations_tables'))->toBe(0);
    $created = '2026-01-15 08:30:00+00';
    foreach (['first', 'second'] as $name) {
        Fx::db()->table('users')->insert(['id' => (string) Str::uuid(), 'email' => "{$name}@example.test", 'password_hash' => 'x', 'full_name' => $name, 'created_at' => $created]);
    }

    // ... then forward again: both count as having chosen a password, from the day they were made.
    expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
    $rows = Fx::db()->table('users')->whereIn('email', ['first@example.test', 'second@example.test'])->get(['created_at', 'password_set_at']);

    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row->password_set_at)->not->toBeNull()->and($row->password_set_at)->toBe($row->created_at);
    }

    // An account made after that, without saying, is one nobody has a password for.
    Fx::db()->table('users')->insert(['id' => (string) Str::uuid(), 'email' => 'later@example.test', 'password_hash' => 'x', 'full_name' => 'later']);
    expect(Fx::db()->table('users')->where('email', 'later@example.test')->value('password_set_at'))->toBeNull();
})->group('db');
