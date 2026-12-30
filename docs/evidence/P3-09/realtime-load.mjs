// Load on a Reverb server of its own (never the dev one): many tenants connected at once, events for all of them mixed.
// It plays both sides: signs the channels and publishes as the backend does (ChannelName, ChannelSigner, PublishActivity),
// so all times are of one clock. Fails when one event reaches another tenant, is lost, or comes twice.
//
//   docker compose run -d --no-deps --name nexus-reverb-load -p 127.0.0.1:8099:8080 \
//     -e REVERB_APP_ID=load -e REVERB_APP_KEY=load-key -e REVERB_APP_SECRET=<32+ characters> reverb
//   LOAD_SECRET=<the same> node docs/evidence/P3-09/realtime-load.mjs [result.json]
//   docker rm -f nexus-reverb-load
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { writeFileSync } from 'node:fs';

const env = (name, fallback) => Number(process.env[name] ?? fallback);
const HOST = process.env.LOAD_HOST ?? '127.0.0.1:8099';
const [APP, KEY, SECRET] = ['load', 'load-key', process.env.LOAD_SECRET];
const TENANTS = env('TENANTS', 30), PEOPLE = env('PEOPLE', 30), RATE = env('RATE', 50), SECONDS = env('SECONDS', 20);
// A deliberate mistake, to see the check fail: every 50th event also goes to a channel of the next tenant.
const LEAK = process.env.LEAK === '1';
if (!SECRET) throw new Error('LOAD_SECRET is missing');

const hmac = (text) => createHmac('sha256', SECRET).update(text).digest('hex');
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const summary = (list) => {
  const sorted = [...list].sort((a, b) => a - b);
  const at = (q) => Number((sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * q))] ?? 0).toFixed(1));
  return { count: sorted.length, p50: at(0.5), p95: at(0.95), p99: at(0.99), max: at(1) };
};

async function publish(channels, name, data) {
  const body = JSON.stringify({ name, channels, data: JSON.stringify(data) });
  const path = `/apps/${APP}/events`;
  const query = `auth_key=${KEY}&auth_timestamp=${Math.floor(Date.now() / 1000)}&auth_version=1.0&body_md5=${createHash('md5').update(body).digest('hex')}`;
  const answer = await fetch(`http://${HOST}${path}?${query}&auth_signature=${hmac(`POST\n${path}\n${query}`)}`, {
    method: 'POST', body, headers: { 'Content-Type': 'application/json' },
  });
  await answer.text();
  if (answer.status !== 200) throw new Error(`publish: ${answer.status}`);
}

const seen = { foreign: 0, latency: [], errors: 0, closed: 0 };
let finishing = false;

/** Connected, and signed in to the four channels of a page with a board open. */
function connect(person) {
  const started = performance.now();
  return new Promise((resolve, reject) => {
    const socket = new WebSocket(`ws://${HOST}/app/${KEY}?protocol=7`);
    let left = person.channels.length, open = false;
    socket.onerror = () => reject(new Error('no connection'));
    socket.onclose = () => { if (open && !finishing) seen.closed++; reject(new Error('closed')); };
    socket.onmessage = ({ data }) => {
      const event = JSON.parse(data);
      if (event.event === 'pusher:connection_established') {
        const id = JSON.parse(event.data).socket_id;
        const channel_data = JSON.stringify({ user_id: person.id });
        for (const channel of person.channels) {
          socket.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel, channel_data, auth: `${KEY}:${hmac(`${id}:${channel}:${channel_data}`)}` } }));
        }
      } else if (event.event === 'pusher_internal:subscription_succeeded') {
        if (--left === 0) open = true, resolve({ socket, ready: performance.now() - started });
      } else if (event.event === 'pusher:ping') {
        socket.send(JSON.stringify({ event: 'pusher:pong' }));
      } else if (event.event === 'pusher:error') {
        seen.errors++;
        reject(new Error(data));
      } else if (event.event === 'task.updated') {
        const { tenant, sent, n } = JSON.parse(event.data);
        // Both by what is in it and by the channel it came on.
        if (tenant !== person.tenant || !event.channel.includes(person.tenant)) seen.foreign++;
        person.got.set(n, (person.got.get(n) ?? 0) + 1);
        seen.latency.push(performance.now() - sent);
      }
    };
  });
}

const tenants = Array.from({ length: TENANTS }, () => {
  const id = randomUUID(), base = `private-tenant.${id}.${randomUUID()}`, project = randomUUID();
  const people = Array.from({ length: PEOPLE }, () => {
    const user = randomUUID();
    return { id: user, tenant: id, got: new Map(), channels: [`${base}.tenant`, `${base}.user.${user}`, `${base}.project.${project}`, `${base}.project.${project}.tasks`] };
  });
  return { id, people, tasks: `${base}.project.${project}.tasks`, sent: 0 };
});
const everybody = tenants.flatMap((tenant) => tenant.people);

const ready = [];
for (let i = 0; i < everybody.length; i += 25) {
  for (const { ready: took } of await Promise.all(everybody.slice(i, i + 25).map(connect))) ready.push(took);
}
console.log(`${ready.length} connected`);

const answers = [], pending = [];
const start = performance.now(), total = RATE * SECONDS;
for (let n = 0; n < total; n++) {
  const wait = start + (n * 1000) / RATE - performance.now();
  if (wait > 0) await sleep(wait);
  const tenant = tenants[n % TENANTS];
  tenant.sent++;
  const sent = performance.now();
  const channels = [tenant.tasks, ...(LEAK && n % 50 === 0 ? [tenants[(n + 1) % TENANTS].tasks] : [])];
  pending.push(publish(channels, 'task.updated', { tenant: tenant.id, sent, n }).then(() => answers.push(performance.now() - sent)));
}
await Promise.all(pending);
const took = (performance.now() - start) / 1000;
await sleep(2000);

const expected = tenants.reduce((sum, tenant) => sum + tenant.sent * tenant.people.length, 0);
let twice = 0, lost = 0;
for (const tenant of tenants) {
  for (const person of tenant.people) {
    lost += Math.max(0, tenant.sent - person.got.size);
    for (const times of person.got.values()) twice += times - 1;
  }
}

// One more than the server takes (max_connections 1,000) is turned away, and the others stay.
let turnedAway = null;
if (process.env.FILL) {
  const spare = Array.from({ length: Number(process.env.FILL) - everybody.length + 5 }, () => ({ ...everybody[0], got: new Map() }));
  const outcomes = [];
  for (const person of spare) outcomes.push(await connect(person).then(() => 'in', () => 'away'));
  turnedAway = { tried: spare.length, in: outcomes.filter((o) => o === 'in').length, away: outcomes.filter((o) => o === 'away').length };
}

const closed = seen.closed; // of those that were let in
const result = {
  tenants: TENANTS, connections: ready.length, channelsEach: 4, eventsPublished: total, eventsPerSecond: Number((total / took).toFixed(1)),
  deliveriesExpected: expected, deliveries: seen.latency.length, foreign: seen.foreign, lost, twice, closed,
  msToConnectAndSubscribe: summary(ready), msPublishAnswered: summary(answers), msDelivered: summary(seen.latency), turnedAway,
};
console.log(JSON.stringify(result, null, 2));
if (process.argv[2]) writeFileSync(process.argv[2], JSON.stringify(result, null, 2) + '\n');
finishing = true;
process.exit(seen.foreign || lost || twice || closed || seen.latency.length !== expected ? 1 : 0);
