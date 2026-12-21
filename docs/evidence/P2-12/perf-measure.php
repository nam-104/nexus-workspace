<?php

// Measures the endpoints of Phase 2 on the large workspace of nexus_perf, as four people who see employees at four
// scopes (OWN, TEAM, DEPARTMENT, TENANT): wall time per request (median of N), number of queries, time spent in the
// database, and EXPLAIN (ANALYZE, BUFFERS) of every distinct SELECT of one request, run as the application role
// (nexus_app) with the tenant set, so row-level security is on, as it is for a real request.
// Needs the data set of perf:seed and perf:seed-organization in nexus_perf and the password it was written with:
//   cd backend && DB_DATABASE=nexus_perf PERF_USER_PASSWORD=... php ../docs/evidence/P2-12/perf-measure.php [result.json]
// (PERF_RUNS sets the number of measured runs per case, default 7.)

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../backend/vendor/autoload.php';

$app = require __DIR__.'/../../../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$admin = DB::connection('pgsql_admin');
$slug = 'perf-001';
$tenant = (string) $admin->table('tenants')->where('slug', $slug)->value('id');
$password = (string) getenv('PERF_USER_PASSWORD');

function call(Illuminate\Contracts\Http\Kernel $kernel, string $method, string $uri, array $headers = [], array $body = []): array
{
    $server = [];
    foreach ($headers as $k => $v) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
    }
    $server['HTTP_ACCEPT'] = 'application/json';
    $server['CONTENT_TYPE'] = 'application/json';
    $request = Request::create($uri, $method, [], [], [], $server, $body ? json_encode($body) : null);
    // One process serves every request here, and a guard keeps the person it found: without this every request would be
    // answered for the first one (as it is not in a real server, which starts afresh for each request).
    app('auth')->forgetGuards();
    $response = $kernel->handle($request);
    $content = (string) $response->getContent();
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), $content];
}

// The four people (docs/evidence/P2-12/index.md): member 1 is the owner, 2 holds the TEAM scope, 3 the DEPARTMENT scope
// (of a department high in the tree), 4 has the built-in Member role (OWN).
$people = ['TENANT' => 1, 'TEAM' => 2, 'DEPARTMENT' => 3, 'OWN' => 4];
$headers = [];
foreach ($people as $scope => $n) {
    [, $created] = call($kernel, 'POST', '/api/v1/auth/tokens', [], ['email' => "m{$n}.{$slug}@perf.example.test", 'password' => $password, 'device_name' => 'perf']);
    $token = json_decode($created, true)['data']['token'] ?? null;
    if ($token === null) {
        fwrite(STDERR, "no token for member {$n}: {$created}\n");
        exit(1);
    }
    $headers[$scope] = ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant];
}

$rootDepartment = (string) $admin->table('departments')->where('tenant_id', $tenant)->whereNull('parent_id')->value('id');
$someDepartment = (string) $admin->table('departments')->where('tenant_id', $tenant)->whereNotNull('parent_id')->orderBy('created_at')->value('id');
$bigTeam = (string) $admin->selectOne('select team_id from team_members where tenant_id = ? group by team_id order by count(*) desc, team_id limit 1', [$tenant])->team_id;
$importJob = (string) $admin->table('import_jobs')->where('tenant_id', $tenant)->orderBy('created_at')->value('id');

// [name, persona, uri]
$cases = [];
foreach (array_keys($people) as $scope) {
    $cases[] = ["employees page 1 ({$scope})", $scope, '/api/v1/employees?per_page=100'];
    $cases[] = ["employees search ({$scope})", $scope, '/api/v1/employees?per_page=100&filter[q]='.urlencode('Employee 12')];
    $cases[] = ["employees export ({$scope})", $scope, '/api/v1/employees/export'];
}
array_push(
    $cases,
    ['employees deep page 50 (TENANT)', 'TENANT', '/api/v1/employees?per_page=100&page=50'],
    ['employees deep page 20 (DEPARTMENT)', 'DEPARTMENT', '/api/v1/employees?per_page=100&page=20'],
    ['employees filter by department (TENANT)', 'TENANT', '/api/v1/employees?per_page=100&filter[department_id]='.$someDepartment],
    ['employees filter by root department (DEPARTMENT)', 'DEPARTMENT', '/api/v1/employees?per_page=100&filter[department_id]='.$rootDepartment],
    ['departments tree (TENANT)', 'TENANT', '/api/v1/departments/tree'],
    ['departments page 1 (TENANT)', 'TENANT', '/api/v1/departments?per_page=100'],
    ['positions (TENANT)', 'TENANT', '/api/v1/positions?per_page=100'],
    ['teams page 1 (TENANT)', 'TENANT', '/api/v1/teams?per_page=100'],
    ['teams page 1 (TEAM)', 'TEAM', '/api/v1/teams?per_page=100'],
    ['teams page 1 (DEPARTMENT)', 'DEPARTMENT', '/api/v1/teams?per_page=100'],
    ['teams page 1 (OWN: built-in member)', 'OWN', '/api/v1/teams?per_page=100'],
    ['teams filter by department (TENANT)', 'TENANT', '/api/v1/teams?per_page=100&filter[department_id]='.$someDepartment],
    ['team members of the biggest team (TENANT)', 'TENANT', '/api/v1/teams/'.$bigTeam.'/members?per_page=100'],
    ['invitations default (TENANT)', 'TENANT', '/api/v1/invitations'],
    ['invitations per_page=100 page 5', 'TENANT', '/api/v1/invitations?per_page=100&page=5'],
    ['invitations open', 'TENANT', '/api/v1/invitations?per_page=100&filter[status]=open'],
    ['invitations expired', 'TENANT', '/api/v1/invitations?per_page=100&filter[status]=expired'],
    ['invitations accepted', 'TENANT', '/api/v1/invitations?per_page=100&filter[status]=accepted'],
    ['invitations revoked, by e-mail', 'TENANT', '/api/v1/invitations?per_page=100&filter[status]=revoked&sort=email'],
    ['members page 1 (TENANT)', 'TENANT', '/api/v1/members?per_page=100'],
    ['members search', 'TENANT', '/api/v1/members?search='.urlencode('Member 123')],
    ['an import (TENANT)', 'TENANT', '/api/v1/employees/imports/'.$importJob],
);

$queries = [];
DB::listen(function ($q) use (&$queries) {
    $queries[] = ['sql' => $q->sql, 'bindings' => $q->bindings, 'ms' => $q->time, 'connection' => $q->connectionName];
});

/** @return array{nodes: list<string>, seq_scans: list<string>, exec_ms: float|null, shared_hit: int, shared_read: int} */
function summarise(array $plan): array
{
    $text = implode("\n", $plan);
    preg_match_all('/(Index Only Scan|Index Scan|Bitmap Index Scan|Seq Scan|Bitmap Heap Scan) (?:Backward )?(?:using (\S+) )?on (\w+)|(Bitmap Index Scan) on (\S+)/', $text, $found, PREG_SET_ORDER);
    $nodes = [];
    foreach ($found as $m) {
        $nodes[] = $m[1] !== '' ? trim($m[1].' '.($m[3] ?? '').($m[2] !== '' ? ' ('.$m[2].')' : '')) : trim($m[4].' '.$m[5]);
    }
    // A Seq Scan reads the whole table of the workspace; what it removes by filter says how much of it was wasted.
    $seq = [];
    foreach ($plan as $i => $line) {
        if (preg_match('/Seq Scan on (\w+)/', $line, $m)) {
            $next = implode(' ', array_slice($plan, $i, 4));
            preg_match('/actual time=\S+ rows=([\d.]+) loops=(\d+)/', $line, $a);
            preg_match('/Rows Removed by Filter: (\d+)/', $next, $r);
            $seq[] = $m[1].' (rows='.(int) (($a[1] ?? 0) * ($a[2] ?? 1)).', removed='.($r[1] ?? 0).')';
        }
    }
    preg_match('/Execution Time: ([\d.]+) ms/', $text, $e);
    preg_match_all('/shared hit=(\d+)/', $text, $hit);
    preg_match_all('/read=(\d+)/', $text, $read);

    return ['nodes' => array_values(array_unique($nodes)), 'seq_scans' => $seq, 'exec_ms' => isset($e[1]) ? (float) $e[1] : null, 'shared_hit' => (int) ($hit[1][0] ?? 0), 'shared_read' => (int) ($read[1][0] ?? 0)];
}

$runs = (int) (getenv('PERF_RUNS') ?: 7);
$result = [];

foreach ($cases as [$name, $persona, $uri]) {
    $h = $headers[$persona];
    call($kernel, 'GET', $uri, $h);
    $times = [];
    $db = [];
    $counts = [];
    $status = 0;
    $size = 0;
    for ($i = 0; $i < $runs; $i++) {
        $queries = [];
        $t = hrtime(true);
        [$status, $content] = call($kernel, 'GET', $uri, $h);
        $times[] = (hrtime(true) - $t) / 1e6;
        $db[] = array_sum(array_column($queries, 'ms'));
        $counts[] = count($queries);
        $size = strlen($content);
    }
    $last = $queries;
    sort($times);
    sort($db);
    $median = fn (array $a) => round($a[intdiv(count($a), 2)], 1);
    $rows = null;
    $body = json_decode($content, true);
    if (is_array($body) && isset($body['meta']['total'])) {
        $rows = ['returned' => count($body['data'] ?? []), 'total' => $body['meta']['total']];
    }

    // EXPLAIN (ANALYZE, BUFFERS) of each distinct SELECT of the last request, as the application role with the tenant set.
    $plans = [];
    $seen = [];
    foreach ($last as $q) {
        if (! preg_match('/^\s*select/i', $q['sql']) || isset($seen[$q['sql']])) {
            continue;
        }
        $seen[$q['sql']] = true;
        $plan = DB::transaction(function () use ($q, $tenant) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenant]);
            $explained = DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$q['sql'], $q['bindings']);

            return array_map(fn ($r) => array_values((array) $r)[0], $explained);
        });
        $plans[] = ['ms' => round($q['ms'], 2), 'sql' => $q['sql'], 'summary' => summarise($plan), 'plan' => $plan];
    }
    usort($plans, fn ($a, $b) => $b['ms'] <=> $a['ms']);
    foreach ($plans as $i => &$p) {
        if ($i >= 3) {
            unset($p['plan']);
        }
    }
    unset($p);

    $result[$name] = [
        'persona' => $persona, 'uri' => $uri, 'status' => $status, 'bytes' => $size, 'rows' => $rows,
        'wall_ms_median' => $median($times), 'wall_ms_max' => round(max($times), 1),
        'db_ms_median' => $median($db), 'queries' => $counts[0], 'plans' => $plans,
    ];
    $seqScans = array_merge(...array_map(fn ($p) => $p['summary']['seq_scans'], $plans) ?: [[]]);
    printf("%-52s %3d  %8.1f ms (db %7.1f)  q=%-3d %s%s\n", $name, $status, $median($times), $median($db), $counts[0], $rows ? "{$rows['returned']}/{$rows['total']} rows" : '', $seqScans ? '  SEQ: '.implode('; ', $seqScans) : '');
}

file_put_contents($argv[1] ?? 'perf_result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
