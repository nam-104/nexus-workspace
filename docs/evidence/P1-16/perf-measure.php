<?php

// Measures the list endpoints on the large workspace of nexus_perf: wall time per request (median of N), number of
// queries, time spent in the database, and EXPLAIN (ANALYZE, BUFFERS) of the slowest queries of each endpoint.
// Needs the data set of perf:seed in the database nexus_perf and the password it was written with:
//   cd backend && DB_DATABASE=nexus_perf PERF_USER_PASSWORD=... php ../docs/evidence/P1-16/perf-measure.php [result.json]
// (PERF_RUNS sets the number of measured runs per endpoint, default 7.)

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../backend/vendor/autoload.php';

$app = require __DIR__.'/../../../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$admin = DB::connection('pgsql_admin');
$tenant = (string) $admin->table('tenants')->where('slug', 'perf-001')->value('id');
$lead = (string) $admin->table('roles')->where('tenant_id', $tenant)->where('code', 'perf_lead')->value('id');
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
    $response = $kernel->handle($request);
    $content = (string) $response->getContent();
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), $content];
}

[, $created] = call($kernel, 'POST', '/api/v1/auth/tokens', [], ['email' => 'm1.perf-001@perf.example.test', 'password' => $password, 'device_name' => 'perf']);
$token = json_decode($created, true)['data']['token'] ?? null;
if ($token === null) {
    fwrite(STDERR, "no token: $created\n");
    exit(1);
}
$headers = ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant];

$queries = [];
DB::listen(function ($q) use (&$queries) {
    $queries[] = ['sql' => $q->sql, 'bindings' => $q->bindings, 'ms' => $q->time, 'connection' => $q->connectionName];
});

$cases = [
    'members default (page 1)' => '/api/v1/members',
    'members per_page=100' => '/api/v1/members?per_page=100',
    'members deep page (page 50, per_page=100)' => '/api/v1/members?per_page=100&page=50',
    'members search "Member 123"' => '/api/v1/members?search='.urlencode('Member 123'),
    'members search by e-mail part' => '/api/v1/members?search='.urlencode('m49.perf'),
    'members filter by role perf_lead' => '/api/v1/members?filter[role_id]='.$lead,
    'members filter by role + search' => '/api/v1/members?filter[role_id]='.$lead.'&search='.urlencode('Member 1'),
    'members sort by created_at asc' => '/api/v1/members?sort=created_at&per_page=100',
    'members filter by status' => '/api/v1/members?filter[membership_status]=ACTIVE&per_page=100',
    'departments default' => '/api/v1/departments',
    'departments per_page=100' => '/api/v1/departments?per_page=100',
    'employees default' => '/api/v1/employees',
    'employees per_page=100' => '/api/v1/employees?per_page=100',
    'employees deep page (page 100, per_page=100)' => '/api/v1/employees?per_page=100&page=100',
    'roles' => '/api/v1/roles',
    'audit-logs default' => '/api/v1/audit-logs',
    'audit-logs deep page (page 1000, per_page=100)' => '/api/v1/audit-logs?per_page=100&page=1000',
    'audit-logs filter by action (filter[action])' => '/api/v1/audit-logs?filter[action]=role.created',
    'employees filter by department' => '/api/v1/employees?per_page=100&filter[department_id]='.$admin->table('departments')->where('tenant_id', $tenant)->orderBy('created_at')->value('id'),
    'audit-logs from/to window' => '/api/v1/audit-logs?per_page=100&from='.urlencode(date('c', time()-3600*24)).'&to='.urlencode(date('c')),
];

$runs = (int) (getenv('PERF_RUNS') ?: 7);
$result = [];

foreach ($cases as $name => $uri) {
    $queries = [];

    // one warm-up, then the measured runs
    call($kernel, 'GET', $uri, $headers);
    $times = [];
    $db = [];
    $counts = [];
    $status = 0;
    $size = 0;
    for ($i = 0; $i < $runs; $i++) {
        $queries = [];
        $t = hrtime(true);
        [$status, $content] = call($kernel, 'GET', $uri, $headers);
        $times[] = (hrtime(true) - $t) / 1e6;
        $db[] = array_sum(array_column($queries, 'ms'));
        $counts[] = count($queries);
        $size = strlen($content);
    }
    $last = $queries;
    sort($times);
    sort($db);
    $median = fn (array $a) => round($a[intdiv(count($a), 2)], 1);

    // EXPLAIN the three slowest queries of the last run under the application role with the tenant set
    usort($last, fn ($a, $b) => $b['ms'] <=> $a['ms']);
    $explains = [];
    foreach (array_slice($last, 0, 3) as $q) {
        if (! preg_match('/^\s*select/i', $q['sql'])) {
            continue;
        }
        $plan = DB::transaction(function () use ($q, $tenant) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenant]);
            $rows = DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$q['sql'], $q['bindings']);

            return array_map(fn ($r) => array_values((array) $r)[0], $rows);
        });
        $explains[] = ['ms' => round($q['ms'], 2), 'sql' => $q['sql'], 'plan' => $plan];
    }

    $result[$name] = [
        'uri' => $uri, 'status' => $status, 'bytes' => $size,
        'wall_ms_median' => $median($times), 'wall_ms_max' => round(max($times), 1),
        'db_ms_median' => $median($db), 'queries' => $counts[0], 'explains' => $explains,
    ];
    printf("%-52s %3d  %7.1f ms (db %6.1f)  q=%d  %d bytes\n", $name, $status, $median($times), $median($db), $counts[0], $size);
}

file_put_contents($argv[1] ?? 'perf_result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
