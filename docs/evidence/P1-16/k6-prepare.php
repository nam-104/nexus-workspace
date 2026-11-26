<?php

// Prepares the multi-tenant k6 run on the data set of perf:seed: one token for a person of each of the first workspaces
// and a map from every id of members, employees, departments and (small workspaces') audit entries to the workspace that
// owns it, so the load script can prove that no response ever carries another workspace's row.
// Run from backend/: DB_DATABASE=nexus_perf PERF_USER_PASSWORD=... php ../docs/evidence/P1-16/k6-prepare.php [out.json] [tenants]

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../backend/vendor/autoload.php';

$app = require __DIR__.'/../../../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$admin = DB::connection('pgsql_admin');
$password = (string) getenv('PERF_USER_PASSWORD');
$count = (int) ($argv[2] ?? 20);

$tenants = [];
$owners = [];

foreach (range(1, $count) as $n) {
    $slug = sprintf('perf-%03d', $n);
    $id = (string) $admin->table('tenants')->where('slug', $slug)->value('id');
    if ($id === '') {
        fwrite(STDERR, "no workspace $slug\n");
        exit(1);
    }

    $request = Request::create('/api/v1/auth/tokens', 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
    ], json_encode(['email' => "m1.$slug@perf.example.test", 'password' => $password, 'device_name' => 'k6']));
    $response = $kernel->handle($request);
    $token = json_decode((string) $response->getContent(), true)['data']['token'] ?? null;
    $kernel->terminate($request, $response);
    if ($token === null) {
        fwrite(STDERR, "no token for $slug: ".$response->getContent()."\n");
        exit(1);
    }

    $tenants[] = ['slug' => $slug, 'id' => $id, 'token' => $token, 'large' => $n === 1];

    $index = $n - 1;
    foreach (['tenant_users' => 'user_id', 'employees' => 'id', 'departments' => 'id'] as $table => $column) {
        foreach ($admin->table($table)->where('tenant_id', $id)->pluck($column) as $owned) {
            $owners[$owned] = $index;
        }
    }
    // The large workspace's 200,000 audit entries stay out of the map; they name an actor of the workspace instead.
    if ($n > 1) {
        foreach ($admin->table('audit_logs')->where('tenant_id', $id)->pluck('id') as $owned) {
            $owners[$owned] = $index;
        }
    }
}

file_put_contents($argv[1] ?? 'k6-data.json', json_encode(['tenants' => $tenants, 'owners' => $owners]));
printf("%d workspaces, %d ids mapped\n", count($tenants), count($owners));
