<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-09: the token table as the application role sees it. Integration tokens belong to a tenant and are
// protected by row-level security; mobile tokens (no tenant) are not; Sanctum finds a token through a function.

/** A mobile token row: owned by a user, no tenant. */
function mobileTokenRow(string $userId, string $secret = 'mobile-secret'): string
{
    $id = (string) Str::uuid();
    Fx::db()->table('personal_access_tokens')->insert([
        'id' => $id, 'tokenable_type' => 'user', 'tokenable_id' => $userId, 'name' => 'phone',
        'token' => hash('sha256', $secret), 'abilities' => '["*"]',
    ]);

    return $id;
}

it('hides the integration tokens of every tenant when no tenant is chosen, but not mobile tokens', function () {
    $a = Fx::tenant();
    Fx::integrationToken($a);
    $mobile = mobileTokenRow(Fx::user());

    $visible = DB::connection('pgsql')->table('personal_access_tokens')->pluck('id')->all();

    expect($visible)->toBe([$mobile])
        ->and(Fx::db()->table('personal_access_tokens')->count())->toBe(2);
})->group('db', 'rls', 'sec');

it('shows an integration token only inside its own tenant', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $tokenA = Fx::integrationToken($a, 'A');
    $tokenB = Fx::integrationToken($b, 'B');
    $mobile = mobileTokenRow(Fx::user());

    $inA = Fx::asTenant($a, fn (ConnectionInterface $db) => $db->table('personal_access_tokens')->pluck('id')->all());
    $inB = Fx::asTenant($b, fn (ConnectionInterface $db) => $db->table('personal_access_tokens')->pluck('id')->all());

    expect($inA)->toEqualCanonicalizing([$tokenA, $mobile])
        ->and($inB)->toEqualCanonicalizing([$tokenB, $mobile]);
})->group('db', 'rls', 'sec');

it('does not let one tenant write, change or delete the integration token of another', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $tokenB = Fx::integrationToken($b, 'B');

    Fx::asTenant($a, function (ConnectionInterface $db) use ($a, $b, $tokenB) {
        $forB = fn () => $db->table('personal_access_tokens')->insert([
            'id' => (string) Str::uuid(), 'tokenable_type' => 'tenant', 'tokenable_id' => $b, 'tenant_id' => $b,
            'name' => 'planted', 'token' => hash('sha256', Str::random(20)),
        ]);
        expect(Fx::sqlState(fn () => $db->transaction($forB)))->toBe('42501');

        expect($db->table('personal_access_tokens')->where('id', $tokenB)->update(['name' => 'hacked']))->toBe(0)
            ->and($db->table('personal_access_tokens')->where('id', $tokenB)->delete())->toBe(0);

        // A token of its own cannot be handed to another tenant.
        $own = Fx::integrationToken($a, 'own');
        expect(Fx::sqlState(fn () => $db->transaction(fn () => $db->table('personal_access_tokens')->where('id', $own)->update(['tenant_id' => $b, 'tokenable_id' => $b]))))->toBe('42501');
    });

    expect(Fx::db()->table('personal_access_tokens')->where('id', $tokenB)->value('name'))->toBe('B');
})->group('db', 'rls', 'sec');

it('finds a token by its hash without any tenant context, and only by an exact hash', function () {
    $a = Fx::tenant();
    $integration = Fx::integrationToken($a, 'ERP', null, 'the-secret-of-the-erp');
    $mobile = mobileTokenRow(Fx::user(), 'the-secret-of-the-phone');
    $db = DB::connection('pgsql');

    $find = fn (string $secret) => $db->select('select id, tenant_id from find_personal_access_token(?)', [hash('sha256', $secret)]);

    expect(array_map(fn ($row) => [$row->id, $row->tenant_id], $find('the-secret-of-the-erp')))->toBe([[$integration, $a]])
        ->and(array_map(fn ($row) => $row->id, $find('the-secret-of-the-phone')))->toBe([$mobile])
        ->and($find('not a token'))->toBe([])
        ->and($find(''))->toBe([])
        // The function takes the hash: handing it the secret finds nothing.
        ->and($db->select('select id from find_personal_access_token(?)', ['the-secret-of-the-erp']))->toBe([])
        // A pattern is not a hash.
        ->and($db->select('select id from find_personal_access_token(?)', ['%']))->toBe([]);
})->group('db', 'rls', 'sec');

it('belongs to the role that bypasses row-level security, may be run by the application role, and by nobody else', function () {
    $db = DB::connection('pgsql_migrate');

    $info = $db->selectOne("select pg_get_userbyid(p.proowner) as owner, p.prosecdef as definer, has_function_privilege('nexus_app', p.oid, 'EXECUTE') as app_can, has_function_privilege('public', p.oid, 'EXECUTE') as public_can from pg_proc p where p.proname = 'find_personal_access_token'");

    expect($info->owner)->toBe('nexus_rls_bypass')
        ->and((bool) $info->definer)->toBeTrue()
        ->and((bool) $info->app_can)->toBeTrue()
        ->and((bool) $info->public_can)->toBeFalse();
})->group('db', 'rls', 'sec');

it('keeps a token consistent with its owner', function (array $row) {
    $a = Fx::tenant();
    $user = Fx::user();

    $columns = ['id' => (string) Str::uuid(), 'name' => 'x', 'token' => hash('sha256', Str::random(20))];
    $values = array_map(fn ($v) => $v === '{tenant}' ? $a : ($v === '{user}' ? $user : $v), $row);

    expect(Fx::sqlState(fn () => Fx::db()->table('personal_access_tokens')->insert([...$columns, ...$values])))->toBe('23514');
})->with([
    'a user token that names a tenant' => [['tokenable_type' => 'user', 'tokenable_id' => '{user}', 'tenant_id' => '{tenant}']],
    'a tenant token without a tenant' => [['tokenable_type' => 'tenant', 'tokenable_id' => '{tenant}', 'tenant_id' => null]],
    'a tenant token owned by another tenant' => [['tokenable_type' => 'tenant', 'tokenable_id' => '0198a1c2-0000-7000-8000-0000000000aa', 'tenant_id' => '{tenant}']],
    'an owner of another kind' => [['tokenable_type' => 'app', 'tokenable_id' => '{user}', 'tenant_id' => null]],
])->group('db', 'sec');

it('removes the tokens of a tenant with the tenant, and only forgets who made a token when that user goes', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $maker = Fx::user();
    $tokenA = Fx::integrationToken($a, 'A', $maker);
    $tokenB = Fx::integrationToken($b, 'B', $maker);

    Fx::db()->table('users')->where('id', $maker)->delete();
    expect(Fx::db()->table('personal_access_tokens')->where('id', $tokenA)->value('created_by_user_id'))->toBeNull()
        ->and(Fx::db()->table('personal_access_tokens')->whereIn('id', [$tokenA, $tokenB])->count())->toBe(2);

    Fx::db()->table('tenants')->where('id', $a)->delete();
    expect(Fx::db()->table('personal_access_tokens')->where('id', $tokenA)->exists())->toBeFalse()
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $tokenB)->exists())->toBeTrue();
})->group('db');
