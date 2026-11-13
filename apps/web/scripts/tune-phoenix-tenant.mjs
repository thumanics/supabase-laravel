// Reads, and with --apply raises, the limits of the tenant the Supabase
// Realtime (Phoenix) server seeded (`realtime-dev`). The seeded defaults
// (100 events per second, 200 concurrent users) are those of a demo.
//
//   node scripts/tune-phoenix-tenant.mjs            show the current limits
//   node scripts/tune-phoenix-tenant.mjs --apply    raise them
//
// Uses the management API of the server, with a token signed by its
// API_JWT_SECRET (REALTIME_JWT_SECRET or .secret.realtime.env; never printed).
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';

const host = process.env.REALTIME_HOST ?? 'realtime-dev.192.168.1.13.nip.io:4000';
const tenant = process.env.REALTIME_TENANT ?? 'realtime-dev';
const limits = {
  max_events_per_second: Number(process.env.MAX_EVENTS ?? 20000),
  max_concurrent_users: Number(process.env.MAX_USERS ?? 20000),
  max_joins_per_second: Number(process.env.MAX_JOINS ?? 2000),
  max_channels_per_client: Number(process.env.MAX_CHANNELS ?? 300),
  max_bytes_per_second: Number(process.env.MAX_BYTES ?? 50_000_000)
};

function secret() {
  if (process.env.REALTIME_JWT_SECRET) {
    return process.env.REALTIME_JWT_SECRET;
  }
  const file = readFileSync(new URL('../../api/production/realtime-phoenix/.secret.realtime.env', import.meta.url), 'utf8');
  const line = file.split(/\r?\n/).find((entry) => entry.startsWith('REALTIME_JWT_SECRET='));
  return line ? line.slice('REALTIME_JWT_SECRET='.length).trim() : '';
}

const encode = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
const now = Math.floor(Date.now() / 1000);
const body = `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode({ iat: now, exp: now + 300 })}`;
const token = `${body}.${createHmac('sha256', secret()).update(body).digest('base64url')}`;
const headers = { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` };
const url = `http://${host}/api/tenants/${tenant}`;

const show = (data) => Object.fromEntries(Object.keys(limits).map((name) => [name, data?.[name]]));

const before = await fetch(url, { headers });
const current = (await before.json().catch(() => ({})))?.data;
console.log(`read: ${before.status} ${JSON.stringify(show(current))}`);

if (process.argv.includes('--apply')) {
  const response = await fetch(url, { method: 'PUT', headers, body: JSON.stringify({ tenant: limits }) });
  const updated = (await response.json().catch(() => ({})))?.data;
  console.log(`update: ${response.status} ${JSON.stringify(show(updated))}`);
}
