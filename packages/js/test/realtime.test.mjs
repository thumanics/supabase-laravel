import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it, mock } from 'node:test';
import { PhoenixSocket, createClient } from '../dist/esm/index.js';
import { FakeWebSocket, flush, mockFetch, tokenBody } from './helpers.mjs';

beforeEach(() => {
  FakeWebSocket.reset();
  mock.timers.enable({ apis: ['setTimeout', 'setInterval', 'Date'], now: 1_700_000_000_000 });
});
afterEach(() => mock.timers.reset());

const tick = async (ms) => {
  // Small steps with a flush in between: replies and microtasks happen as in real time.
  for (let left = ms; left > 0; left -= 5000) {
    mock.timers.tick(Math.min(5000, left));
    await flush();
  }
};

describe('Phoenix socket: connection, heartbeat, reconnection', () => {
  it('connects with vsn and the current params, appending /websocket', async () => {
    let token = 'a';
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket, params: () => ({ apikey: token }) });
    socket.connect();
    await flush();
    assert.equal(FakeWebSocket.instances[0].url, 'ws://rt.test/socket/websocket?apikey=a&vsn=1.0.0');
    assert.equal(socket.isOpen, true);
    socket.disconnect();
    token = 'b';
    assert.equal(socket.url(), 'ws://rt.test/socket/websocket?apikey=b&vsn=1.0.0');
  });

  it('sends heartbeats on the interval and stays open while they are answered', async () => {
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket, heartbeatIntervalMs: 25_000 });
    socket.connect();
    await flush();
    await tick(25_000);
    await tick(25_000);
    await tick(25_000);
    const ws = FakeWebSocket.instances[0];
    assert.equal(ws.eventsSent('heartbeat').length, 3);
    assert.equal(ws.eventsSent('heartbeat')[0].topic, 'phoenix');
    assert.equal(socket.isOpen, true);
    assert.equal(FakeWebSocket.instances.length, 1);
    socket.disconnect();
  });

  it('closes and reconnects with backoff when a heartbeat is not answered', async () => {
    FakeWebSocket.answerHeartbeat = false;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket, heartbeatIntervalMs: 10_000 });
    const closes = [];
    socket.onClose((event) => closes.push(event.reason));
    socket.connect();
    await flush();
    await tick(10_000); // heartbeat sent
    assert.equal(socket.isOpen, true);
    await tick(10_000); // still unanswered: dead
    assert.equal(socket.isOpen, false);
    assert.deepEqual(closes, ['heartbeat timeout']);
    await tick(999);
    assert.equal(FakeWebSocket.instances.length, 1);
    await tick(1);
    assert.equal(FakeWebSocket.instances.length, 2); // first retry after 1 s
    assert.equal(socket.isOpen, true);
    socket.disconnect();
  });

  it('backs off 1s, 2s, 5s, 10s then stays at 10s while the server is down', async () => {
    FakeWebSocket.autoOpen = false;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    const failNow = async () => {
      FakeWebSocket.instances.at(-1).drop();
      await flush();
    };
    await failNow();
    for (const [wait, expected] of [[1000, 2], [2000, 3], [5000, 4], [10_000, 5], [10_000, 6]]) {
      await tick(wait - 1);
      assert.equal(FakeWebSocket.instances.length, expected - 1, `before ${wait}`);
      await tick(1);
      assert.equal(FakeWebSocket.instances.length, expected, `after ${wait}`);
      await failNow();
    }
    socket.disconnect();
    await tick(60_000);
    assert.equal(FakeWebSocket.instances.length, 6); // a manual disconnect stops reconnecting
  });

  it('resets the backoff after a successful connection', async () => {
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    FakeWebSocket.instances[0].drop();
    await tick(1000);
    FakeWebSocket.instances[1].drop(); // it had opened: next delay is 1 s again
    await tick(1000);
    assert.equal(FakeWebSocket.instances.length, 3);
    socket.disconnect();
  });

  it('awaits beforeConnect before each attempt', async () => {
    let calls = 0;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket, beforeConnect: async () => void calls++ });
    socket.connect();
    await flush();
    FakeWebSocket.instances[0].drop();
    await tick(1000);
    assert.equal(calls, 2);
    socket.disconnect();
  });
});

describe('Phoenix channel: join, push, rejoin', () => {
  it('joins with fresh params, buffers pushes until joined, then delivers them', async () => {
    FakeWebSocket.autoJoin = false;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    let joined = 0;
    const channel = socket.channel('realtime:x', () => ({ config: { n: ++joined } }));
    channel.hooks.onJoin = () => (joined += 100);
    channel.join();
    const reply = channel.push('hello', { a: 1 });
    const ws = FakeWebSocket.instances[0];
    assert.equal(ws.eventsSent('hello').length, 0);
    const join = ws.eventsSent('phx_join')[0];
    assert.deepEqual(join.payload, { config: { n: 1 } });
    ws.receive({ topic: 'realtime:x', event: 'phx_reply', payload: { status: 'ok', response: {} }, ref: join.ref });
    await flush();
    assert.equal(channel.state, 'joined');
    assert.equal(ws.eventsSent('hello').length, 1);
    ws.receive({ topic: 'realtime:x', event: 'phx_reply', payload: { status: 'ok', response: { got: 1 } }, ref: ws.eventsSent('hello')[0].ref });
    assert.equal((await reply).status, 'ok');
    socket.disconnect();
  });

  it('rejoins by itself when the socket is lost and comes back', async () => {
    let n = 0;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    const interrupted = [];
    const channel = socket.channel('realtime:x', () => ({ n: ++n }));
    channel.hooks.onInterrupted = () => interrupted.push(1);
    channel.join();
    await flush();
    assert.equal(channel.state, 'joined');

    FakeWebSocket.instances[0].drop();
    assert.equal(channel.state, 'errored');
    assert.equal(interrupted.length, 1);
    await tick(1000); // reconnect
    await flush();
    const second = FakeWebSocket.instances[1];
    assert.equal(channel.state, 'joined');
    assert.deepEqual(second.eventsSent('phx_join')[0].payload, { n: 2 }); // params read again
    socket.disconnect();
  });

  it('retries a failed join with backoff, and stops when the hook says the refusal is final', async () => {
    FakeWebSocket.joinReply = () => ({ status: 'error', response: { reason: 'boom' } });
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    const channel = socket.channel('realtime:x', () => ({}));
    const failures = [];
    channel.hooks.onJoinError = (reason) => {
      failures.push(reason.reason);
      return failures.length < 3; // refuse retrying the third time
    };
    channel.join();
    await flush();
    assert.equal(failures.length, 1);
    await tick(1000);
    assert.equal(failures.length, 2);
    await tick(2000);
    assert.equal(failures.length, 3);
    await tick(60_000);
    assert.equal(failures.length, 3);
    socket.disconnect();
  });

  it('times a join out and tries again', async () => {
    FakeWebSocket.autoJoin = false;
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket, timeout: 5000 });
    socket.connect();
    await flush();
    const channel = socket.channel('realtime:x', () => ({}));
    const timeouts = [];
    channel.hooks.onJoinError = (_reason, timedOut) => void timeouts.push(timedOut);
    channel.join();
    await tick(5000);
    assert.deepEqual(timeouts, [true]);
    await tick(1000);
    assert.equal(FakeWebSocket.instances[0].eventsSent('phx_join').length, 2);
    socket.disconnect();
  });

  it('leaves with phx_leave and stops listening', async () => {
    const socket = new PhoenixSocket('ws://rt.test/socket', { WebSocket: FakeWebSocket });
    socket.connect();
    await flush();
    const channel = socket.channel('realtime:x', () => ({}));
    channel.join();
    await flush();
    await channel.leave();
    assert.equal(FakeWebSocket.instances[0].eventsSent('phx_leave').length, 1);
    assert.equal(channel.state, 'closed');
    socket.disconnect();
  });
});

// ---- RealtimeClient on top ----------------------------------------------------

async function boot({ grant, user = { id: 7 } } = {}) {
  const grants = [];
  const fetch = mockFetch((req) => {
    if (req.url.includes('/token')) return tokenBody({ user });
    if (req.url.endsWith('/realtime/v1/broadcast')) return { data: { channel: 'presence-realtime.room.chat', event: req.json.event }, error: null };
    return {};
  });
  const supabase = createClient('https://api.test', {
    fetch,
    auth: { persistSession: false },
    realtime: {
      WebSocket: FakeWebSocket,
      grant: async (topics) => {
        grants.push(topics);
        return (grant ?? ((t, n) => ({ enabled: true, url: 'ws://rt.test/socket', token: `tok-${n}`, expires_in: 600, user_id: 7, topics: t, presence: {} })))(topics, grants.length);
      }
    }
  });
  await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
  return { supabase, grants, fetch };
}

const room = (name) => `realtime:presence-realtime.room.${name}`;

describe('RealtimeClient: grant, join, events', () => {
  it('never keeps the previous account after a sign-in as someone else without a sign-out', async () => {
    let user = { id: 7 };
    const grants = [];
    const fetch = mockFetch((req) => (req.url.includes('/token') ? tokenBody({ user }) : {}));
    const supabase = createClient('https://api.test', {
      fetch,
      auth: { persistSession: false },
      realtime: {
        WebSocket: FakeWebSocket,
        grant: async (topics) => {
          grants.push(topics);
          return { enabled: true, url: 'ws://rt.test/socket', token: `tok-${grants.length}`, expires_in: 600, user_id: user.id, topics, presence: {} };
        }
      }
    });
    await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    supabase.channel('notes', { kind: 'private' }).on('postgres_changes', { table: 'notes' }, () => {}).subscribe();
    await tick(25);
    assert.ok(grants[0].includes('private-realtime.user.7'));
    const first = FakeWebSocket.instances.at(-1);

    // Another account signs in on the same client, with no sign-out in between.
    user = { id: 9 };
    await supabase.auth.signInWithPassword({ email: 'other@b.c', password: 'y' });
    await tick(25);

    assert.equal(first.readyState, FakeWebSocket.CLOSED ?? 3, 'the socket of the first account is closed');
    const last = grants.at(-1);
    assert.ok(last.includes('private-realtime.user.9'));
    assert.ok(!last.includes('private-realtime.user.7'));
    const second = FakeWebSocket.instances.at(-1);
    assert.notEqual(second, first);
    assert.ok(second.eventsSent('phx_join').every((join) => join.topic !== 'realtime:private-realtime.user.7'));
  });

  it('drops a grant still in flight for the previous account when another one signs in', async () => {
    let user = { id: 7 };
    let release;
    const grants = [];
    const fetch = mockFetch((req) => (req.url.includes('/token') ? tokenBody({ user }) : {}));
    const supabase = createClient('https://api.test', {
      fetch,
      auth: { persistSession: false },
      realtime: {
        WebSocket: FakeWebSocket,
        grant: async (topics) => {
          grants.push(topics);
          const answer = { enabled: true, url: 'ws://rt.test/socket', token: `tok-${grants.length}`, expires_in: 600, user_id: user.id, topics, presence: {} };
          if (grants.length === 1) {
            // The first grant (account 7) answers only after account 9 signed in.
            const frozen = { ...answer, user_id: 7 };
            await new Promise((resolve) => (release = resolve));
            return frozen;
          }
          return answer;
        }
      }
    });
    const before = FakeWebSocket.instances.length;
    await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    supabase.channel('notes', { kind: 'private' }).on('postgres_changes', { table: 'notes' }, () => {}).subscribe();
    await tick(25);
    user = { id: 9 };
    await supabase.auth.signInWithPassword({ email: 'other@b.c', password: 'y' });
    release();
    await tick(40);

    const sockets = FakeWebSocket.instances.slice(before);
    // No socket ever joined with account 7's token or topics.
    for (const ws of sockets) {
      assert.ok(!ws.url.includes('apikey=tok-1'), 'the grant of account 7 is never used');
      assert.ok(ws.eventsSent('phx_join').every((join) => join.topic !== 'realtime:private-realtime.user.7'));
    }
    assert.ok(grants.at(-1).includes('private-realtime.user.9'));
  });

  it('asks one grant for channels created together and joins the granted topics with the token', async () => {
    const { supabase, grants } = await boot();
    const statuses = [];
    supabase.channel('chat').subscribe((status) => statuses.push(status));
    supabase.channel('menus', { kind: 'private' }).subscribe();
    await tick(25);

    assert.deepEqual(grants, [['presence-realtime.room.chat', 'private-menus']]);
    const ws = FakeWebSocket.instances[0];
    assert.equal(ws.url, 'ws://rt.test/socket/websocket?apikey=tok-1&vsn=1.0.0');
    const joins = ws.eventsSent('phx_join');
    assert.deepEqual(joins.map((j) => j.topic).sort(), [room('chat'), 'realtime:private-menus']);
    const chat = joins.find((j) => j.topic === room('chat'));
    assert.equal(chat.payload.access_token, 'tok-1');
    assert.deepEqual(chat.payload.config.presence, { key: '7' });
    assert.equal(chat.payload.config.private, true);
    assert.deepEqual(statuses, ['SUBSCRIBED']);
    // The account announces itself in the room.
    assert.deepEqual(ws.eventsSent('presence')[0].payload, { type: 'presence', event: 'track', payload: { id: '7' } });
  });

  it('joins the table and user topics for postgres_changes and filters the events', async () => {
    const { supabase, grants } = await boot();
    const seen = [];
    supabase
      .channel('notes', { kind: 'private' })
      .on('postgres_changes', { event: 'INSERT', table: 'notes' }, (payload) => seen.push(['insert', payload.record.id]))
      .on('postgres_changes', { table: 'notes' }, (payload) => seen.push(['any', payload.type]))
      .on('postgres_changes', { event: 'DELETE', table: 'other' }, () => seen.push(['other']))
      .subscribe();
    await tick(25);
    assert.deepEqual(grants[0].sort(), ['private-notes', 'private-realtime.notes', 'private-realtime.other', 'private-realtime.user.7']);

    const ws = FakeWebSocket.instances[0];
    const change = (type, table = 'notes') => ({ type, schema: 'public', table, commit_timestamp: 't', record: { id: 1 }, old_record: null });
    ws.receive({ topic: 'realtime:private-realtime.user.7', event: 'broadcast', payload: { type: 'broadcast', event: 'postgres_changes', payload: change('INSERT') }, ref: null });
    ws.receive({ topic: 'realtime:private-realtime.notes', event: 'broadcast', payload: { type: 'broadcast', event: 'postgres_changes', payload: change('UPDATE') }, ref: null });
    ws.receive({ topic: 'realtime:private-realtime.user.7', event: 'broadcast', payload: { type: 'broadcast', event: 'postgres_changes', payload: change('DELETE', 'unrelated') }, ref: null });
    assert.deepEqual(seen, [['insert', 1], ['any', 'INSERT'], ['any', 'UPDATE']]);
  });

  it('delivers room messages unwrapped ({payload, from}) and private events raw', async () => {
    const { supabase } = await boot();
    const messages = [];
    supabase.channel('chat').on('broadcast', { event: 'say' }, (m) => messages.push(['room', m.event, m.payload, m.from])).subscribe();
    supabase.channel('menus', { kind: 'private' }).on('broadcast', { event: '*' }, (m) => messages.push(['private', m.event, m.payload, m.from])).subscribe();
    await tick(25);
    const ws = FakeWebSocket.instances[0];
    ws.receive({ topic: room('chat'), event: 'broadcast', payload: { type: 'broadcast', event: 'say', payload: { payload: { text: 'hi' }, from: 12 } } });
    ws.receive({ topic: room('chat'), event: 'broadcast', payload: { type: 'broadcast', event: 'ignored', payload: { payload: {}, from: 1 } } });
    ws.receive({ topic: 'realtime:private-menus', event: 'broadcast', payload: { type: 'broadcast', event: 'menus.updated', payload: { id: 3, __socket: 'x' } } });
    assert.deepEqual(messages, [['room', 'say', { text: 'hi' }, 12], ['private', 'menus.updated', { id: 3 }, null]]);
  });

  it('keeps presence state and fires sync, join and leave', async () => {
    const { supabase } = await boot();
    const log = [];
    const channel = supabase
      .channel('chat')
      .on('presence', { event: 'sync' }, () => log.push('sync'))
      .on('presence', { event: 'join' }, ({ key, newPresences }) => log.push(['join', key, newPresences.map((p) => p.name)]))
      .on('presence', { event: 'leave' }, ({ key, leftPresences }) => log.push(['leave', key, leftPresences.length]))
      .subscribe();
    await tick(25);
    const ws = FakeWebSocket.instances[0];
    ws.receive({ topic: room('chat'), event: 'presence_state', payload: { 7: { metas: [{ phx_ref: 'a', id: 7, name: 'Me' }] }, 8: { metas: [{ phx_ref: 'b', id: 8, name: 'You' }] } } });
    assert.deepEqual(channel.presenceState(), { 7: [{ id: 7, name: 'Me' }], 8: [{ id: 8, name: 'You' }] });

    ws.receive({ topic: room('chat'), event: 'presence_diff', payload: { joins: { 9: { metas: [{ phx_ref: 'c', id: 9, name: 'New' }] } }, leaves: { 8: { metas: [{ phx_ref: 'b', id: 8, name: 'You' }] } } } });
    assert.deepEqual(Object.keys(channel.presenceState()), ['7', '9']);
    assert.deepEqual(log, ['sync', ['leave', '8', 1], ['join', '9', ['New']], 'sync']);
  });

  it('track() sends the state to the server and re-sends it after a rejoin', async () => {
    const { supabase } = await boot();
    const channel = supabase.channel('chat').subscribe();
    await tick(25);
    const result = await channel.track({ typing: true });
    assert.equal(result.data, 'ok');
    const ws = FakeWebSocket.instances[0];
    assert.deepEqual(ws.eventsSent('presence').at(-1).payload.payload, { id: '7', typing: true });
    ws.drop();
    await tick(1000);
    const second = FakeWebSocket.instances[1];
    assert.equal(second.eventsSent('phx_join').length, 1);
    await flush();
    assert.deepEqual(second.eventsSent('presence').at(-1).payload.payload, { id: '7', typing: true });
  });

  it('reports CHANNEL_ERROR (forbidden) for a topic the account is not granted', async () => {
    const { supabase } = await boot({ grant: (topics) => ({ enabled: true, url: 'ws://rt.test/socket', token: 't', expires_in: 600, user_id: 7, topics: topics.filter((t) => t !== 'private-secret') }) });
    const events = [];
    supabase.channel('secret', { kind: 'private' }).subscribe((status, error) => events.push([status, error?.code, error?.status]));
    await tick(25);
    assert.deepEqual(events, [['CHANNEL_ERROR', 'forbidden', 403]]);
    assert.equal(FakeWebSocket.instances[0].eventsSent('phx_join').length, 0);
  });

  it('does not retry a join refused by the realtime server', async () => {
    FakeWebSocket.joinReply = () => ({ status: 'error', response: { reason: 'Unauthorized: no permission' } });
    const { supabase } = await boot();
    const events = [];
    supabase.channel('menus', { kind: 'private' }).subscribe((status, error) => events.push([status, error?.code]));
    await tick(25);
    await tick(60_000);
    assert.deepEqual(events, [['CHANNEL_ERROR', 'forbidden']]);
    assert.equal(FakeWebSocket.instances[0].eventsSent('phx_join').length, 1);
  });

  it('renews the token before it ends and pushes it to the joined channels', async () => {
    const { supabase, grants } = await boot();
    supabase.channel('chat').subscribe();
    await tick(25);
    assert.equal(grants.length, 1);
    await tick((600 - 60) * 1000);
    await tick(25);
    assert.equal(grants.length, 2);
    const pushed = FakeWebSocket.instances[0].eventsSent('access_token');
    assert.deepEqual(pushed.map((m) => m.payload), [{ access_token: 'tok-2' }]);
  });

  it('uses a fresh token when it reconnects and rejoins', async () => {
    const { supabase, grants } = await boot();
    supabase.channel('chat').subscribe();
    await tick(25);
    FakeWebSocket.instances[0].drop();
    await tick(1000);
    await flush();
    assert.equal(grants.length, 2); // renewed before the new connection
    const second = FakeWebSocket.instances[1];
    assert.equal(second.url, 'ws://rt.test/socket/websocket?apikey=tok-2&vsn=1.0.0');
    assert.equal(second.eventsSent('phx_join')[0].payload.access_token, 'tok-2');
  });

  it('waits while the realtime server is unavailable, then joins', async () => {
    let available = false;
    const { supabase, grants } = await boot({ grant: (topics) => (available ? { enabled: true, url: 'ws://rt.test/socket', token: 't', expires_in: 600, user_id: 7, topics } : { enabled: false }) });
    const channel = supabase.channel('chat');
    channel.subscribe();
    await tick(25);
    assert.equal(channel.status, 'waiting');
    assert.equal(FakeWebSocket.instances.length, 0);
    available = true;
    await tick(10_000);
    await tick(25);
    assert.equal(grants.length, 2);
    assert.equal(channel.status, 'subscribed');
  });

  it('closes everything at sign-out and joins again at the next sign-in', async () => {
    const { supabase } = await boot();
    const channel = supabase.channel('chat');
    channel.subscribe();
    await tick(25);
    assert.equal(channel.status, 'subscribed');

    await supabase.auth.signOut();
    await flush();
    assert.equal(channel.status, 'waiting');
    assert.equal(FakeWebSocket.instances[0].readyState, 3);

    await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    await tick(25);
    assert.equal(channel.status, 'subscribed');
    assert.equal(FakeWebSocket.instances.length, 2);
  });

  it('send() relays room messages through the REST endpoint; private channels refuse', async () => {
    const { supabase, fetch } = await boot();
    const chat = supabase.channel('chat');
    const sent = await chat.send({ type: 'broadcast', event: 'say', payload: { text: 'yo' } });
    assert.equal(sent.error, null);
    const call = fetch.calls.at(-1);
    assert.equal(call.url, 'https://api.test/realtime/v1/broadcast');
    assert.deepEqual(call.json, { room: 'chat', event: 'say', payload: { text: 'yo' } });
    assert.ok(call.headers.authorization.startsWith('Bearer '));

    const refused = await supabase.channel('menus', { kind: 'private' }).send({ type: 'broadcast', event: 'x' });
    assert.equal(refused.error.code, 'not_supported');
  });

  it('removeChannel leaves the topic and closes the socket when nothing is left', async () => {
    const { supabase } = await boot();
    const channel = supabase.channel('chat').subscribe();
    await tick(25);
    await supabase.removeChannel(channel);
    const ws = FakeWebSocket.instances[0];
    assert.equal(ws.eventsSent('phx_leave').length, 1);
    assert.equal(ws.readyState, 3);
    assert.equal(supabase.getChannels().length, 0);
  });
});

describe('RealtimeClient: broadcast replay of a private channel', () => {
  const frame = (payload, event = 'order.saved') => ({ topic: 'realtime:private-orders.7', event: 'broadcast', payload: { type: 'broadcast', event, payload } });

  async function bootReplay(answers) {
    const calls = [];
    const fetch = mockFetch((req) => {
      if (req.url.includes('/token')) return tokenBody({ user: { id: 7 } });
      if (req.url.includes('/realtime/v1/replay')) {
        calls.push(new URL(req.url));
        return answers[calls.length - 1] ?? { data: { topic: 'private-orders.7', messages: [], server_time: new Date(Date.now()).toISOString() }, error: null };
      }
      return {};
    });
    const supabase = createClient('https://api.test', {
      fetch,
      auth: { persistSession: false },
      realtime: { WebSocket: FakeWebSocket, grant: async (topics) => ({ enabled: true, url: 'ws://rt.test/socket', token: 'tok', expires_in: 600, user_id: 7, topics, presence: {} }) }
    });
    await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    return { supabase, calls };
  }

  it('asks the missed messages at the join and delivers them once, before and after the live ones', async () => {
    const since = 1_699_999_000_000;
    const { supabase, calls } = await bootReplay([
      {
        data: {
          topic: 'private-orders.7',
          messages: [
            { id: 11, event: 'order.saved', payload: { n: 1 }, relayed_at: '2023-11-14T22:00:00.000000Z' },
            { id: 12, event: 'other', payload: { n: 2 }, relayed_at: '2023-11-14T22:05:00.000000Z' }
          ],
          server_time: new Date(1_700_000_000_000).toISOString()
        },
        error: null
      }
    ]);
    const got = [];
    supabase
      .channel('orders.7', { kind: 'private', replay: { since, limit: 50 } })
      .on('broadcast', { event: 'order.saved' }, (m) => got.push([m.payload, m.meta]))
      .subscribe();
    await tick(25);

    assert.equal(calls.length, 1);
    assert.equal(calls[0].pathname, '/realtime/v1/replay');
    assert.equal(calls[0].searchParams.get('topic'), 'private-orders.7');
    assert.equal(calls[0].searchParams.get('since'), String(since));
    assert.equal(calls[0].searchParams.get('limit'), '50');
    assert.deepEqual(got, [[{ n: 1 }, { id: 11, replayed: true, relayedAt: '2023-11-14T22:00:00.000000Z' }]]);

    const ws = FakeWebSocket.instances.at(-1);
    ws.receive(frame({ n: 1, __id: 11 })); // already replayed: dropped
    ws.receive(frame({ n: 3, __id: 13 }));
    ws.receive(frame({ plain: true })); // an event of the API, without id
    await flush();
    assert.deepEqual(got.slice(1), [
      [{ n: 3 }, { id: 13, replayed: false }],
      [{ plain: true }, undefined]
    ]);
  });

  it('replays again after a cut, from where it stopped, and drops what it already has', async () => {
    const { supabase, calls } = await bootReplay([
      { data: { topic: 'private-orders.7', messages: [], server_time: new Date(1_700_000_000_000 + 60_000).toISOString() }, error: null },
      {
        data: {
          topic: 'private-orders.7',
          messages: [
            { id: 20, event: 'order.saved', payload: { n: 20 }, relayed_at: null },
            { id: 21, event: 'order.saved', payload: { n: 21 }, relayed_at: null }
          ],
          server_time: new Date(1_700_000_000_000 + 120_000).toISOString()
        },
        error: null
      }
    ]);
    const got = [];
    supabase
      .channel('orders.7', { kind: 'private', replay: { since: new Date(1_600_000_000_000) } })
      .on('broadcast', { event: '*' }, (m) => got.push([m.payload.n, m.meta.replayed]))
      .subscribe();
    await tick(25);
    assert.equal(calls[0].searchParams.get('since'), '1600000000000');

    FakeWebSocket.instances.at(-1).receive(frame({ n: 20, __id: 20 }));
    await flush();
    FakeWebSocket.instances.at(-1).drop();
    await tick(1000);
    await tick(25);

    assert.equal(calls.length, 2);
    // The server clock is one minute ahead: the cursor follows it, minus the overlap.
    assert.equal(calls[1].searchParams.get('since'), String(1_700_000_000_000 + 60_000 - 30_000));
    assert.equal(calls[1].searchParams.get('limit'), null);
    assert.deepEqual(got, [[20, false], [21, true]]);
  });

  it('refuses the option on a room and keeps the channel alive when the replay fails', async () => {
    const { supabase } = await bootReplay([{ data: null, error: { code: 'forbidden', message: 'no' } }]);
    assert.throws(() => supabase.channel('chat', { replay: { since: 0 } }), /private channels only/);

    const statuses = [];
    supabase.channel('orders.7', { kind: 'private', replay: { since: 0 } }).on('broadcast', { event: '*' }, () => {}).subscribe((status) => statuses.push(status));
    await tick(25);
    assert.deepEqual(statuses, ['SUBSCRIBED']);
  });
});
