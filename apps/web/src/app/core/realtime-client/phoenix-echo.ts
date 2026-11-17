import { HttpClient } from '@angular/common/http';
import { RealtimeChannel as PhoenixChannel, RealtimeClient as PhoenixClient } from '@supabase/realtime-js';
import { firstValueFrom } from 'rxjs';

/**
 * The Supabase Realtime (Phoenix) server behind the small part of Laravel
 * Echo and pusher-js this application uses, so the RealtimeClient and the
 * WebsocketService keep working unchanged when the API broadcasts with
 * BROADCAST_CONNECTION=phoenix:
 *
 * - `private()` / `join()` / `channel()` / `leave()` / `socketId()`;
 * - channels with `listen`, `stopListening`, `notification`, `subscribed`,
 *   `error`, `here` / `joining` / `leaving`, `whisper` / `listenForWhisper`
 *   and `subscription.bind_global` (pusher events `pusher:subscription_*`,
 *   `pusher:member_*` included);
 * - `connector.pusher` with `connect`, `disconnect` and the connection state.
 *
 * A channel keeps its Pusher name as topic (`private-user.5`). Instead of
 * /broadcasting/auth, the API is asked for ONE token listing the channels
 * the account may join (POST /broadcasting/phoenix), again each time the
 * list changes and before the token ends.
 */

type Listener = (event: string, data: unknown) => void;
type Callback = (data: unknown) => void;
type StateChange = (change: { previous: string; current: string }) => void;

interface Grant {
  enabled: boolean;
  url?: string;
  token?: string;
  expires_in?: number;
  user_id?: number | string;
  topics?: string[];
  presence?: Record<string, unknown>;
}

const NOTIFICATION = 'Illuminate\\Notifications\\Events\\BroadcastNotificationCreated';

/** `listen('Sent')` → `App\Events\Sent`, `listen('.sent')` → `sent` (as Laravel Echo). */
export function formatEvent(event: string, namespace = 'App.Events'): string {
  if (event.startsWith('.') || event.startsWith('\\')) {
    return event.slice(1);
  }
  return `${namespace}.${event}`.replace(/\./g, '\\');
}

export class PhoenixEchoChannel {
  /** What `channel.subscription` is to pusher-js. */
  readonly subscription = {
    bind_global: (listener: Listener): void => {
      this.globals.add(listener);
      // A listener added to a topic that is already joined is told so, but
      // never during the call: pusher-js does not call back synchronously,
      // and the caller registers the channel right after binding.
      if (this.joined) {
        queueMicrotask(() => {
          if (this.joined && this.globals.has(listener)) {
            listener('pusher:subscription_succeeded', this.membersPayload());
          }
        });
      }
    },
    unbind_global: (listener?: Listener): void => {
      if (listener) {
        this.globals.delete(listener);
      } else {
        this.globals.clear();
      }
    }
  };

  joined = false;
  /** Joined at least once: a later error is an interruption, not a refusal. */
  everJoined = false;
  room: PhoenixChannel | null = null;
  private readonly globals = new Set<Listener>();
  private readonly listeners = new Map<string, Set<Callback>>();
  private readonly onSubscribed = new Set<() => void>();
  private readonly onError = new Set<Callback>();
  private readonly onHere = new Set<Callback>();
  private members: Record<string, unknown> = {};

  constructor(
    readonly topic: string,
    private readonly owner: PhoenixEcho
  ) {}

  get presence(): boolean {
    return this.topic.startsWith('presence-');
  }

  get guarded(): boolean {
    return this.presence || this.topic.startsWith('private-');
  }

  listen(event: string, callback: Callback): this {
    return this.on(formatEvent(event), callback);
  }

  stopListening(event: string, callback?: Callback): this {
    return this.off(formatEvent(event), callback);
  }

  notification(callback: Callback): this {
    return this.on(NOTIFICATION, callback);
  }

  listenForWhisper(event: string, callback: Callback): this {
    return this.on(`client-${event}`, callback);
  }

  /**
   * Client events are not allowed on this server (the row policy only lets
   * a client announce its presence): a member could otherwise send the
   * others an event that looks like one of the application's. Rooms send
   * through the API instead (RealtimeClient.relay). Kept as a no-op so code
   * written for pusher-js does not break.
   */
  whisper(_event: string, _data: Record<string, unknown>): this {
    return this;
  }

  subscribed(callback: () => void): this {
    this.onSubscribed.add(callback);
    if (this.joined) {
      callback();
    }
    return this;
  }

  error(callback: Callback): this {
    this.onError.add(callback);
    return this;
  }

  here(callback: Callback): this {
    this.onHere.add(callback);
    if (this.joined) {
      callback(Object.values(this.members));
    }
    return this;
  }

  joining(callback: Callback): this {
    return this.on('pusher:member_added:info', callback);
  }

  leaving(callback: Callback): this {
    return this.on('pusher:member_removed:info', callback);
  }

  // ---- Driven by PhoenixEcho ------------------------------------------------

  /** An event of the topic: to the global listeners and to who listens to that name. */
  receive(event: string, data: unknown): void {
    this.globals.forEach((listener) => listener(event, data));
    this.listeners.get(event)?.forEach((callback) => callback(data));
  }

  succeed(): void {
    this.joined = true;
    this.everJoined = true;
    this.receive('pusher:subscription_succeeded', this.membersPayload());
    this.onSubscribed.forEach((callback) => callback());
    this.onHere.forEach((callback) => callback(Object.values(this.members)));
  }

  fail(status: number, message: string): void {
    this.joined = false;
    const failure = { type: 'AuthError', status, error: message };
    this.receive('pusher:subscription_error', failure);
    this.onError.forEach((callback) => callback(failure));
  }

  /** The presence state of the server: `{ key: [info, …] }`. */
  syncMembers(state: Record<string, unknown[]>): void {
    const next: Record<string, unknown> = {};
    for (const [key, presences] of Object.entries(state)) {
      next[key] = stripMeta(presences[0]);
    }
    const before = this.members;
    this.members = next;
    if (!this.joined) {
      return;
    }
    for (const [id, info] of Object.entries(next)) {
      if (!(id in before)) {
        this.receive('pusher:member_added', { id, info });
        this.receive('pusher:member_added:info', info);
      }
    }
    for (const [id, info] of Object.entries(before)) {
      if (!(id in next)) {
        this.receive('pusher:member_removed', { id, info });
        this.receive('pusher:member_removed:info', info);
      }
    }
    this.onHere.forEach((callback) => callback(Object.values(next)));
  }

  /** The topic stopped for a moment: nobody is known to be there until it is joined again. */
  interrupt(): void {
    if (this.joined && this.presence) {
      this.syncMembers({});
    }
    this.joined = false;
  }

  reset(): void {
    this.joined = false;
    this.everJoined = false;
    this.room = null;
    this.members = {};
  }

  private membersPayload(): { members: Record<string, unknown>; count: number } | null {
    return this.presence ? { members: { ...this.members }, count: Object.keys(this.members).length } : null;
  }

  private on(event: string, callback: Callback): this {
    let callbacks = this.listeners.get(event);
    if (!callbacks) {
      callbacks = new Set();
      this.listeners.set(event, callbacks);
    }
    callbacks.add(callback);
    return this;
  }

  private off(event: string, callback?: Callback): this {
    if (callback) {
      this.listeners.get(event)?.delete(callback);
    } else {
      this.listeners.delete(event);
    }
    return this;
  }
}

export class PhoenixEcho {
  /** What `echo.connector` is to the code written for pusher-js. */
  readonly connector: {
    pusher: {
      connect: () => void;
      disconnect: () => void;
      user: { signin_requested: boolean };
      connection: {
        state: string;
        socket_id: string;
        bind: (event: 'state_change', callback: StateChange) => void;
        unbind: (event: 'state_change', callback: StateChange) => void;
      };
    };
    signin: () => void;
  };

  private readonly id = `${Math.floor(Math.random() * 1e9)}.${Date.now()}`;
  private readonly channels = new Map<string, PhoenixEchoChannel>();
  private readonly stateListeners = new Set<StateChange>();
  private client: PhoenixClient | null = null;
  private grant: Grant | null = null;
  private active = false;
  private pending: ReturnType<typeof setTimeout> | null = null;
  private refresh: ReturnType<typeof setTimeout> | null = null;
  private state = 'initialized';
  /** Number of the last token request sent: an older answer is ignored. */
  private requests = 0;

  constructor(
    private readonly http: HttpClient,
    private readonly tokenUrl: string
  ) {
    const currentState = (): string => this.state;
    // The network is back: ask for the token at once instead of waiting for
    // the next 10 s retry (the channels and their listeners are still there).
    if (typeof window !== 'undefined') {
      window.addEventListener('online', () => {
        if (this.active && this.state === 'unavailable') {
          this.schedule();
        }
      });
    }
    this.connector = {
      pusher: {
        connect: () => this.connect(),
        disconnect: () => this.disconnect(),
        user: { signin_requested: false },
        connection: {
          get state(): string {
            return currentState();
          },
          socket_id: this.id,
          bind: (_event, callback) => this.stateListeners.add(callback),
          unbind: (_event, callback) => this.stateListeners.delete(callback)
        }
      },
      // The account is known from the token: nothing to sign in.
      signin: () => undefined
    };
  }

  socketId(): string {
    return this.id;
  }

  private(name: string): PhoenixEchoChannel {
    return this.acquire(`private-${name}`);
  }

  join(name: string): PhoenixEchoChannel {
    return this.acquire(`presence-${name}`);
  }

  channel(name: string): PhoenixEchoChannel {
    return this.acquire(name);
  }

  leave(name: string): void {
    [name, `private-${name}`, `presence-${name}`].forEach((topic) => this.leaveChannel(topic));
  }

  leaveChannel(topic: string): void {
    const channel = this.channels.get(topic);
    if (!channel) {
      return;
    }
    this.channels.delete(topic);
    if (channel.room && this.client) {
      void this.client.removeChannel(channel.room);
    }
    channel.reset();
  }

  connect(): void {
    this.active = true;
    this.schedule();
  }

  disconnect(): void {
    this.active = false;
    this.clearTimers();
    this.channels.forEach((channel) => channel.reset());
    try {
      this.client?.disconnect();
    } catch {
      // Already closed.
    }
    this.client = null;
    this.grant = null;
    this.setState('disconnected');
  }

  // ---- Internals -------------------------------------------------------------

  private acquire(topic: string): PhoenixEchoChannel {
    let channel = this.channels.get(topic);
    if (!channel) {
      channel = new PhoenixEchoChannel(topic, this);
      this.channels.set(topic, channel);
      this.active = true;
      this.schedule();
    }
    return channel;
  }

  /** Several channels asked in the same tick share one token request. */
  private schedule(): void {
    if (this.pending === null) {
      this.pending = setTimeout(() => {
        this.pending = null;
        void this.authorize();
      }, 20);
    }
  }

  private async authorize(): Promise<void> {
    if (!this.active) {
      return;
    }
    const wanted = [...this.channels.values()].filter((channel) => channel.guarded).map((channel) => channel.topic);
    const asked = new Set(wanted);
    const request = ++this.requests;
    let grant: Grant | null = null;
    try {
      const body = await firstValueFrom(this.http.post<{ data: Grant }>(this.tokenUrl, { channels: wanted }, { withCredentials: true }));
      grant = body.data;
    } catch {
      grant = null;
    }
    // A channel asked for while this request was on its way has its own
    // request behind it: this answer is out of date, the next one decides.
    if (!this.active || request !== this.requests) {
      return;
    }
    if (!grant?.enabled || !grant.url || !grant.token) {
      // The API did not answer, or has no realtime server for now: the
      // channels wait (their listeners stay) and the question is asked again.
      this.setState('unavailable');
      if (this.refresh !== null) {
        clearTimeout(this.refresh);
      }
      this.refresh = setTimeout(() => void this.authorize(), 10_000);
      return;
    }
    this.grant = grant;

    if (!this.client) {
      this.setState('connecting');
      this.client = new PhoenixClient(grant.url, { params: { apikey: grant.token } });
    }
    await this.client.setAuth(grant.token);
    this.setState('connected');

    const granted = new Set(grant.topics ?? []);
    for (const channel of this.channels.values()) {
      if (channel.guarded && !granted.has(channel.topic)) {
        // Refused only if it was part of the question; a channel added since
        // was not asked about yet (its request is scheduled).
        if (asked.has(channel.topic)) {
          channel.fail(403, 'This channel is refused to this account.');
        } else {
          this.schedule();
        }
      } else if (!channel.room) {
        this.open(channel);
      }
    }

    if (this.refresh !== null) {
      clearTimeout(this.refresh);
    }
    this.refresh = setTimeout(() => void this.authorize(), Math.max(30, (grant.expires_in ?? 600) - 60) * 1000);
  }

  private open(channel: PhoenixEchoChannel): void {
    const client = this.client;
    if (!client) {
      return;
    }
    const key = String(this.grant?.user_id ?? this.id);
    const room = client.channel(channel.topic, {
      config: { private: channel.guarded, ...(channel.presence ? { presence: { key } } : {}) }
    });
    channel.room = room;

    room.on('broadcast', { event: '*' }, (message) => {
      const { event, payload } = message as { event: string; payload?: Record<string, unknown> };
      // `toOthers()` on the API: an event this very client caused is dropped.
      if (payload && payload['__socket'] === this.id) {
        return;
      }
      if (payload && '__socket' in payload) {
        const { __socket: _ignored, ...rest } = payload;
        channel.receive(event, rest);
        return;
      }
      channel.receive(event, payload ?? {});
    });

    if (channel.presence) {
      room.on('presence', { event: 'sync' }, () => channel.syncMembers(room.presenceState() as Record<string, unknown[]>));
    }

    room.subscribe((status, error) => {
      if (status === 'SUBSCRIBED') {
        if (channel.presence) {
          channel.syncMembers(room.presenceState() as Record<string, unknown[]>);
          const info = this.grant?.presence?.[channel.topic];
          void room.track(info && typeof info === 'object' ? (info as Record<string, unknown>) : { id: key });
        }
        channel.succeed();
      } else if (status === 'CHANNEL_ERROR' || status === 'TIMED_OUT') {
        // Only a refusal of a channel that never opened is final. Anything
        // else (the server restarted, lost its database for a moment, the
        // token ended) is an interruption: the client joins again by itself,
        // with a fresh token, and the listeners stay in place. Reporting it
        // as an error would end them for good.
        const refused = /permission|unauthori[sz]ed/i.test(error?.message ?? '');
        if (refused && !channel.everJoined) {
          channel.fail(403, error?.message ?? status);
        } else {
          channel.interrupt();
          this.schedule();
        }
      } else if (status === 'CLOSED') {
        channel.interrupt();
      }
    });
  }

  private setState(next: string): void {
    if (next === this.state) {
      return;
    }
    const previous = this.state;
    this.state = next;
    this.stateListeners.forEach((listener) => listener({ previous, current: next }));
  }

  private clearTimers(): void {
    if (this.pending !== null) {
      clearTimeout(this.pending);
      this.pending = null;
    }
    if (this.refresh !== null) {
      clearTimeout(this.refresh);
      this.refresh = null;
    }
  }
}

/** A presence entry of the server without the reference it adds to it. */
function stripMeta(presence: unknown): unknown {
  if (presence && typeof presence === 'object' && 'presence_ref' in presence) {
    const { presence_ref: _ref, ...info } = presence as Record<string, unknown>;
    return info;
  }
  return presence;
}
