// Multi-tenant read load for P2-12.5: virtual users of 20 workspaces (the large perf-001 and 19 small ones) read the
// endpoints of Phase 2 at the same time, and
//  - every row of every response must belong to the workspace of the caller (employees, departments, positions, teams,
//    invitations, members), a forged X-Tenant-ID must be refused;
//  - in the large workspace three more people read employees, one at each of the scopes OWN, TEAM and DEPARTMENT: every
//    employee of their lists, and every row of their export file, must be one the scope allows (the codes were worked out
//    from the data by k6-prepare.php).
//
// Needs the output of k6-prepare.php and one or more running servers:
//   k6 run -e K6_DATA=k6-data.json -e PORTS=8101,8102,8103,8104 docs/evidence/P2-12/k6-phase2.js
// Optional: -e HOST=127.0.0.1 -e VUS=20 -e HOLD=2m -e THINK=0.3 -e FORGE_EVERY=20

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Rate, Trend } from 'k6/metrics';

const data = JSON.parse(open(__ENV.K6_DATA || 'k6-data.json'));
const tenants = data.tenants;
const owners = data.owners;
const teams = data.teams;
const personas = Object.fromEntries(Object.entries(data.personas).map(([name, p]) => [name, { token: p.token, codes: new Set(p.codes), size: p.codes.length }]));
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
    out_of_scope_rows: ['count==0'],
    forged_answered_with_data: ['count==0'],
    wrong_status: ['rate==0'],
    http_req_failed: ['rate<0.01'],
  },
};

const foreignRows = new Counter('foreign_rows');
const outOfScope = new Counter('out_of_scope_rows');
const rowsChecked = new Counter('rows_checked');
const scopeRowsChecked = new Counter('scope_rows_checked');
const forgedWithData = new Counter('forged_answered_with_data');
const forgedSent = new Counter('forged_sent');
const wrongStatus = new Rate('wrong_status');
const answers = new Counter('answers');
const trends = {};
for (const name of ['employees', 'employees-own', 'employees-team', 'employees-department', 'export-own', 'export-team', 'export-department', 'departments-tree', 'positions', 'teams', 'team-members', 'invitations', 'members']) {
  trends[name] = new Trend('duration_' + name.replace(/-/g, '_'), true);
}

let logged = 0;
const pick = (n) => Math.floor(Math.random() * n);
const pickOf = (list) => list[pick(list.length)];

// What a read of the tenant's owner asks for; the large workspace is read page by page and in big pages.
function ownerEndpoint(tenant) {
  const page = tenant.large ? 1 + pick(40) : 1;
  const per = tenant.large ? 100 : 50;
  const paged = `per_page=${per}&page=${page}`;
  switch (pick(7)) {
    case 0: return ['employees', `/api/v1/employees?${paged}`];
    case 1: return ['departments-tree', '/api/v1/departments/tree'];
    case 2: return ['positions', `/api/v1/positions?per_page=${per}`];
    case 3: return ['teams', `/api/v1/teams?per_page=${per}&page=${tenant.large ? 1 + pick(27) : 1}`];
    case 4: return ['invitations', `/api/v1/invitations?per_page=${per}&page=${tenant.large ? 1 + pick(15) : 1}&filter[status]=${pickOf(['open', 'expired', 'accepted', 'revoked'])}`];
    case 5: return tenant.large ? ['team-members', `/api/v1/teams/${pickOf(teams)}/members?per_page=100`] : ['members', `/api/v1/members?per_page=${per}`];
    default: return ['members', `/api/v1/members?per_page=${per}&page=${tenant.large ? 1 + pick(50) : 1}`];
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
  // Odd iterations are the large workspace, even ones walk through the small ones, so both kinds run side by side.
  if (__ITER % 2 === 1) {
    // One in three of the large workspace's reads is by a person of a narrow scope.
    if (__ITER % 6 === 3) scoped();
    else owner(0);
  } else {
    owner(1 + ((__VU + __ITER) % (tenants.length - 1)));
  }
  sleep(think);
}

function base() {
  return `http://${host}:${ports[(__VU + __ITER) % ports.length]}`;
}

function owner(index) {
  const tenant = tenants[index];

  if (forgeEvery > 0 && __ITER % forgeEvery === forgeEvery - 1) {
    // Another workspace's id in the header, with this person's token: nothing of that workspace may come back.
    const other = tenants[(index + 1) % tenants.length];
    const forged = http.get(`${base()}/api/v1/employees?per_page=50`, {
      headers: { Authorization: `Bearer ${tenant.token}`, 'X-Tenant-ID': other.id, Accept: 'application/json' },
      tags: { name: 'forged' },
      responseCallback: http.expectedStatuses(401, 403, 404),
    });
    forgedSent.add(1);
    wrongStatus.add(![401, 403, 404].includes(forged.status));
    if ((rowsOf(forged) || []).length > 0) forgedWithData.add(1);
    return;
  }

  const [name, path] = ownerEndpoint(tenant);
  const response = http.get(base() + path, {
    headers: { Authorization: `Bearer ${tenant.token}`, 'X-Tenant-ID': tenant.id, Accept: 'application/json' },
    tags: { name },
  });
  trends[name].add(response.timings.duration);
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
    // Every id that was mapped must belong to the caller's workspace. (team-members rows name an employee.)
    const id = name === 'team-members' ? row.employee_id : name === 'members' ? row.user_id || row.id : row.id;
    const owned = owners[id];
    if (owned !== undefined && owned !== index) foreign++;
  }
  rowsChecked.add(rows.length);
  if (foreign > 0) foreignRows.add(foreign);
}

// A person of the large workspace who sees employees at the OWN, TEAM or DEPARTMENT scope.
function scoped() {
  const scope = pickOf(['OWN', 'TEAM', 'DEPARTMENT']);
  const person = personas[scope];
  const tenant = tenants[0];
  const headers = { Authorization: `Bearer ${person.token}`, 'X-Tenant-ID': tenant.id, Accept: 'application/json' };
  const exporting = __ITER % 30 === 3;
  const name = (exporting ? 'export-' : 'employees-') + scope.toLowerCase();
  const path = exporting ? '/api/v1/employees/export' : `/api/v1/employees?per_page=100&page=${scope === 'DEPARTMENT' ? 1 + pick(Math.max(1, Math.ceil(person.size / 100))) : 1}`;

  // The built-in Member role has no employee.export: the file of the OWN person is refused, and refused with nothing in it.
  const expected = exporting && scope === 'OWN' ? 403 : 200;
  const response = http.get(base() + path, { headers, tags: { name }, responseCallback: http.expectedStatuses(expected) });
  trends[name].add(response.timings.duration);
  answers.add(1, { status: String(response.status) });
  if (response.status !== expected && logged++ < 2) console.error(`${name} ${response.status} ${String(response.body).slice(0, 300)}`);
  const ok = check(response, { 'status is the expected one': (r) => r.status === expected });
  wrongStatus.add(!ok);
  if (!ok) return;
  if (expected === 403) {
    if (String(response.body).includes('E-')) outOfScope.add(1);
    return;
  }

  let codes;
  if (exporting) {
    // The file: a header and a row per employee, the code first (no code holds a comma or a quote).
    const lines = String(response.body).replace(/^﻿/, '').split('\r\n').filter((line) => line !== '');
    codes = lines.slice(1).map((line) => line.split(',')[0]);
    // Everything the scope reaches is in the file: it has no pages.
    if (codes.length !== person.size) outOfScope.add(1);
  } else {
    const rows = rowsOf(response);
    if (rows === null) {
      wrongStatus.add(true);
      return;
    }
    codes = rows.map((row) => row.employee_code);
    // The list says how many the scope reaches.
    const total = response.json().meta.total;
    if (total !== person.size) outOfScope.add(1);
  }
  let bad = 0;
  for (const code of codes) if (!person.codes.has(code)) bad++;
  scopeRowsChecked.add(codes.length);
  if (bad > 0) outOfScope.add(bad);
}
