<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The employee API as the tests of P2-03 call it: a person of a workspace with a phone token and the grants they hold,
 * and one request at a time (see Http).
 */
final class Employees
{
    public const URI = '/api/v1/employees';

    /** All ten employee permissions, each at the scope of the whole workspace. */
    public const ALL_GRANTS = [
        'employee.view' => 'TENANT', 'employee.create' => 'TENANT', 'employee.update' => 'TENANT', 'employee.delete' => 'TENANT',
        'employee.salary.view' => 'TENANT', 'employee.salary.update' => 'TENANT',
        'employee.contract.view' => 'TENANT', 'employee.contract.update' => 'TENANT',
        'employee.personal_data.view' => 'TENANT', 'employee.personal_data.update' => 'TENANT',
    ];

    /** A body with every field an employee has. */
    public const BODY = [
        'employee_code' => 'E-100',
        'full_name' => 'Jane Doe',
        'email' => 'jane@example.test',
        'phone' => '0901234567',
        'joined_date' => '2025-03-01',
        'salary' => ['amount' => 15000000, 'currency' => 'VND'],
        'contract' => ['type' => 'PERMANENT', 'start_date' => '2025-03-01', 'end_date' => null],
        'national_id' => '079201003456',
        'date_of_birth' => '1995-04-17',
        'address' => '12 Nguyen Hue, Ho Chi Minh City',
        'bank_account' => '9704221234567890',
    ];

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function call(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
    {
        return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
    }

    /**
     * A person of a workspace holding the given grants (all ten employee permissions at TENANT by default), with a token.
     *
     * @param  array<string, string>|null  $grants  permission => scope
     * @return array{0: string, 1: string} tenant, token
     */
    public static function person(?array $grants = null, ?string $tenant = null, ?string $ownEmployee = null): array
    {
        $tenant ??= SchemaFixtures::tenant();

        return [$tenant, ScopeFixtures::token(ScopeFixtures::person($tenant, $ownEmployee, $grants ?? self::ALL_GRANTS))];
    }

    /**
     * Creates an employee through the API (the full body, then the given fields over it) and returns its id.
     *
     * @param  array<string, mixed>  $body
     */
    public static function create(string $token, string $tenant, array $body = []): string
    {
        return (string) self::call($token, $tenant, 'POST', self::URI, [...self::BODY, ...$body])->assertCreated()->json('data.id');
    }

    /**
     * The needles that are found in the text: a test that expects none finds out which one leaked.
     *
     * @param  list<string>  $needles
     * @return list<string>
     */
    public static function foundIn(string $text, array $needles): array
    {
        return array_values(array_filter($needles, fn (string $needle): bool => str_contains($text, $needle)));
    }

    public static function auditCount(string $tenant, string $action): int
    {
        return SchemaFixtures::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', $action)->count();
    }
}
