// Live check of the chat rooms on the Supabase Realtime (Phoenix) server:
// a member of a channel joins its private room and receives a broadcast,
// an account that is not a member is refused.
//
//   node scripts/check-chat-phoenix.mjs <channel id> <member user id> <other user id>
//
// Reads the server secret from the environment (REALTIME_JWT_SECRET) or from
// apps/api/production/realtime-phoenix/.secret.realtime.env, never prints it.
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { RealtimeClient } from '@supabase/realtime-js';

const [channelId, memberId, outsiderId] = process.argv.slice(2);
const host = process.env.REALTIME_HOST ?? 'realtime-dev.192.168.1.13.nip.io:4000';

function secret() {
  if (process.env.REALTIME_JWT_SECRET) {
    return process.env.REALTIME_JWT_SECRET;
  }
  const file = readFileSync(new URL('../../api/production/realtime-phoenix/.secret.realtime.env', import.meta.url), 'utf8');
  const line = file.split(/\r?\n/).find((entry) => entry.startsWith('REALTIME_JWT_SECRET='));
  return line ? line.slice('REALTIME_JWT_SECRET='.length).trim() : '';
}

const key = secret();
const encode = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
function sign(claims) {
  const now = Math.floor(Date.now() / 1000);
  const body = `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode({ iss: 'check', iat: now, exp: now + 300, ...claims })}`;
  return `${body}.${createHmac('sha256', key).update(body).digest('base64url')}`;
}

function join(userId) {
  return new Promise((resolve) => {
    const token = sign({ role: 'authenticated', sub: String(userId) });
    const client = new RealtimeClient(`ws://${host}/socket`, { params: { apikey: token } });
    const received = [];
    client.setAuth(token).then(() => {
      const room = client.channel(`chat:${channelId}`, { config: { private: true } });
      room.on('broadcast', { event: 'postgres_changes' }, (message) => received.push(message.payload));
      const timer = setTimeout(() => resolve({ client, status: 'TIMED_OUT', received }), 12000);
      room.subscribe((status, error) => {
        if (status === 'SUBSCRIBED' || status === 'CHANNEL_ERROR' || status === 'CLOSED') {
          clearTimeout(timer);
          resolve({ client, status, error: error?.message ?? null, received });
        }
      });
    });
  });
}

const member = await join(memberId);
const outsider = await join(outsiderId);

const response = await fetch(`http://${host}/api/broadcast`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${sign({ role: 'service_role' })}` },
  body: JSON.stringify({
    messages: [{ topic: `chat:${channelId}`, event: 'postgres_changes', private: true, payload: { type: 'INSERT', record: { id: 'check' } } }]
  })
});
await new Promise((resolve) => setTimeout(resolve, 2500));

console.log(`member:   ${member.status}${member.error ? ` (${member.error})` : ''}, received ${member.received.length}`);
console.log(`outsider: ${outsider.status}${outsider.error ? ` (${outsider.error})` : ''}, received ${outsider.received.length}`);
console.log(`broadcast http: ${response.status}`);

member.client.disconnect();
outsider.client.disconnect();
const ok = member.status === 'SUBSCRIBED' && member.received.length === 1 && outsider.status !== 'SUBSCRIBED' && outsider.received.length === 0;
console.log(ok ? 'OK' : 'FAILED');
process.exit(ok ? 0 : 1);
