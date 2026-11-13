// Joins one private topic of the Supabase Realtime (Phoenix) server with a
// token read from a file (as the API issues them, POST /broadcasting/phoenix)
// and prints what arrives: a debugging aid for BROADCAST_CONNECTION=phoenix.
//
//   node scripts/listen-phoenix-topic.mjs <topic> <token file> [seconds]
import { readFileSync } from 'node:fs';
import { RealtimeClient } from '@supabase/realtime-js';

const [topic, tokenFile, seconds = '20'] = process.argv.slice(2);
const host = process.env.REALTIME_HOST ?? 'realtime-dev.192.168.1.13.nip.io:4000';
const token = readFileSync(tokenFile, 'utf8').trim();

const client = new RealtimeClient(`ws://${host}/socket`, { params: { apikey: token } });
await client.setAuth(token);
const room = client.channel(topic, { config: { private: true } });
room.on('broadcast', { event: '*' }, ({ event, payload }) => console.log(`RECEIVED ${event} ${JSON.stringify(payload)}`));
room.on('presence', { event: 'sync' }, () => {
  const members = Object.entries(room.presenceState()).map(([key, presences]) => `${key}:${JSON.stringify(presences[0])}`);
  console.log(`PRESENCE ${members.length} member(s) ${members.join(' | ').slice(0, 400)}`);
});
room.subscribe((status, error) => console.log(`STATUS ${status}${error ? ` ${error.message}` : ''}`));

setTimeout(() => {
  client.disconnect();
  process.exit(0);
}, Number(seconds) * 1000);
