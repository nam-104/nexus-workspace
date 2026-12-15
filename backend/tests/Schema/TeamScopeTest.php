<?php

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\ScopedRecord;
use App\Shared\Exceptions\UnsupportedDataScopeException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-04, step 4.3: the TEAM data scope. A person with it reaches their own row and the rows of everybody who shares
// a team with them; never less than OWN, and never a team that was deleted.

/**
 * Employees ann, bob, cid, dee, eve, fay (fay was deleted), gus. Teams: alpha {ann, bob}, beta {bob, cid, fay}, old
 * {gus, ann} (deleted). dee, eve are in no team.
 *
 * @return array{tenant: string, emp: array<string, string>, team: array<string, string>}
 */
function teamScopeWorld(): array
{
    $tenant = Fx::tenant();
    $eng = Fx::department($tenant, 'ENG');
    $emp = [];
    foreach (['ann', 'bob', 'cid', 'dee', 'eve', 'fay', 'gus'] as $code) {
        $emp[$code] = Fx::employee($tenant, $code, $eng);
    }
    Fx::db()->table('employees')->where('id', $emp['fay'])->update(['deleted_at' => now()]);

    $team = ['alpha' => Fx::team($tenant, $eng, 'alpha'), 'beta' => Fx::team($tenant, $eng, 'beta'), 'old' => Fx::team($tenant, $eng, 'old')];
    foreach (['alpha' => ['ann', 'bob'], 'beta' => ['bob', 'cid', 'fay'], 'old' => ['gus', 'ann']] as $name => $members) {
        foreach ($members as $code) {
            Fx::teamMember($tenant, $team[$name], $emp[$code]);
        }
    }
    Fx::db()->table('teams')->where('id', $team['old'])->update(['deleted_at' => now()]);

    return ['tenant' => $tenant, 'emp' => $emp, 'team' => $team];
}

function teamScopeRequest(?object $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $caller);

    return $request;
}

/**
 * The employee codes a request reaches with employee.view: by the filtered query, and by asking about every employee.
 *
 * @return array{query: list<string>, records: list<string>}
 */
function teamScopeEmployees(string $tenant, Request $request): array
{
    return TenantRun::as($tenant, function () use ($request) {
        $filter = app(DataScopeFilter::class);
        $query = Employee::query();
        $filter->apply($query, $request, 'employee.view', ScopeColumns::employees());
        $covered = Employee::query()->get()->filter(fn ($employee) => $filter->covers($request, 'employee.view', $employee));

        return [
            'query' => array_values(array_map('strval', $query->orderBy('employee_code')->pluck('employee_code')->all())),
            'records' => array_values(array_map('strval', $covered->pluck('employee_code')->sort()->values()->all())),
        ];
    });
}

it('reaches the own row and the people who share a team, for lists and for single records alike', function (?string $me, array $reached) {
    $world = teamScopeWorld();
    $person = ScopeFixtures::person($world['tenant'], $me === null ? null : $world['emp'][$me], ['employee.view' => 'TEAM']);

    expect(teamScopeEmployees($world['tenant'], teamScopeRequest($person)))->toBe(['query' => $reached, 'records' => $reached]);
})->with([
    'in one team' => ['ann', ['ann', 'bob']],      // the deleted team "old" adds nobody
    'in two teams' => ['bob', ['ann', 'bob', 'cid']], // fay is deleted
    'in a team of two' => ['cid', ['bob', 'cid']],
    'in no team: still the own row' => ['dee', ['dee']],
    'only in a deleted team: still the own row' => ['gus', ['gus']],
    'a deleted employee' => ['fay', []],
    'no employee at all' => [null, []],
])->group('db', 'scope', 'rbac');

it('stops reaching the people of a team the moment the person leaves it, and reaches new ones when they join', function () {
    $world = teamScopeWorld();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['cid'], ['employee.view' => 'TEAM']);
    $codes = fn () => teamScopeEmployees($world['tenant'], teamScopeRequest($person))['query'];

    expect($codes())->toBe(['bob', 'cid']);

    Fx::db()->table('team_members')->where('team_id', $world['team']['beta'])->where('employee_id', $world['emp']['cid'])->delete();
    expect($codes())->toBe(['cid']);

    Fx::teamMember($world['tenant'], $world['team']['alpha'], $world['emp']['cid']);
    expect($codes())->toBe(['ann', 'bob', 'cid']);
})->group('db', 'scope', 'rbac');

it('gives the widest of several roles: TEAM over OWN, DEPARTMENT over TEAM', function () {
    $world = teamScopeWorld();
    $viewId = Fx::db()->table('permissions')->where('action', 'employee.view')->value('id');
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['ann'], ['employee.view' => 'OWN']);
    $second = Fx::role($world['tenant'], 'wider');
    $third = Fx::role($world['tenant'], 'widest');
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $world['tenant'], 'role_id' => $second, 'data_scope' => 'TEAM', 'permission_id' => $viewId]);
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $world['tenant'], 'role_id' => $third, 'data_scope' => 'DEPARTMENT', 'permission_id' => $viewId]);
    $codes = fn () => teamScopeEmployees($world['tenant'], teamScopeRequest($person))['query'];

    expect($codes())->toBe(['ann']);

    Fx::db()->table('user_roles')->insert(['tenant_id' => $world['tenant'], 'user_id' => $person->id, 'role_id' => $second]);
    app(PermissionCacheVersion::class)->bumpGlobal();
    expect($codes())->toBe(['ann', 'bob']);

    // Everybody of the department, in a team or not: the department scope is the wider one.
    Fx::db()->table('user_roles')->insert(['tenant_id' => $world['tenant'], 'user_id' => $person->id, 'role_id' => $third]);
    app(PermissionCacheVersion::class)->bumpGlobal();
    expect($codes())->toBe(['ann', 'bob', 'cid', 'dee', 'eve', 'gus']);
})->group('db', 'scope', 'rbac');

it('narrows the table of teams to the teams the person is in, and checks a single team the same way', function () {
    $world = teamScopeWorld();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['bob'], ['employee.view' => 'TEAM']);
    $request = teamScopeRequest($person);
    $record = fn (string $team) => new class($team) implements ScopedRecord
    {
        public function __construct(private readonly string $team) {}

        public function scopeEmployeeId(): ?string
        {
            return null;
        }

        public function scopeDepartmentId(): ?string
        {
            return null;
        }

        public function scopeTeamId(): string
        {
            return $this->team;
        }
    };

    TenantRun::as($world['tenant'], function () use ($world, $request, $record) {
        $filter = app(DataScopeFilter::class);
        $query = DB::table('teams');
        $filter->apply($query, $request, 'employee.view', ScopeColumns::teams());

        expect(array_values($query->orderBy('name')->pluck('name')->all()))->toBe(['alpha', 'beta'])
            ->and($filter->covers($request, 'employee.view', $record($world['team']['alpha'])))->toBeTrue()
            ->and($filter->covers($request, 'employee.view', $record($world['team']['beta'])))->toBeTrue()
            ->and($filter->covers($request, 'employee.view', $record($world['team']['old'])))->toBeFalse();
    });

    $outsider = ScopeFixtures::person($world['tenant'], $world['emp']['dee'], ['employee.view' => 'TEAM']);
    TenantRun::as($world['tenant'], function () use ($outsider) {
        $query = DB::table('teams');
        app(DataScopeFilter::class)->apply($query, teamScopeRequest($outsider), 'employee.view', ScopeColumns::teams());

        expect($query->count())->toBe(0);
    });
})->group('db', 'scope', 'rbac');

it('reaches nothing, with a warning and no error, when TEAM is given for rows that are no employee and no team', function () {
    $world = teamScopeWorld();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['ann'], ['department.view' => 'TEAM']);
    $request = teamScopeRequest($person);
    $logger = Log::spy();

    TenantRun::as($world['tenant'], function () use ($request) {
        $query = DB::table('departments');
        app(DataScopeFilter::class)->apply($query, $request, 'department.view', ScopeColumns::departments());

        $department = Department::query()->firstOrFail();

        expect($query->count())->toBe(0)
            ->and(app(DataScopeFilter::class)->covers($request, 'department.view', $department))->toBeFalse();
    });

    $logger->shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'data_scope_team_not_applicable') && str_contains($message, 'department.view'))->atLeast()->once();
})->group('db', 'scope', 'rbac');

it('asks a fixed number of statements about teams, however many rows it checks', function () {
    $world = teamScopeWorld();
    foreach (range(1, 15) as $i) {
        Fx::teamMember($world['tenant'], $world['team']['alpha'], Fx::employee($world['tenant'], "x{$i}"));
    }
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['ann'], ['employee.view' => 'TEAM']);
    $request = teamScopeRequest($person);

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });

    $reached = teamScopeEmployees($world['tenant'], $request);

    // Everything in the tenant (22 employees) checked one by one, plus the list itself: the teams of the person and the
    // members of those teams are asked once each for the covers() calls (the list query reads team_members in a subquery).
    $asked = count(array_filter($log, fn (string $sql) => str_contains($sql, 'team_members')));
    expect(count($reached['records']))->toBe(17)
        ->and($reached['query'])->toBe($reached['records'])
        ->and($asked)->toBe(3); // teams of the person (once), members (once), the list subquery (once)
})->group('db', 'scope');

it('matches a naive walk of the memberships in memory on random data, for lists and for single records', function (int $seed) {
    mt_srand($seed);
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'D');

    $employees = [];
    foreach (range(0, 11) as $i) {
        $employees[$i] = ['id' => Fx::employee($tenant, sprintf('E%02d', $i), $department), 'deleted' => mt_rand(1, 6) === 1];
        if ($employees[$i]['deleted']) {
            Fx::db()->table('employees')->where('id', $employees[$i]['id'])->update(['deleted_at' => now()]);
        }
    }

    // Per team: whether it was deleted, and the indexes of its members.
    $teamDeleted = [];
    $teamMembers = [];
    foreach (range(0, 4) as $t) {
        $teamId = Fx::team($tenant, $department, "T{$t}");
        $teamDeleted[$t] = mt_rand(1, 5) === 1;
        $teamMembers[$t] = [];
        if ($teamDeleted[$t]) {
            Fx::db()->table('teams')->where('id', $teamId)->update(['deleted_at' => now()]);
        }
        foreach ($employees as $i => $employee) {
            if (mt_rand(1, 3) === 1) {
                $teamMembers[$t][] = $i;
                Fx::teamMember($tenant, $teamId, $employee['id']);
            }
        }
    }

    $live = array_keys(array_filter($employees, fn ($employee) => ! $employee['deleted']));
    foreach ([mt_rand(0, 11), mt_rand(0, 11), mt_rand(0, 11), mt_rand(0, 11)] as $me) {
        $person = ScopeFixtures::person($tenant, $employees[$me]['id'], ['employee.view' => 'TEAM'], takeOver: true);

        $want = [];
        if (! $employees[$me]['deleted']) {
            $want = [$me];
            foreach ($teamMembers as $t => $members) {
                if (! $teamDeleted[$t] && in_array($me, $members, true)) {
                    $want = [...$want, ...array_filter($members, fn ($i) => in_array($i, $live, true))];
                }
            }
            $want = array_values(array_unique($want));
        }
        $codes = collect($want)->map(fn (int $i) => sprintf('E%02d', $i))->sort()->values()->all();

        expect(teamScopeEmployees($tenant, teamScopeRequest($person)))->toBe(['query' => $codes, 'records' => $codes], "seed {$seed}, person E".sprintf('%02d', $me));
    }
})->with([1, 2, 3, 4, 5, 6])->group('db', 'scope', 'rbac');

it('still refuses to guess for PARTICIPANT', function () {
    $world = teamScopeWorld();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['ann'], ['employee.view' => 'PARTICIPANT']);

    expect(fn () => teamScopeEmployees($world['tenant'], teamScopeRequest($person)))->toThrow(UnsupportedDataScopeException::class, 'PARTICIPANT');
})->group('db', 'scope', 'rbac');

it('is a person-only scope: a caller that is not a person reaches nothing', function () {
    $world = teamScopeWorld();

    expect(teamScopeEmployees($world['tenant'], teamScopeRequest(null)))->toBe(['query' => [], 'records' => []]);
})->group('db', 'scope', 'rbac');
