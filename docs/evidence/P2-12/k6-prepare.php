<?php

// Prepares the Phase 2 k6 run on the data set of perf:seed and perf:seed-organization:
//  - a token for the owner of each of the first workspaces, and for three people of the large one who see employees at
//    the OWN, TEAM and DEPARTMENT scopes, with the employee codes each of them is allowed to see (worked out here from
//    the data, not from the API: the own record, the people who share a team, the people of a department and below);
//  - a map from every id of employees, departments, positions, teams, invitations and members to the workspace that
//    owns it, so the load script can prove that no response ever carries another workspace's row;
//  - a few team ids of the large workspace, to read the people of a team.
// Run from backend/: DB_DATABASE=nexus_perf PERF_USER_PASSWORD=... php ../docs/evidence/P2-12/k6-prepare.php [out.json] [tenants]

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../backend/vendor/autoload.php';

$app = require __DIR__.'/../../../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$admin = DB::connection('pgsql_admin');
$password = (string) getenv('PERF_USER_PASSWORD');
$count = (int) ($argv[2] ?? 20);

function tokenOf(Illuminate\Contracts\Http\Kernel $kernel, string $email, string $password): string
{
    $request = Request::create('/api/v1/auth/tokens', 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
    ], json_encode(['email' => $email, 'password' => $password, 'device_name' => 'k6']));
    $response = $kernel->handle($request);
    $token = json_decode((string) $response->getContent(), true)['data']['token'] ?? null;
    $kernel->terminate($request, $response);
    if ($token === null) {
        fwrite(STDERR, "no token for {$email}: ".$response->getContent()."\n");
        exit(1);
    }

    return $token;
}

$tenants = [];
$owners = [];
$teams = [];
$personas = [];

foreach (range(1, $count) as $n) {
    $slug = sprintf('perf-%03d', $n);
    $id = (string) $admin->table('tenants')->where('slug', $slug)->value('id');
    if ($id === '') {
        fwrite(STDERR, "no workspace {$slug}\n");
        exit(1);
    }

    $tenants[] = ['slug' => $slug, 'id' => $id, 'token' => tokenOf($kernel, "m1.{$slug}@perf.example.test", $password), 'large' => $n === 1];

    $index = $n - 1;
    foreach (['tenant_users' => 'user_id', 'employees' => 'id', 'departments' => 'id', 'positions' => 'id', 'teams' => 'id', 'invitations' => 'id'] as $table => $column) {
        foreach ($admin->table($table)->where('tenant_id', $id)->pluck($column) as $owned) {
            $owners[$owned] = $index;
        }
    }

    if ($n === 1) {
        $teams = $admin->table('teams')->where('tenant_id', $id)->orderBy('id')->limit(60)->pluck('id')->all();
        $employeeOf = fn (int $member): string => (string) $admin->selectOne(
            'select tu.employee_id from tenant_users tu join users u on u.id = tu.user_id where tu.tenant_id = ? and u.email = ?',
            [$id, "m{$member}.{$slug}@perf.example.test"],
        )->employee_id;
        $codes = fn (array $ids): array => $admin->table('employees')->whereIn('id', $ids)->pluck('employee_code')->all();

        // OWN: the record of the person. TEAM: everybody who is in a team of the person (the person included).
        $own = $employeeOf(4);
        $mate = $employeeOf(2);
        $teamMates = $admin->select(
            'select distinct b.employee_id as id from team_members a join team_members b on b.tenant_id = a.tenant_id and b.team_id = a.team_id where a.tenant_id = ? and a.employee_id = ?',
            [$id, $mate],
        );
        // DEPARTMENT: the department of the person and every one below it.
        $lead = $employeeOf(3);
        $subtree = $admin->select(
            'with recursive d as (select department_id as id from employees where id = ? union all select c.id from departments c join d on c.parent_id = d.id where c.deleted_at is null)
             select e.id from employees e where e.tenant_id = ? and e.deleted_at is null and e.department_id in (select id from d)',
            [$lead, $id],
        );

        $personas = [
            'OWN' => ['token' => tokenOf($kernel, "m4.{$slug}@perf.example.test", $password), 'codes' => $codes([$own])],
            'TEAM' => ['token' => tokenOf($kernel, "m2.{$slug}@perf.example.test", $password), 'codes' => $codes(array_map(fn ($r) => $r->id, $teamMates))],
            'DEPARTMENT' => ['token' => tokenOf($kernel, "m3.{$slug}@perf.example.test", $password), 'codes' => $codes(array_map(fn ($r) => $r->id, $subtree))],
        ];
    }
}

file_put_contents($argv[1] ?? 'k6-data.json', json_encode(['tenants' => $tenants, 'owners' => $owners, 'teams' => $teams, 'personas' => $personas]));
printf("%d workspaces, %d ids mapped; allowed employees: OWN %d, TEAM %d, DEPARTMENT %d\n", count($tenants), count($owners), count($personas['OWN']['codes']), count($personas['TEAM']['codes']), count($personas['DEPARTMENT']['codes']));
