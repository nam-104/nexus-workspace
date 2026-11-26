// Multi-tenant read load for P1-16.4-C: virtual users of 20 workspaces (the large perf-001 and 19 small ones) read the
// list endpoints at the same time, and every row of every response must belong to the workspace of the caller.
//
// Needs the output of k6-prepare.php (tokens and the id -> workspace map) and one or more running servers:
//   k6 run -e K6_DATA=k6-data.json -e PORTS=8101,8102,8103,8104 docs/evidence/P1-16/k6-tenants.js
// Optional: -e HOST=127.0.0.1 -e VUS=20 -e HOLD=2m -e FORGE_EVERY=20 (one iteration in N sends another workspace's id)

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Rate, Trend } from 'k6/metrics';

const data = JSON.parse(open(__ENV.K6_DATA || 'k6-data.json'));
const tenants = data.tenants;
const owners = data.owners;
const ports = (__ENV.PORTS || '8101').split(',');
const host = __ENV.HOST || '127.0.0.1';
const vus = Number(__ENV.VUS || 20);
// PHP's built-in server closes each connection and opens a new one to the database, so on Windows a fast loop runs out of
// local TCP ports (TIME_WAIT lasts 120 s): the think time keeps the rate near 50 requests a second.
const think = Number(__ENV.THINK || 0.3);
const forgeEvery = Number(__ENV.FORGE_EVERY || 20);

export const options = {
  scenarios: {
    read: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '20s', target: vus },
        { duration: __ENV.HOLD || '2m', target: vus },
        { duration: '10s', target: 0 },
      ],
      gracefulRampDown: '15s',
    },
  },
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  thresholds: {
    foreign_rows: ['count==0'],
    forged_answered_with_data: ['count==0'],
    wrong_status: ['rate==0'],
    http_req_failed: ['rate<0.01'],
  },
};

const foreignRows = new Counter('foreign_rows');
const rowsChecked = new Counter('rows_checked');
const forgedWithData = new Counter('forged_answered_with_data');
const forgedSent = new Counter('forged_sent');
const wrongStatus = new Rate('wrong_status');
const answers = new Counter('answers');
const endpointTime = {
  members: new Trend('duration_members', true),
  employees: new Trend('duration_employees', true),
  departments: new Trend('duration_departments', true),
  'audit-logs': new Trend('duration_audit_logs', true),
  roles: new Trend('duration_roles', true),
};

let logged = 0;
const pick = (n) => Math.floor(Math.random() * n);

function endpoint(tenant) {
  // The large workspace is read page by page and in big pages; the small ones have a single page.
  const page = tenant.large ? 1 + pick(40) : 1;
  const per = tenant.large ? 100 : 50;
  const paged = `per_page=${per}&page=${page}`;
  switch (pick(5)) {
    case 0: return ['members', `/api/v1/members?${paged}`];
    case 1: return ['employees', `/api/v1/employees?${paged}`];
    case 2: return ['departments', `/api/v1/departments?${paged}`];
    case 3: return ['audit-logs', `/api/v1/audit-logs?${paged}`];
    default: return ['roles', '/api/v1/roles'];
  }
}

function rowsOf(response) {
  try {
    const body = response.json();
    return Array.isArray(body.data) ? body.data : [];
  } catch (e) {
    return null;
  }
}

export default function () {
  run();
  sleep(think);
}

function run() {
  // Odd iterations are the large workspace, even ones walk through the small ones, so both kinds run side by side.
  const index = __ITER % 2 === 1 ? 0 : 1 + ((__VU + __ITER) % (tenants.length - 1));
  const tenant = tenants[index];
  const base = `http://${host}:${ports[(__VU + __ITER) % ports.length]}`;

  if (forgeEvery > 0 && __ITER % forgeEvery === forgeEvery - 1) {
    // Another workspace's id in the header, with this person's token: nothing of that workspace may come back.
    const other = tenants[(index + 1) % tenants.length];
    const forged = http.get(`${base}/api/v1/members?per_page=50`, {
      headers: { Authorization: `Bearer ${tenant.token}`, 'X-Tenant-ID': other.id, Accept: 'application/json' },
      tags: { name: 'forged' },
      responseCallback: http.expectedStatuses(401, 403, 404),
    });
    forgedSent.add(1);
    const refused = [401, 403, 404].includes(forged.status);
    wrongStatus.add(!refused);
    const rows = rowsOf(forged) || [];
    if (rows.length > 0) forgedWithData.add(1);
    return;
  }

  const [name, path] = endpoint(tenant);
  const response = http.get(base + path, {
    headers: { Authorization: `Bearer ${tenant.token}`, 'X-Tenant-ID': tenant.id, Accept: 'application/json' },
    tags: { name },
  });
  endpointTime[name].add(response.timings.duration);
  answers.add(1, { status: String(response.status) });
  if (response.status !== 200 && logged++ < 2) console.error(`${name} ${response.status} ${String(response.body).slice(0, 300)}`);

  const ok = check(response, { 'status is 200': (r) => r.status === 200 });
  wrongStatus.add(!ok);
  if (!ok) return;

  const rows = rowsOf(response);
  if (rows === null) {
    wrongStatus.add(true);
    return;
  }
  let foreign = 0;
  for (const row of rows) {
    // Mapped ids must belong to the caller's workspace. The audit entries of the large workspace are not mapped, but
    // each names an actor, who must be one of its members.
    const owner = owners[row.id];
    if (owner !== undefined && owner !== index) foreign++;
    if (name === 'audit-logs' && tenant.large && row.actor_id && owners[row.actor_id] !== 0) foreign++;
    if (name === 'audit-logs' && !tenant.large && owner !== index) foreign++;
  }
  rowsChecked.add(rows.length);
  if (foreign > 0) foreignRows.add(foreign);
}
