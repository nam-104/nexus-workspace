<?php

namespace Tests\Support;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Tests\Support\SchemaFixtures as Fx;

/**
 * Set-up shared by the data scope tests: a small organisation, and people of it holding a scope.
 */
final class ScopeFixtures
{
    /**
     * A tenant with the departments HQ > (SALES > (NORTH > FIELD), SUPPORT) and an employee in each, two in SALES, and
     * one without a department.
     *
     * @return array{tenant: string, dept: array<string, string>, emp: array<string, string>}
     */
    public static function world(): array
    {
        $tenant = Fx::tenant();
        $dept = ['HQ' => Fx::department($tenant, 'HQ')];
        $dept['SALES'] = Fx::department($tenant, 'SALES', $dept['HQ']);
        $dept['NORTH'] = Fx::department($tenant, 'NORTH', $dept['SALES']);
        $dept['FIELD'] = Fx::department($tenant, 'FIELD', $dept['NORTH']);
        $dept['SUPPORT'] = Fx::department($tenant, 'SUPPORT', $dept['HQ']);

        $emp = [];
        foreach (['E-hq' => 'HQ', 'E-sales1' => 'SALES', 'E-sales2' => 'SALES', 'E-north' => 'NORTH', 'E-field' => 'FIELD', 'E-support' => 'SUPPORT', 'E-loose' => null] as $code => $in) {
            $emp[$code] = Fx::employee($tenant, $code, $in === null ? null : $dept[$in]);
        }

        return ['tenant' => $tenant, 'dept' => $dept, 'emp' => $emp];
    }

    /**
     * A person of the tenant, linked to an employee (or not), holding the given grants (or nothing). Their password is
     * "password", so they can get a token.
     *
     * An employee belongs to one member, so two people cannot share one: with $takeOver the employee is taken from its
     * holder (for tests that make a new person per round), without it a second person on the same employee is an error.
     *
     * @param  array<string, string>  $grants  permission => scope
     */
    public static function person(string $tenant, ?string $employee, array $grants, bool $takeOver = false): User
    {
        $user = User::factory()->state(['password_hash' => 'password'])->create();
        if ($takeOver && $employee !== null) {
            Fx::releaseEmployee($tenant, $employee);
        }
        Fx::membership($tenant, (string) $user->id, 'ACTIVE', $employee);
        if ($grants !== []) {
            $role = Fx::role($tenant, 'scope_'.substr(md5((string) $user->id), 0, 8));
            foreach ($grants as $permission => $scope) {
                Fx::db()->table('role_permissions')->insert([
                    'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
                    'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
                ]);
            }
            Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => $role]);
        }

        return $user;
    }

    /**
     * The same scope on the two "view" permissions, or the given grants as they are.
     *
     * @param  array<string, string>|string  $scope
     * @return array<string, string>
     */
    public static function viewGrants(array|string $scope): array
    {
        return is_array($scope) ? $scope : ['employee.view' => $scope, 'department.view' => $scope];
    }

    /** The Bearer token of a phone sign-in. */
    public static function token(User $user): string
    {
        return (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');
    }
}
