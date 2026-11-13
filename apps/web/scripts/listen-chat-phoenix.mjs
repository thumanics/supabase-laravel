// Listens to the room of a chat channel on the Supabase Realtime (Phoenix)
// server as one account, and prints what arrives (a debugging aid).
//
//   node scripts/listen-chat-phoenix.mjs <channel id> <user id> [seconds]
//
// The secret comes from REALTIME_JWT_SECRET or from
// apps/api/production/realtime-phoenix/.secret.realtime.env; never printed.
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { RealtimeClient } from '@supabase/realtime-js';

const [channelId, userId, seconds = '20'] = process.argv.slice(2);
const host = process.env.REALTIME_HOST ?? 'realtime-dev.192.168.1.13.nip.io:4000';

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
const body = `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode({ role: 'authenticated', sub: String(userId), iat: now, exp: now + 600 })}`;
const token = `${body}.${createHmac('sha256', secret()).update(body).digest('base64url')}`;

const client = new RealtimeClient(`ws://${host}/socket`, { params: { apikey: token } });
await client.setAuth(token);
const room = client.channel(`chat:${channelId}`, { config: { private: true } });
room.on('broadcast', { event: 'postgres_changes' }, ({ payload }) => {
  console.log(`RECEIVED ${payload.type} ${payload.table} id=${payload.record?.id} body=${JSON.stringify(payload.record?.body)}`);
});
room.subscribe((status, error) => console.log(`STATUS ${status}${error ? ` ${error.message}` : ''}`));

setTimeout(() => {
  client.disconnect();
  process.exit(0);
}, Number(seconds) * 1000);
