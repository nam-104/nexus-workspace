<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\EmployeeDirectory;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\TeamMembership;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-04, step 4.2: what the TEAM data scope needs to know: which teams an employee is in, who is in those teams,
// and which employees exist (for the module that may not read the employees table).

/**
 * A tenant with two departments and three teams: ann and bob are in "alpha" (ENG), bob and cid in "beta" (OPS, so
 * bob and cid work across departments), dee is in no team, nobody is in "gamma".
 *
 * @return array{tenant: string, eng: string, ops: string, alpha: string, beta: string, gamma: string, ann: string, bob: string, cid: string, dee: string}
 */
function teamWorld(): array
{
    $tenant = Fx::tenant();
    $eng = Fx::department($tenant, 'ENG');
    $ops = Fx::department($tenant, 'OPS');
    $alpha = Fx::team($tenant, $eng, 'alpha');
    $beta = Fx::team($tenant, $ops, 'beta');
    $gamma = Fx::team($tenant, $ops, 'gamma');
    [$ann, $bob, $cid, $dee] = array_map(fn (string $code) => Fx::employee($tenant, $code, $eng), ['ann', 'bob', 'cid', 'dee']);

    Fx::teamMember($tenant, $alpha, $ann);
    Fx::teamMember($tenant, $alpha, $bob);
    Fx::teamMember($tenant, $beta, $bob);
    Fx::teamMember($tenant, $beta, $cid);

    return compact('tenant', 'eng', 'ops', 'alpha', 'beta', 'gamma', 'ann', 'bob', 'cid', 'dee');
}

/**
 * @param  list<string>  $ids
 * @return list<string>
 */
function sortedIds(array $ids): array
{
    sort($ids);

    return $ids;
}

/**
 * @param  list<string>  $teamIds
 * @return list<string>
 */
function membersOfTeams(string $tenant, array $teamIds): array
{
    return TenantRun::as($tenant, fn () => sortedIds(app(TeamMembership::class)->memberIdsOf($teamIds)));
}

/**
 * The employee codes a query narrowed to the given teams returns.
 *
 * @param  list<string>  $teamIds
 * @return list<string>
 */
function employeeCodesInTeams(string $tenant, array $teamIds): array
{
    return TenantRun::as($tenant, function () use ($teamIds) {
        $query = Employee::query();
        app(TeamMembership::class)->whereEmployeeInTeams($query, 'employees.id', $teamIds);

        return array_values(array_map('strval', $query->orderBy('employee_code')->pluck('employee_code')->all()));
    });
}

/**
 * @param  list<string>  $employeeIds
 * @return list<string>
 */
function existingEmployeeIds(string $tenant, array $employeeIds): array
{
    return TenantRun::as($tenant, fn () => sortedIds(app(EmployeeDirectory::class)->existingIds($employeeIds)));
}

it('lists the teams of an employee, however many, and none for one who is in no team', function () {
    $w = teamWorld();
    $teams = fn (string $employee) => TenantRun::as($w['tenant'], fn () => sortedIds(app(TeamMembership::class)->teamIdsOf($employee)));

    expect($teams($w['ann']))->toBe([$w['alpha']])
        ->and($teams($w['bob']))->toBe(sortedIds([$w['alpha'], $w['beta']]))
        ->and($teams($w['dee']))->toBe([])
        ->and($teams('00000000-0000-7000-8000-000000000000'))->toBe([]);
})->group('db', 'scope');

it('does not count a soft-deleted team, for the employee or for the people in it', function () {
    $w = teamWorld();
    Fx::db()->table('teams')->where('id', $w['beta'])->update(['deleted_at' => now()]);

    $membership = fn () => TenantRun::as($w['tenant'], fn () => [
        sortedIds(app(TeamMembership::class)->teamIdsOf($w['bob'])),
        sortedIds(app(TeamMembership::class)->memberIdsOf([$w['beta']])),
        sortedIds(app(TeamMembership::class)->memberIdsOf([$w['alpha'], $w['beta']])),
    ]);

    expect($membership())->toBe([[$w['alpha']], [], sortedIds([$w['ann'], $w['bob']])]);
})->group('db', 'scope');

it('gives everybody in the given teams once, and nobody for no teams or an empty team', function () {
    $w = teamWorld();
    $members = fn (string ...$teams) => membersOfTeams($w['tenant'], array_values($teams));

    expect($members($w['alpha']))->toBe(sortedIds([$w['ann'], $w['bob']]))
        ->and($members($w['alpha'], $w['beta']))->toBe(sortedIds([$w['ann'], $w['bob'], $w['cid']])) // bob once
        ->and($members($w['gamma']))->toBe([])
        ->and($members())->toBe([]);
})->group('db', 'scope');

it('narrows a query to the employees of the given teams, the same set memberIdsOf gives', function () {
    $w = teamWorld();
    $codes = fn (string ...$teams) => employeeCodesInTeams($w['tenant'], array_values($teams));

    expect($codes($w['alpha']))->toBe(['ann', 'bob'])
        ->and($codes($w['beta']))->toBe(['bob', 'cid'])
        ->and($codes($w['alpha'], $w['beta']))->toBe(['ann', 'bob', 'cid'])
        ->and($codes($w['gamma']))->toBe([])
        ->and($codes())->toBe([]);
})->group('db', 'scope');

it('sees nothing of another tenant, and nothing at all without a tenant context', function () {
    $w = teamWorld();
    $other = teamWorld();

    expect(TenantRun::as($other['tenant'], fn () => app(TeamMembership::class)->memberIdsOf([$w['alpha']])))->toBe([])
        ->and(TenantRun::as($other['tenant'], fn () => app(TeamMembership::class)->teamIdsOf($w['ann'])))->toBe([])
        ->and(app(TeamMembership::class)->teamIdsOf($w['ann']))->toBe([])
        ->and(app(TeamMembership::class)->memberIdsOf([$w['alpha']]))->toBe([]);

    $query = Employee::query()->withoutGlobalScopes();
    app(TeamMembership::class)->whereEmployeeInTeams($query, 'employees.id', [$w['alpha']]);
    expect($query->count())->toBe(0);
})->group('db', 'scope', 'sec');

it('asks one statement for each answer, whatever the number of teams and people', function () {
    $w = teamWorld();
    foreach (range(1, 12) as $i) {
        Fx::teamMember($w['tenant'], $w['gamma'], Fx::employee($w['tenant'], "x{$i}", $w['eng']));
    }

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });

    $statements = function (Closure $ask) use (&$log, $w): int {
        $log = [];
        TenantRun::as($w['tenant'], fn () => $ask());

        return count(array_filter($log, fn (string $sql) => str_contains($sql, 'team_members')));
    };

    expect($statements(fn () => app(TeamMembership::class)->teamIdsOf($w['bob'])))->toBe(1)
        ->and($statements(fn () => app(TeamMembership::class)->memberIdsOf([$w['alpha'], $w['beta'], $w['gamma']])))->toBe(1)
        ->and($statements(function () use ($w) {
            $query = Employee::query();
            app(TeamMembership::class)->whereEmployeeInTeams($query, 'employees.id', [$w['alpha'], $w['gamma']]);

            return $query->count();
        }))->toBe(1);
})->group('db', 'scope');

it('tells which of the given ids belong to an employee who still exists in this tenant', function () {
    $w = teamWorld();
    $gone = Fx::employee($w['tenant'], 'gone', $w['eng']);
    Fx::db()->table('employees')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::employee(Fx::tenant(), 'foreign');
    $unknown = '00000000-0000-7000-8000-000000000000';

    $existing = fn (string ...$ids) => existingEmployeeIds($w['tenant'], array_values($ids));

    expect($existing($w['ann'], $gone, $foreign, $unknown, $w['cid']))->toBe(sortedIds([$w['ann'], $w['cid']]))
        ->and($existing())->toBe([]);
})->group('db', 'scope', 'sec');

it('narrows a query to the rows of employees who still exist, and the rows can still be counted', function () {
    $w = teamWorld();
    Fx::db()->table('employees')->where('id', $w['bob'])->update(['deleted_at' => now()]);
    $other = teamWorld();

    $live = TenantRun::as($w['tenant'], function () use ($w) {
        $query = DB::table('team_members')->where('team_id', $w['alpha']);
        app(EmployeeDirectory::class)->whereExist($query, 'team_members.employee_id');

        return [$query->count(), array_values($query->pluck('team_members.employee_id')->all())];
    });
    $foreign = TenantRun::as($w['tenant'], function () use ($other) {
        // Members of a team of another tenant: RLS hides the rows, and the employees are not this tenant's either.
        $query = DB::table('team_members')->where('team_id', $other['alpha']);
        app(EmployeeDirectory::class)->whereExist($query, 'team_members.employee_id');

        return $query->count();
    });

    expect($live)->toBe([1, [$w['ann']]])
        ->and($foreign)->toBe(0);
})->group('db', 'scope', 'sec');

it('knows the three columns a table can be narrowed by', function () {
    $teams = ScopeColumns::teams();

    expect([$teams->employee, $teams->department, $teams->team])->toBe([null, 'teams.department_id', 'teams.id'])
        ->and(ScopeColumns::employees()->team)->toBeNull()
        ->and(ScopeColumns::departments()->team)->toBeNull()
        ->and((new ScopeColumns(null, null, 'teams.id'))->team)->toBe('teams.id')
        ->and(fn () => new ScopeColumns(null, null, null))->toThrow(InvalidArgumentException::class);
})->group('scope');

it('says no team for an employee or a department record', function () {
    $w = teamWorld();

    TenantRun::as($w['tenant'], function () use ($w) {
        expect(Employee::query()->findOrFail($w['ann'])->scopeTeamId())->toBeNull()
            ->and(Department::query()->findOrFail($w['eng'])->scopeTeamId())->toBeNull();
    });
})->group('db', 'scope');
