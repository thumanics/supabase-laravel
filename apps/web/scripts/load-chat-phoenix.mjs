// Load measure of the chat rooms on the Supabase Realtime (Phoenix) server:
// N clients join the private room of a channel as one of its members, M
// changes are broadcast the way the API does (batches of 100 through the
// HTTP API), and the script reports how many arrived, how fast and how late.
//
//   node scripts/load-chat-phoenix.mjs <channel id> <member user id> [clients=200] [messages=500]
//
// The secret comes from REALTIME_JWT_SECRET or from
// apps/api/production/realtime-phoenix/.secret.realtime.env; never printed.
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { RealtimeClient } from '@supabase/realtime-js';

const [channelId, userId, clientsArg = '200', messagesArg = '500'] = process.argv.slice(2);
const clients = Number(clientsArg);
const messages = Number(messagesArg);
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
  const body = `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode({ iat: now, exp: now + 900, ...claims })}`;
  return `${body}.${createHmac('sha256', key).update(body).digest('base64url')}`;
}

let received = 0;
const latencies = [];
const token = sign({ role: 'authenticated', sub: String(userId) });

function join() {
  return new Promise((resolve) => {
    const client = new RealtimeClient(`ws://${host}/socket`, { params: { apikey: token } });
    client.setAuth(token).then(() => {
      const room = client.channel(`chat:${channelId}`, { config: { private: true } });
      room.on('broadcast', { event: 'postgres_changes' }, ({ payload }) => {
        received++;
        latencies.push(Date.now() - payload.record.sent_at);
      });
      const timer = setTimeout(() => resolve({ client, joined: false }), 20000);
      room.subscribe((status) => {
        if (status === 'SUBSCRIBED' || status === 'CHANNEL_ERROR' || status === 'CLOSED') {
          clearTimeout(timer);
          resolve({ client, joined: status === 'SUBSCRIBED' });
        }
      });
    });
  });
}

const joinStarted = Date.now();
const sockets = [];
for (let index = 0; index < clients; index += 50) {
  sockets.push(...(await Promise.all(Array.from({ length: Math.min(50, clients - index) }, join))));
}
const joined = sockets.filter((socket) => socket.joined).length;
console.log(`clients joined: ${joined}/${clients} in ${((Date.now() - joinStarted) / 1000).toFixed(1)} s`);

const service = sign({ role: 'service_role' });
const statuses = {};
const started = Date.now();
for (let offset = 0; offset < messages; offset += 100) {
  const batch = Array.from({ length: Math.min(100, messages - offset) }, (_, index) => ({
    topic: `chat:${channelId}`,
    event: 'postgres_changes',
    private: true,
    payload: { type: 'INSERT', table: 'load_test', record: { id: `load-${offset + index}`, sent_at: Date.now() } }
  }));
  const response = await fetch(`http://${host}/api/broadcast`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${service}` },
    body: JSON.stringify({ messages: batch })
  });
  statuses[response.status] = (statuses[response.status] ?? 0) + 1;
}
const sentIn = (Date.now() - started) / 1000;

const expected = joined * messages;
const deadline = Date.now() + 30000;
while (received < expected && Date.now() < deadline) {
  await new Promise((resolve) => setTimeout(resolve, 100));
}
const seconds = (Date.now() - started) / 1000;
latencies.sort((a, b) => a - b);
const at = (share) => latencies[Math.min(latencies.length - 1, Math.floor(latencies.length * share))] ?? 0;

console.log(`broadcast requests: ${JSON.stringify(statuses)} sent in ${sentIn.toFixed(2)} s`);
console.log(`deliveries: ${received}/${expected} in ${seconds.toFixed(2)} s = ${Math.round(received / seconds)} per second`);
console.log(`latency ms: p50 ${at(0.5)}, p95 ${at(0.95)}, max ${latencies[latencies.length - 1] ?? 0}`);

sockets.forEach((socket) => socket.client.disconnect());
process.exit(0);
