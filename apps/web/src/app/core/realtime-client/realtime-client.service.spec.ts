import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import {
  AUTH_BROADCAST_CHANNEL,
  AUTH_STATUS_URL,
  AUTH_URL
} from '../auth-client/auth-client.config';
import { AuthClient } from '../auth-client/auth-client.service';
import { AuthStatusPayload } from '../auth-client/auth-client.types';
import {
  EchoChannelLike,
  PRESENCE_TRACK_EVENT,
  PRESENCE_UNTRACK_EVENT
} from './realtime-channel';
import { REALTIME_URL } from './realtime-client.config';
import { RealtimeClient } from './realtime-client.service';
import {
  BroadcastMessage,
  PostgresChangesPayload,
  PresenceJoin,
  PresenceState,
  RealtimeChannelStatus,
  RealtimeError
} from './realtime-client.types';
import { REALTIME_ECHO } from './realtime-echo';

// ---------------------------------------------------------------------
// Fakes: the subset of Laravel Echo / pusher-js the client drives.
// ---------------------------------------------------------------------

class FakeEchoChannel implements EchoChannelLike {
  private readonly globals = new Set<(event: string, data: unknown) => void>();

  readonly subscription = {
    bind_global: (callback: (event: string, data: unknown) => void): void => {
      this.globals.add(callback);
    },
    unbind_global: (
      callback?: (event: string, data: unknown) => void
    ): void => {
      if (callback) {
        this.globals.delete(callback);
      } else {
        this.globals.clear();
      }
    }
  };

  constructor(readonly name: string) {}

  get listeners(): number {
    return this.globals.size;
  }

  emit(event: string, data: unknown = {}): void {
    [...this.globals].forEach((callback) => callback(event, data));
  }

  succeed(
    members?: Record<string, { id: number | string; [key: string]: unknown }>
  ): void {
    this.emit('pusher:subscription_succeeded', members ? { members } : {});
  }
}

class FakePusher {
  connectCalls = 0;
  disconnectCalls = 0;
  readonly user = { signin_requested: false };
  private readonly stateCallbacks = new Set<
    (change: { previous: string; current: string }) => void
  >();
  readonly connection = {
    state: 'initialized',
    socket_id: '1234.5678',
    bind: (
      _event: 'state_change',
      callback: (change: { previous: string; current: string }) => void
    ): void => {
      this.stateCallbacks.add(callback);
    },
    unbind: (
      _event: 'state_change',
      callback: (change: { previous: string; current: string }) => void
    ): void => {
      this.stateCallbacks.delete(callback);
    }
  };

  connect(): void {
    this.connectCalls += 1;
    this.setState('connected');
  }

  disconnect(): void {
    this.disconnectCalls += 1;
    this.setState('disconnected');
  }

  setState(current: string): void {
    const previous = this.connection.state;
    this.connection.state = current;
    this.stateCallbacks.forEach((callback) => callback({ previous, current }));
  }
}

class FakeEcho {
  readonly channels = new Map<string, FakeEchoChannel>();
  readonly left: string[] = [];
  signinCalls = 0;
  readonly pusher = new FakePusher();
  readonly connector = {
    pusher: this.pusher,
    signin: (): void => {
      this.signinCalls += 1;
      this.pusher.user.signin_requested = true;
    }
  };

  private(name: string): FakeEchoChannel {
    return this.get('private-' + name);
  }

  join(name: string): FakeEchoChannel {
    return this.get('presence-' + name);
  }

  leave(name: string): void {
    [name, 'private-' + name, 'presence-' + name].forEach((full) => {
      if (this.channels.delete(full)) {
        this.left.push(full);
      }
    });
  }

  socketId(): string | undefined {
    return this.pusher.connection.socket_id;
  }

  channel(full: string): FakeEchoChannel | undefined {
    return this.channels.get(full);
  }

  names(): string[] {
    return [...this.channels.keys()].sort();
  }

  private get(full: string): FakeEchoChannel {
    let channel = this.channels.get(full);
    if (!channel) {
      channel = new FakeEchoChannel(full);
      this.channels.set(full, channel);
    }
    return channel;
  }
}

const SIGNED_OUT: AuthStatusPayload = {
  status: false,
  user: null,
  otp_pending: false,
  aal: null,
  mfa_required: false
};
const OPEN: AuthStatusPayload = {
  status: true,
  user: {
    id: 7,
    email: 'ada@example.com',
    first_name: 'Ada',
    last_name: 'L',
    roles: [{ name: 'user' }]
  },
  otp_pending: false,
  aal: 'aal1',
  mfa_required: false
};
const PENDING: AuthStatusPayload = {
  status: true,
  user: { first_name: 'Ada', last_name: 'L', roles: [{ name: 'user' }] },
  otp_required: true,
  otp_pending: true,
  otp_id: 'otp-1',
  aal: 'aal1',
  mfa_required: true
};

function change(
  table: string,
  type: PostgresChangesPayload['type'],
  record: Record<string, unknown>
): PostgresChangesPayload {
  return {
    type,
    schema: 'public',
    table,
    commit_timestamp: '2026-10-23T10:00:00Z',
    record,
    old_record: null
  };
}

describe('RealtimeClient', () => {
  const statusUrl = 'http://api.test/api/authenticate';
  const relayUrl = 'http://api.test/realtime/v1/broadcast';
  let realtime: RealtimeClient;
  let auth: AuthClient;
  let echo: FakeEcho;
  let http: HttpTestingController;

  beforeEach(() => {
    echo = new FakeEcho();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: 'http://api.test/auth/v1' },
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        {
          provide: AUTH_BROADCAST_CHANNEL,
          useValue: 'realtime-test-' + Math.random().toString(36).slice(2)
        },
        { provide: REALTIME_URL, useValue: 'http://api.test/realtime/v1/' },
        { provide: REALTIME_ECHO, useValue: echo }
      ]
    });
    auth = TestBed.inject(AuthClient);
    realtime = TestBed.inject(RealtimeClient);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  /** The client asks the AuthClient for the session at construction: answer it. */
  async function flushStatus(payload: AuthStatusPayload): Promise<void> {
    await Promise.resolve();
    http.expectOne(statusUrl).flush(payload);
    await new Promise((resolve) => setTimeout(resolve));
  }

  async function signIn(payload: AuthStatusPayload = OPEN): Promise<void> {
    auth.invalidate();
    const load = auth.getSession();
    await flushStatus(payload);
    await load;
  }

  // ---------------------------------------------------------------------
  // Session lifecycle
  // ---------------------------------------------------------------------

  it('waits for the session: a visitor holds no socket, the channels join at sign-in with the Pusher user sign-in', async () => {
    const statuses: RealtimeChannelStatus[] = [];
    const channel = realtime.channel('notes-reader');
    channel.status$.subscribe((status) => statuses.push(status));
    const received: PostgresChangesPayload[] = [];
    channel
      .on('postgres_changes', { table: 'notes' })
      .subscribe((payload) => received.push(payload));

    await flushStatus(SIGNED_OUT);

    expect(realtime.userId()).toBeNull();
    expect(echo.pusher.disconnectCalls).toBe(1);
    expect(echo.names()).toEqual([]);
    expect(channel.status).toBe('waiting');

    await signIn();

    expect(realtime.userId()).toBe(7);
    expect(echo.pusher.connectCalls).toBe(1);
    expect(echo.signinCalls).toBe(1);
    // Row visibility: the table channel (records the subscription) AND the user channel (receives).
    expect(echo.names()).toEqual([
      'private-realtime.notes',
      'private-realtime.user.7'
    ]);
    expect(channel.status).toBe('subscribing');

    echo.channel('private-realtime.notes')!.succeed();
    echo.channel('private-realtime.user.7')!.succeed();
    expect(channel.status).toBe('subscribed');
    expect(statuses).toEqual([
      'closed',
      'waiting',
      'subscribing',
      'subscribed'
    ]);

    echo
      .channel('private-realtime.user.7')!
      .emit('postgres_changes', change('notes', 'INSERT', { id: 1 }));
    expect(received.length).toBe(1);
    expect(received[0].record).toEqual({ id: 1 });
  });

  it('leaves everything and disconnects on SIGNED_OUT, keeps the observers and joins again at the next sign-in', async () => {
    await flushStatus(OPEN);
    const received: PostgresChangesPayload[] = [];
    let completed = false;
    realtime
      .channel('notes-reader')
      .on('postgres_changes', { table: 'notes' })
      .subscribe({
        next: (payload) => received.push(payload),
        complete: () => (completed = true)
      });
    expect(echo.names().length).toBe(2);

    auth.notifySignedOut();

    expect(realtime.userId()).toBeNull();
    expect(echo.names()).toEqual([]);
    expect(echo.left.sort()).toEqual([
      'private-realtime.notes',
      'private-realtime.user.7'
    ]);
    expect(echo.pusher.disconnectCalls).toBe(1);
    expect(echo.pusher.user.signin_requested).toBeFalse();
    expect(completed).toBeFalse();
    expect(realtime.channel('notes-reader').status).toBe('waiting');

    await signIn({ ...OPEN, user: { ...OPEN.user, id: 9 } });

    expect(realtime.userId()).toBe(9);
    expect(echo.names()).toEqual([
      'private-realtime.notes',
      'private-realtime.user.9'
    ]);
    expect(echo.signinCalls).toBe(2);
    echo
      .channel('private-realtime.user.9')!
      .emit('postgres_changes', change('notes', 'UPDATE', { id: 2 }));
    expect(received.map((payload) => payload.type)).toEqual(['UPDATE']);
  });

  it('treats a pending second factor or a blocked account as a closed session', async () => {
    realtime.channel('lobby').on('presence', { event: 'sync' }).subscribe();
    await flushStatus(PENDING);
    expect(echo.names()).toEqual([]);

    await signIn({ ...OPEN, user: { ...OPEN.user, is_blocked: true } });
    expect(echo.names()).toEqual([]);
    expect(realtime.userId()).toBeNull();

    await signIn();
    expect(echo.names()).toEqual(['presence-realtime.room.lobby']);
  });

  it('mirrors the pusher connection state', async () => {
    await flushStatus(OPEN);
    const states: string[] = [];
    realtime.connectionState$.subscribe((state) => states.push(state));

    echo.pusher.setState('unavailable');
    echo.pusher.setState('connected');

    expect(states).toEqual(['connected', 'unavailable', 'connected']);
  });

  // ---------------------------------------------------------------------
  // postgres_changes
  // ---------------------------------------------------------------------

  it('filters the changes on table, schema and event, whichever channel delivers them', async () => {
    await flushStatus(OPEN);
    const inserts: string[] = [];
    const all: string[] = [];
    const channel = realtime.channel('db');
    channel
      .on('postgres_changes', { event: 'INSERT', table: 'notes' })
      .subscribe((p) => inserts.push(`${p.table}:${p.type}`));
    channel
      .on('postgres_changes', { event: '*', table: 'categories' })
      .subscribe((p) => all.push(`${p.table}:${p.type}`));

    expect(echo.names()).toEqual([
      'private-realtime.categories',
      'private-realtime.notes',
      'private-realtime.user.7'
    ]);

    const user = echo.channel('private-realtime.user.7')!;
    user.emit('postgres_changes', change('notes', 'INSERT', { id: 1 }));
    user.emit('postgres_changes', change('notes', 'UPDATE', { id: 1 }));
    user.emit('postgres_changes', {
      ...change('notes', 'INSERT', { id: 2 }),
      schema: 'other'
    });
    // Table visibility: the change arrives on the table channel.
    echo
      .channel('private-realtime.categories')!
      .emit('postgres_changes', change('categories', 'DELETE', { id: 3 }));
    echo.channel('private-realtime.notes')!.emit('some.other.event', {});

    expect(inserts).toEqual(['notes:INSERT']);
    expect(all).toEqual(['categories:DELETE']);
  });

  it('shares the user channel between channels and leaves it with the last observer', async () => {
    await flushStatus(OPEN);
    const first = realtime
      .channel('a')
      .on('postgres_changes', { table: 'notes' })
      .subscribe();
    const second = realtime
      .channel('b')
      .on('postgres_changes', { table: 'tags' })
      .subscribe();
    expect(echo.names()).toEqual([
      'private-realtime.notes',
      'private-realtime.tags',
      'private-realtime.user.7'
    ]);
    expect(echo.channel('private-realtime.user.7')!.listeners).toBe(2);

    first.unsubscribe();
    expect(echo.names()).toEqual([
      'private-realtime.tags',
      'private-realtime.user.7'
    ]);
    expect(echo.channel('private-realtime.user.7')!.listeners).toBe(1);
    expect(realtime.channel('a').status).toBe('closed');

    second.unsubscribe();
    expect(echo.names()).toEqual([]);
  });

  it('errors the observers and leaves when the subscription is refused', async () => {
    await flushStatus(OPEN);
    let error: RealtimeError | null = null;
    realtime
      .channel('db')
      .on('postgres_changes', { table: 'secret' })
      .subscribe({ error: (err) => (error = err) });

    echo
      .channel('private-realtime.secret')!
      .emit('pusher:subscription_error', { status: 403 });

    expect(error).toBeInstanceOf(RealtimeError);
    expect(error!.code).toBe('subscription_error');
    expect(error!.status).toBe(403);
    expect(echo.names()).toEqual([]);
    expect(realtime.channel('db').status).toBe('channel_error');
  });

  // ---------------------------------------------------------------------
  // Rooms: presence and broadcast
  // ---------------------------------------------------------------------

  it('joins the room once for presence and broadcast, tracks members and relays messages', async () => {
    await flushStatus(OPEN);
    const room = realtime.channel('lobby');
    const syncs: PresenceState[] = [];
    const joins: PresenceJoin[] = [];
    const messages: BroadcastMessage<{ text: string }>[] = [];
    room
      .on('presence', { event: 'sync' })
      .subscribe((state) => syncs.push(state));
    room
      .on('presence', { event: 'join' })
      .subscribe((join) => joins.push(join));
    room
      .on<{ text: string }>('broadcast', { event: 'chat' })
      .subscribe((message) => messages.push(message));

    expect(echo.names()).toEqual(['presence-realtime.room.lobby']);
    const presence = echo.channel('presence-realtime.room.lobby')!;
    presence.succeed({
      7: { id: 7, first_name: 'Ada' },
      8: { id: 8, first_name: 'Bob' }
    });

    expect(room.status).toBe('subscribed');
    expect(Object.keys(room.presenceState()).sort()).toEqual(['7', '8']);
    expect(syncs.length).toBe(1);

    presence.emit('pusher:member_added', {
      id: '9',
      info: { id: 9, first_name: 'Cy' }
    });
    expect(joins.length).toBe(1);
    expect(joins[0].key).toBe('9');
    expect(joins[0].newPresences[0]['first_name']).toBe('Cy');
    expect(syncs.length).toBe(2);

    presence.emit('pusher:member_removed', { id: '8', info: { id: 8 } });
    expect(Object.keys(room.presenceState()).sort()).toEqual(['7', '9']);

    // Relayed message: {payload, from}; another event is ignored by this listener.
    presence.emit('chat', { payload: { text: 'hi' }, from: 9 });
    presence.emit('typing', { payload: {}, from: 9 });
    expect(messages).toEqual([
      { event: 'chat', payload: { text: 'hi' }, from: 9 }
    ]);

    // Outgoing: POST /realtime/v1/broadcast with the socket id (the sender is excluded).
    const sent = room.send({
      type: 'broadcast',
      event: 'chat',
      payload: { text: 'yo' }
    });
    const req = http.expectOne(relayUrl);
    expect(req.request.body).toEqual({
      room: 'lobby',
      event: 'chat',
      payload: { text: 'yo' },
      socket_id: '1234.5678'
    });
    req.flush(
      {
        data: { channel: 'presence-realtime.room.lobby', event: 'chat' },
        error: null
      },
      { status: 202, statusText: 'Accepted' }
    );
    expect(await sent).toEqual({ data: 'ok', error: null });
  });

  it('track() shares a state through the relay, merges the states of the others and sends it again to a newcomer', async () => {
    await flushStatus(OPEN);
    const room = realtime.channel('lobby');
    room.on('presence', { event: 'sync' }).subscribe();
    const presence = echo.channel('presence-realtime.room.lobby')!;
    presence.succeed({ 7: { id: 7 }, 8: { id: 8 } });

    const tracked = room.track({ typing: true });
    const req = http.expectOne(relayUrl);
    expect(req.request.body).toEqual({
      room: 'lobby',
      event: PRESENCE_TRACK_EVENT,
      payload: { typing: true },
      socket_id: '1234.5678'
    });
    req.flush({}, { status: 202, statusText: 'Accepted' });
    expect((await tracked).error).toBeNull();
    expect(room.presenceState()['7'][0]['typing']).toBeTrue();

    presence.emit(PRESENCE_TRACK_EVENT, {
      payload: { typing: false, cursor: 3 },
      from: 8
    });
    expect(room.presenceState()['8'][0]).toEqual({
      id: 8,
      typing: false,
      cursor: 3
    });

    presence.emit('pusher:member_added', { id: '9', info: { id: 9 } });
    http.expectOne(relayUrl).flush({}, { status: 202, statusText: 'Accepted' });

    presence.emit(PRESENCE_UNTRACK_EVENT, { from: 8 });
    expect(room.presenceState()['8'][0]).toEqual({ id: 8 });

    const untracked = room.untrack();
    http
      .expectOne((r) => r.body.event === PRESENCE_UNTRACK_EVENT)
      .flush({}, { status: 202, statusText: 'Accepted' });
    expect((await untracked).error).toBeNull();
    expect(room.presenceState()['7'][0]).toEqual({ id: 7 });
  });

  it('maps a refused relay to a RealtimeError with the field details', async () => {
    await flushStatus(OPEN);
    const sent = realtime
      .channel('secret')
      .send({ type: 'broadcast', event: 'chat' });
    http
      .expectOne(relayUrl)
      .flush(
        { message: 'Forbidden.' },
        { status: 403, statusText: 'Forbidden' }
      );
    const forbidden = await sent;
    expect(forbidden.data).toBeNull();
    expect(forbidden.error?.code).toBe('forbidden');

    const invalid = realtime
      .channel('lobby')
      .send({ type: 'broadcast', event: 'pusher:bad' });
    http
      .expectOne(relayUrl)
      .flush(
        {
          message: 'The event field format is invalid.',
          errors: { event: ['invalid'] }
        },
        { status: 422, statusText: 'Unprocessable' }
      );
    const result = await invalid;
    expect(result.error?.code).toBe('validation_failed');
    expect(result.error?.details).toEqual({ event: ['invalid'] });
  });

  // ---------------------------------------------------------------------
  // Application private channels, removeChannel
  // ---------------------------------------------------------------------

  it('reads an application private channel raw and refuses to send on it', async () => {
    await flushStatus(OPEN);
    const menus = realtime.channel('menus', { kind: 'private' });
    const events: BroadcastMessage[] = [];
    menus
      .on('broadcast', { event: 'menus.updated' })
      .subscribe((message) => events.push(message));
    const any: string[] = [];
    menus
      .on('broadcast', { event: '*' })
      .subscribe((message) => any.push(message.event));

    expect(echo.names()).toEqual(['private-menus']);
    const channel = echo.channel('private-menus')!;
    channel.emit('menus.updated', { action: 'updated', exclude_user_id: 3 });
    channel.emit('App\\Events\\Other', { x: 1 });

    expect(events).toEqual([
      {
        event: 'menus.updated',
        payload: { action: 'updated', exclude_user_id: 3 },
        from: null
      }
    ]);
    expect(any).toEqual(['menus.updated', 'App\\Events\\Other']);

    const sent = await menus.send({ type: 'broadcast', event: 'x' });
    expect(sent.error?.code).toBe('not_supported');
  });

  it('removeChannel / removeAllChannels complete the observers and leave', async () => {
    await flushStatus(OPEN);
    let completed = 0;
    const notes = realtime.channel('notes');
    notes
      .on('postgres_changes', { table: 'notes' })
      .subscribe({ complete: () => completed++ });
    realtime
      .channel('lobby')
      .on('presence', { event: 'sync' })
      .subscribe({ complete: () => completed++ });
    expect(realtime.getChannels().length).toBe(2);

    realtime.removeChannel(notes);
    expect(completed).toBe(1);
    expect(echo.names()).toEqual(['presence-realtime.room.lobby']);
    expect(realtime.getChannels().map((channel) => channel.topic)).toEqual([
      'lobby'
    ]);
    // A removed channel is gone: a new instance comes back for the topic.
    expect(realtime.channel('notes')).not.toBe(notes);

    realtime.removeAllChannels();
    expect(completed).toBe(2);
    expect(echo.names()).toEqual([]);
    expect(realtime.getChannels()).toEqual([]);
  });
});
