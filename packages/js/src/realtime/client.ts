import { RealtimeError } from '../errors.js';
import { Transport } from '../http.js';
import { PhoenixChannel, PhoenixSocket, WebSocketConstructor } from './phoenix.js';

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

export type RealtimeChangeType = 'INSERT' | 'UPDATE' | 'DELETE';

/** `postgres_changes` filter: the table is required, the event defaults to `*`. */
export interface PostgresChangesFilter {
  event?: RealtimeChangeType | '*';
  schema?: string;
  table: string;
}

/** Payload of a database change as packages/realtime broadcasts it. */
export interface PostgresChangesPayload<T extends Record<string, unknown> = Record<string, unknown>> {
  type: RealtimeChangeType;
  schema: string;
  table: string;
  commit_timestamp: string;
  record: T | null;
  /** In row visibility, never more than the primary key. */
  old_record: Partial<T> | null;
}

export interface BroadcastMessage<T = unknown> {
  type: 'broadcast';
  event: string;
  payload: T;
  /** Id of the member who sent it through the relay; null for a server event. */
  from: number | string | null;
  /**
   * Present on a message sent from the database (`realtime.send`): its id,
   * and `replayed: true` when it was missed and comes from the replay.
   */
  meta?: { id: number; replayed: boolean; relayedAt?: string };
}

/**
 * Broadcast Replay of a private channel: at each (re)join, the messages
 * sent from the database (`realtime.send`) that the account missed since
 * `since` (epoch milliseconds, ISO date or Date), the most recent `limit`
 * ones (the server caps it). After the first replay the client goes on
 * from where it stopped, so a network cut loses nothing kept by the server.
 */
export interface RealtimeReplayOptions {
  since: number | string | Date;
  limit?: number;
}

/** One message of `GET /realtime/v1/replay`. */
export interface ReplayedMessage {
  id: number;
  event: string;
  payload: unknown;
  relayed_at: string | null;
}

export type PresenceEvent = 'sync' | 'join' | 'leave';

export type PresenceMeta<T extends Record<string, unknown> = Record<string, unknown>> = T & { id?: number | string };

/** Members keyed by their presence key (the account id). */
export type PresenceState<T extends Record<string, unknown> = Record<string, unknown>> = Record<string, Array<PresenceMeta<T>>>;

export interface PresenceJoin<T extends Record<string, unknown> = Record<string, unknown>> {
  key: string;
  newPresences: Array<PresenceMeta<T>>;
}

export interface PresenceLeave<T extends Record<string, unknown> = Record<string, unknown>> {
  key: string;
  leftPresences: Array<PresenceMeta<T>>;
}

/**
 * - `room` (default): a room of packages/realtime, `presence-realtime.room.{name}`
 *   (presence, and messages between clients through the REST relay);
 * - `private`: an application private channel `private-{name}`: events
 *   broadcast by the API only.
 * `postgres_changes` listeners join the table channels whatever the kind.
 */
export type RealtimeChannelKind = 'room' | 'private';

export interface RealtimeChannelOptions {
  kind?: RealtimeChannelKind;
  /** Private channels only: replay the missed database broadcasts at each join. */
  replay?: RealtimeReplayOptions;
}

/** supabase-js `REALTIME_SUBSCRIBE_STATES`. */
export type SubscribeStatus = 'SUBSCRIBED' | 'TIMED_OUT' | 'CLOSED' | 'CHANNEL_ERROR';

/** Where a channel stands; `waiting` = observers exist but nobody is signed in or the server has no realtime. */
export type ChannelStatus = 'closed' | 'waiting' | 'subscribing' | 'subscribed' | 'channel_error';

export interface RealtimeGrant {
  enabled: boolean;
  /** WebSocket URL of the realtime server. */
  url?: string;
  /** Short-lived token: connection key, and `access_token` of each join. */
  token?: string;
  expires_in?: number;
  user_id?: number | string;
  /** The topics the account may join, among those asked. */
  topics?: string[];
  /** Presence info (id, name...) announced for each presence topic. */
  presence?: Record<string, Record<string, unknown>>;
}

export interface RealtimeChannelNames {
  table: string;
  user: string;
  room: string;
  event: string;
}

export const DEFAULT_CHANNEL_NAMES: RealtimeChannelNames = {
  table: 'realtime.{table}',
  user: 'realtime.user.{id}',
  room: 'realtime.room.{room}',
  event: 'postgres_changes'
};

/** What the realtime client needs from the auth client (kept narrow: no import cycle). */
export interface RealtimeAuthPort {
  /** Id of the signed-in account, null when nobody is. */
  userId(): number | string | null;
  /** Calls back on every change; `signedIn` says whether a session exists. Returns the unsubscribe. */
  onChange(callback: (signedIn: boolean) => void): () => void;
}

export interface RealtimeClientOptions {
  /** `POST` endpoint that lists the topics the account may join and gives the token. */
  grantUrl: string;
  /** Relay of messages between clients: `POST {relayUrl}/broadcast`. */
  relayUrl: string;
  transport: Transport<RealtimeError>;
  auth?: RealtimeAuthPort;
  /** Custom grant source (tests, other deployments). */
  grant?: (topics: string[]) => Promise<RealtimeGrant>;
  WebSocket?: WebSocketConstructor;
  heartbeatIntervalMs?: number;
  timeout?: number;
  reconnectAfterMs?: (tries: number) => number;
  channelNames?: RealtimeChannelNames;
  /** Debounce of the grant request, so channels created together share one (default 20 ms). */
  authorizeDelayMs?: number;
  /** Delay before asking again when the server has no realtime or did not answer (default 10 s). */
  retryDelayMs?: number;
  logger?: (kind: string, message: string, data?: unknown) => void;
}

const guardedTopic = (topic: string): boolean => topic.startsWith('private-') || topic.startsWith('presence-');
const stripRef = (meta: Record<string, unknown>): Record<string, unknown> => {
  const { phx_ref: _ref, phx_ref_prev: _prev, presence_ref: _p, ...rest } = meta;
  return rest;
};

// ---------------------------------------------------------------------------
// Channel
// ---------------------------------------------------------------------------

type PostgresListener = { filter: PostgresChangesFilter; callback: (payload: PostgresChangesPayload) => void };
type BroadcastListener = { event: string; callback: (message: BroadcastMessage) => void };
type PresenceListener = { event: PresenceEvent; callback: (payload: never) => void };

/** `supabase.channel(name)`: `.on(...).subscribe()`. */
export class RealtimeChannel {
  status: ChannelStatus = 'closed';
  private readonly postgres: PostgresListener[] = [];
  private readonly broadcasts: BroadcastListener[] = [];
  private readonly presences: PresenceListener[] = [];
  private presence: PresenceState = {};
  private tracked: Record<string, unknown> | null = null;
  private readonly topicStates = new Map<string, 'joining' | 'joined' | 'failed'>();
  private statusCallback: ((status: SubscribeStatus, error?: RealtimeError) => void) | null = null;
  private lastReported: SubscribeStatus | null = null;
  private subscribed = false;

  /** @internal */
  private readonly seenIds = new Set<number>();
  private replayCursor: number | null = null;
  private clockOffset = 0;
  private replaying = false;
  private replayUpToDate = false;

  constructor(
    readonly name: string,
    readonly kind: RealtimeChannelKind,
    private readonly client: RealtimeClient,
    private readonly replay: RealtimeReplayOptions | null = null
  ) {
    if (replay && kind !== 'private') {
      throw new Error('replay exists on private channels only.');
    }
  }

  on<T extends Record<string, unknown> = Record<string, unknown>>(type: 'postgres_changes', filter: PostgresChangesFilter, callback: (payload: PostgresChangesPayload<T>) => void): this;
  on<T = unknown>(type: 'broadcast', filter: { event: string }, callback: (message: BroadcastMessage<T>) => void): this;
  on(type: 'presence', filter: { event: 'sync' }, callback: () => void): this;
  on<T extends Record<string, unknown> = Record<string, unknown>>(type: 'presence', filter: { event: 'join' }, callback: (payload: PresenceJoin<T>) => void): this;
  on<T extends Record<string, unknown> = Record<string, unknown>>(type: 'presence', filter: { event: 'leave' }, callback: (payload: PresenceLeave<T>) => void): this;
  on(type: string, filter: unknown, callback: unknown): this {
    if (this.subscribed) {
      throw new Error('Add the listeners with on() before subscribe().');
    }
    if (type === 'postgres_changes') {
      this.postgres.push({ filter: filter as PostgresChangesFilter, callback: callback as PostgresListener['callback'] });
    } else if (type === 'broadcast') {
      this.broadcasts.push({ event: (filter as { event: string }).event, callback: callback as BroadcastListener['callback'] });
    } else if (type === 'presence') {
      this.presences.push({ event: (filter as { event: PresenceEvent }).event, callback: callback as PresenceListener['callback'] });
    } else {
      throw new Error(`Unknown listener type: ${type}`);
    }
    return this;
  }

  /** Joins the topics; `callback` follows the status (`SUBSCRIBED`, `CHANNEL_ERROR`, `TIMED_OUT`, `CLOSED`). */
  subscribe(callback?: (status: SubscribeStatus, error?: RealtimeError) => void): this {
    if (this.subscribed) {
      return this;
    }
    this.subscribed = true;
    this.statusCallback = callback ?? null;
    this.client.attach(this);
    return this;
  }

  async unsubscribe(): Promise<void> {
    if (!this.subscribed) {
      return;
    }
    this.subscribed = false;
    await this.client.detach(this);
    this.status = 'closed';
    this.topicStates.clear();
    this.presence = {};
    this.rawPresence = {};
    this.report('CLOSED');
  }

  /**
   * Sends a message to the other members of a room through the REST relay
   * (`POST /realtime/v1/broadcast`). Private channels are written by the API only.
   */
  async send<T = unknown>(message: { type: 'broadcast'; event: string; payload?: T }): Promise<{ data: { channel: string; event: string } | null; error: RealtimeError | null }> {
    if (this.kind !== 'room') {
      return { data: null, error: new RealtimeError('Clients cannot send on a private channel: only the API broadcasts there.', 0, 'not_supported') };
    }
    return this.client.relay(this.name, message.event, (message.payload ?? {}) as Record<string, unknown>);
  }

  /** Announces (or updates) the state of this client in the room's presence. */
  async track(state: Record<string, unknown>): Promise<{ data: 'ok' | null; error: RealtimeError | null }> {
    if (this.kind !== 'room') {
      return { data: null, error: new RealtimeError('Presence exists on rooms only.', 0, 'not_supported') };
    }
    this.tracked = state;
    return this.pushPresence({ type: 'presence', event: 'track', payload: this.client.presenceInfo(this.mainTopic, state) });
  }

  async untrack(): Promise<{ data: 'ok' | null; error: RealtimeError | null }> {
    this.tracked = null;
    return this.pushPresence({ type: 'presence', event: 'untrack' });
  }

  presenceState<T extends Record<string, unknown> = Record<string, unknown>>(): PresenceState<T> {
    return structuredCloneSafe(this.presence) as PresenceState<T>;
  }

  /** @internal Topic of the room or private channel. */
  get mainTopic(): string {
    const names = this.client.channelNames;
    return this.kind === 'room' ? `presence-${names.room.replace('{room}', this.name)}` : `private-${this.name}`;
  }

  /** @internal Every topic this channel needs; throws when the account is unknown. */
  topics(userId: number | string | null): string[] {
    const names = this.client.channelNames;
    const topics = [this.mainTopic];
    if (this.postgres.length > 0) {
      if (userId === null) {
        throw new RealtimeError('postgres_changes needs a signed-in account.', 401, 'unauthenticated');
      }
      topics.push(`private-${names.user.replace('{id}', String(userId))}`);
      for (const { filter } of this.postgres) {
        topics.push(`private-${names.table.replace('{table}', filter.table)}`);
      }
    }
    return [...new Set(topics)];
  }

  /** @internal */
  get isSubscribed(): boolean {
    return this.subscribed;
  }

  /** @internal The server events of a topic: broadcast, presence_state, presence_diff. */
  deliver(topic: string, event: string, payload: Record<string, unknown>): void {
    if (event === 'broadcast') {
      this.deliverBroadcast(topic, payload);
    } else if (topic === this.mainTopic && event === 'presence_state') {
      this.rawPresence = {};
      for (const [key, value] of Object.entries(payload)) {
        this.rawPresence[key] = entriesOf(value);
      }
      this.rebuildPresence();
      this.fire('sync', undefined as never);
    } else if (topic === this.mainTopic && event === 'presence_diff') {
      this.applyDiff(payload);
    }
  }

  /** @internal */
  topicState(topic: string, state: 'joining' | 'joined' | 'failed', error?: RealtimeError, timedOut = false): void {
    if (!this.subscribed) {
      return;
    }
    this.topicStates.set(topic, state);
    const states = [...this.topicStates.values()];
    if (states.includes('failed')) {
      this.status = 'channel_error';
      this.report(timedOut ? 'TIMED_OUT' : 'CHANNEL_ERROR', error);
    } else if (states.length > 0 && states.every((s) => s === 'joined')) {
      const rejoined = this.status !== 'subscribed';
      this.status = 'subscribed';
      this.report('SUBSCRIBED');
      if (rejoined && this.replay) {
        void this.runReplay();
      }
      if (this.kind === 'room') {
        // Announce the account (and the tracked state, again after a rejoin), as a tab of the Angular app does.
        void this.pushPresence({ type: 'presence', event: 'track', payload: this.client.presenceInfo(this.mainTopic, this.tracked ?? {}) });
      }
    } else {
      this.status = 'subscribing';
    }
  }

  /** @internal The client has nobody to join for (signed out, realtime off). */
  setWaiting(): void {
    if (this.subscribed) {
      this.status = 'waiting';
      this.topicStates.clear();
      this.lastReported = null;
    }
  }

  private async pushPresence(payload: Record<string, unknown>): Promise<{ data: 'ok' | null; error: RealtimeError | null }> {
    const reply = await this.client.pushOn(this.mainTopic, 'presence', payload);
    return reply.status === 'ok' ? { data: 'ok', error: null } : { data: null, error: new RealtimeError(`Presence ${String(payload['event'])} failed (${reply.status}).`, 0, reply.status === 'timeout' ? 'timeout' : 'channel_error') };
  }

  private report(status: SubscribeStatus, error?: RealtimeError): void {
    if (status === this.lastReported && status !== 'CHANNEL_ERROR') {
      return;
    }
    this.lastReported = status;
    this.statusCallback?.(status, error);
  }

  private deliverBroadcast(topic: string, envelope: Record<string, unknown>): void {
    const event = String(envelope['event'] ?? '');
    const data = envelope['payload'];
    const eventName = this.client.channelNames.event;

    if (topic !== this.mainTopic || event === eventName) {
      // Database change on a table or user topic (or the main one).
      if (event === eventName && isRecord(data)) {
        const change = data as unknown as PostgresChangesPayload;
        for (const listener of this.postgres) {
          const { filter } = listener;
          if (filter.table === change.table && (filter.schema ?? 'public') === (change.schema ?? 'public') && ((filter.event ?? '*') === '*' || filter.event === change.type)) {
            listener.callback(change);
          }
        }
        return;
      }
      if (topic !== this.mainTopic) {
        return;
      }
    }

    let payload: unknown = data;
    let from: BroadcastMessage['from'] = null;
    let meta: BroadcastMessage['meta'];
    if (this.kind === 'room' && isRecord(data) && 'payload' in data) {
      payload = data['payload'];
      from = (data['from'] as BroadcastMessage['from']) ?? null;
    } else if (isRecord(data) && ('__socket' in data || '__id' in data)) {
      const { __socket: _ignored, __id: id, ...rest } = data;
      payload = rest;
      if (typeof id === 'number') {
        if (this.replay) {
          if (this.seenIds.has(id)) {
            return;
          }
          this.remember(id);
          // What arrives live moves the point the next replay starts from,
          // once the last replay succeeded (otherwise a gap would be skipped).
          if (this.replayUpToDate) {
            this.replayCursor = Math.max(this.replayCursor ?? 0, Date.now() + this.clockOffset - REPLAY_OVERLAP_MS);
          }
        }
        meta = { id, replayed: false };
      }
    }
    this.emit(event, payload, from, meta);
  }

  private emit(event: string, payload: unknown, from: BroadcastMessage['from'], meta: BroadcastMessage['meta']): void {
    for (const listener of this.broadcasts) {
      if (listener.event === '*' || listener.event === event) {
        listener.callback(meta ? { type: 'broadcast', event, payload, from, meta } : { type: 'broadcast', event, payload, from });
      }
    }
  }

  private remember(id: number): void {
    this.seenIds.add(id);
    if (this.seenIds.size > 2000) {
      this.seenIds.delete(this.seenIds.values().next().value as number);
    }
  }

  /**
   * Asks the API for what the channel missed and hands it to the broadcast
   * listeners, oldest first. A failure is logged by the client and tried
   * again at the next join.
   */
  private async runReplay(): Promise<void> {
    if (!this.replay || this.replaying) {
      return;
    }
    this.replaying = true;
    this.replayUpToDate = false;
    try {
      const since = this.replayCursor ?? toEpochMs(this.replay.since);
      const { data } = await this.client.replay(this.mainTopic, since, this.replay.limit);
      if (!data || !this.subscribed) {
        return;
      }
      const serverNow = Date.parse(data.server_time);
      if (Number.isFinite(serverNow)) {
        this.clockOffset = serverNow - Date.now();
        // A little overlap: a message relayed while the answer was built is
        // asked again next time, and dropped here by its id.
        this.replayCursor = Math.max(since, serverNow - REPLAY_OVERLAP_MS);
        this.replayUpToDate = true;
      }
      for (const message of data.messages) {
        if (this.seenIds.has(message.id)) {
          continue;
        }
        this.remember(message.id);
        this.emit(message.event, message.payload, null, { id: message.id, replayed: true, ...(message.relayed_at ? { relayedAt: message.relayed_at } : {}) });
      }
    } finally {
      this.replaying = false;
    }
  }

  private applyDiff(diff: Record<string, unknown>): void {
    const joins = isRecord(diff['joins']) ? diff['joins'] : {};
    const leaves = isRecord(diff['leaves']) ? diff['leaves'] : {};

    for (const [key, value] of Object.entries(leaves)) {
      const gone = entriesOf(value);
      const refs = new Set(gone.map((entry) => entry.ref));
      this.rawPresence[key] = (this.rawPresence[key] ?? []).filter((entry) => !refs.has(entry.ref));
      this.rebuildPresence();
      this.fire('leave', { key, leftPresences: gone.map((entry) => entry.meta) } as never);
    }
    for (const [key, value] of Object.entries(joins)) {
      const added = entriesOf(value);
      this.rawPresence[key] = [...(this.rawPresence[key] ?? []), ...added];
      this.rebuildPresence();
      this.fire('join', { key, newPresences: added.map((entry) => entry.meta) } as never);
    }
    this.fire('sync', undefined as never);
  }

  // Entries keep the server reference (`phx_ref`) so a `leave` removes the right one.
  private rawPresence: Record<string, Array<{ ref: string; meta: PresenceMeta }>> = {};

  private rebuildPresence(): void {
    this.presence = {};
    for (const [key, entries] of Object.entries(this.rawPresence)) {
      if (entries.length > 0) {
        this.presence[key] = entries.map((entry) => entry.meta);
      }
    }
  }

  private fire(event: PresenceEvent, payload: never): void {
    for (const listener of this.presences) {
      if (listener.event === event) {
        listener.callback(payload);
      }
    }
  }
}

const REPLAY_OVERLAP_MS = 30_000;

function toEpochMs(value: number | string | Date): number {
  if (value instanceof Date) {
    return value.getTime();
  }
  if (typeof value === 'number') {
    return value;
  }
  const parsed = Date.parse(value);
  return Number.isFinite(parsed) ? parsed : Date.now();
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function entriesOf(value: unknown): Array<{ ref: string; meta: PresenceMeta }> {
  const metas = isRecord(value) && Array.isArray(value['metas']) ? value['metas'] : Array.isArray(value) ? value : [];
  return metas.filter(isRecord).map((meta) => ({ ref: String(meta['phx_ref'] ?? ''), meta: stripRef(meta) as PresenceMeta }));
}

function structuredCloneSafe<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T;
}

// ---------------------------------------------------------------------------
// Client
// ---------------------------------------------------------------------------

interface TopicSubscription {
  topic: string;
  owners: Set<RealtimeChannel>;
  phoenix: PhoenixChannel | null;
  everJoined: boolean;
}

/**
 * `supabase.channel()`: one Phoenix socket shared by every channel, a token
 * granted by the API for the private topics (renewed before it ends and at
 * each reconnection), channels that wait for a signed-in account.
 */
export class RealtimeClient {
  readonly channelNames: RealtimeChannelNames;
  private socket: PhoenixSocket | null = null;
  private grant: RealtimeGrant | null = null;
  private grantExpiresAt = 0;
  private readonly channels = new Set<RealtimeChannel>();
  private readonly subscriptions = new Map<string, TopicSubscription>();
  private pending: ReturnType<typeof setTimeout> | null = null;
  private renewal: ReturnType<typeof setTimeout> | null = null;
  private requests = 0;
  private forceRefresh = false;
  private forceRenewal = false;
  private lastAsked = new Set<string>();
  private unsubscribeAuth: (() => void) | null = null;
  /** The account the current grant and socket belong to (undefined: none yet). */
  private grantedFor: number | string | null | undefined = undefined;
  /** The last signed-in account seen (undefined: none yet). */
  private lastUser: number | string | null | undefined = undefined;

  constructor(private readonly options: RealtimeClientOptions) {
    this.channelNames = options.channelNames ?? DEFAULT_CHANNEL_NAMES;
    this.unsubscribeAuth =
      options.auth?.onChange((signedIn) => {
        if (!signedIn) {
          this.teardown();
          return;
        }
        // Another account than the one the socket was opened for (a sign-in
        // without a sign-out in between): never keep the previous account's
        // grant, socket or user topics; everything joins again for the new one.
        // The last account seen is tracked too, so a grant still being asked
        // for the previous account (no grant yet) is dropped as well:
        // teardown() bumps `requests`, the answer in flight is ignored.
        const current = options.auth?.userId() ?? null;
        const known = this.grantedFor !== undefined ? this.grantedFor : this.lastUser;
        if (known !== undefined && String(known) !== String(current)) {
          this.teardown();
        }
        this.lastUser = current;
        this.schedule();
      }) ?? null;
  }

  channel(name: string, options: RealtimeChannelOptions = {}): RealtimeChannel {
    const kind = options.kind ?? 'room';
    for (const existing of this.channels) {
      if (existing.name === name && existing.kind === kind && !existing.isSubscribed && !options.replay) {
        return existing;
      }
    }
    const channel = new RealtimeChannel(name, kind, this, options.replay ?? null);
    this.channels.add(channel);
    return channel;
  }

  getChannels(): RealtimeChannel[] {
    return [...this.channels];
  }

  async removeChannel(channel: RealtimeChannel): Promise<void> {
    await channel.unsubscribe();
    this.channels.delete(channel);
  }

  async removeAllChannels(): Promise<void> {
    await Promise.all([...this.channels].map((channel) => this.removeChannel(channel)));
  }

  /** Closes the socket and every channel; listeners are kept (`connect()` or a new subscribe reopens). */
  disconnect(): void {
    this.teardown();
    this.unsubscribeAuth?.();
    this.unsubscribeAuth = null;
  }

  // ---- Used by RealtimeChannel -------------------------------------------------

  /** @internal */
  attach(channel: RealtimeChannel): void {
    this.channels.add(channel);
    let topics: string[];
    try {
      topics = channel.topics(this.options.auth?.userId() ?? null);
    } catch (error) {
      if (error instanceof RealtimeError) {
        // Nobody signed in: wait for the session.
        channel.setWaiting();
        this.waitingForSession.add(channel);
        return;
      }
      throw error;
    }
    for (const topic of topics) {
      let subscription = this.subscriptions.get(topic);
      if (!subscription) {
        subscription = { topic, owners: new Set(), phoenix: null, everJoined: false };
        this.subscriptions.set(topic, subscription);
      }
      subscription.owners.add(channel);
      channel.topicState(topic, subscription.phoenix?.isJoined ? 'joined' : 'joining');
    }
    this.schedule();
  }

  private readonly waitingForSession = new Set<RealtimeChannel>();

  /** @internal */
  async detach(channel: RealtimeChannel): Promise<void> {
    this.waitingForSession.delete(channel);
    for (const subscription of [...this.subscriptions.values()]) {
      if (!subscription.owners.delete(channel) || subscription.owners.size > 0) {
        continue;
      }
      this.subscriptions.delete(subscription.topic);
      if (subscription.phoenix) {
        await subscription.phoenix.leave();
      }
    }
    if (this.subscriptions.size === 0) {
      this.teardown();
    }
  }

  /** @internal Sends on the main topic of a channel; `error` when it is not open. */
  async pushOn(topic: string, event: string, payload: Record<string, unknown>): Promise<{ status: 'ok' | 'error' | 'timeout' }> {
    const phoenix = this.subscriptions.get(topic)?.phoenix;
    if (!phoenix) {
      return { status: 'error' };
    }
    return phoenix.push(event, payload);
  }

  /** @internal Presence info announced for a topic, merged with the state the client tracks. */
  presenceInfo(topic: string, state: Record<string, unknown>): Record<string, unknown> {
    const granted = this.grant?.presence?.[topic];
    const base = granted && typeof granted === 'object' ? granted : { id: this.presenceKey() };
    return { ...base, ...state };
  }

  /** @internal Relay of a room message (`POST {relayUrl}/broadcast`). */
  async relay(room: string, event: string, payload: Record<string, unknown>): Promise<{ data: { channel: string; event: string } | null; error: RealtimeError | null }> {
    try {
      const body = await this.options.transport.json<{ data: { channel: string; event: string } }>(`${this.options.relayUrl.replace(/\/+$/, '')}/broadcast`, {
        method: 'POST',
        json: { room, event, payload }
      });
      return { data: body.data, error: null };
    } catch (error) {
      return { data: null, error: error instanceof RealtimeError ? error : new RealtimeError(String(error), 0, 'network_error') };
    }
  }

  // ---- Authorization cycle -----------------------------------------------------

  /**
   * `GET {relayUrl}/replay`: the database broadcasts of one private topic
   * relayed since `since` (epoch milliseconds), for an account that may join it.
   */
  async replay(topic: string, since: number, limit?: number): Promise<{ data: { topic: string; messages: ReplayedMessage[]; server_time: string } | null; error: RealtimeError | null }> {
    const query = new URLSearchParams({ topic, since: String(Math.max(0, Math.floor(since))) });
    if (limit !== undefined) {
      query.set('limit', String(limit));
    }
    try {
      const base = this.options.relayUrl.replace(/\/+$/, '');
      const body = await this.options.transport.json<{ data: { topic: string; messages: ReplayedMessage[]; server_time: string } }>(`${base}/replay?${query.toString()}`, { method: 'GET' });
      return { data: body.data, error: null };
    } catch (error) {
      this.options.logger?.('realtime', 'replay failed', error);
      return { data: null, error: error instanceof RealtimeError ? error : new RealtimeError(String(error), 0, 'network_error') };
    }
  }

  private schedule(delay = this.options.authorizeDelayMs ?? 20): void {
    if (this.pending === null) {
      this.pending = setTimeout(() => {
        this.pending = null;
        void this.authorize();
      }, delay);
      (this.pending as { unref?: () => void }).unref?.();
    }
  }

  private guardedTopics(): string[] {
    return [...this.subscriptions.keys()].filter(guardedTopic);
  }

  private async requestGrant(topics: string[]): Promise<RealtimeGrant | null> {
    try {
      if (this.options.grant) {
        return await this.options.grant(topics);
      }
      const body = await this.options.transport.json<{ data: RealtimeGrant }>(this.options.grantUrl, { method: 'POST', json: { channels: topics } });
      return body.data;
    } catch (error) {
      this.options.logger?.('realtime', 'grant request failed', error);
      return null;
    }
  }

  private async authorize(): Promise<void> {
    if (this.subscriptions.size === 0 && this.waitingForSession.size === 0) {
      return;
    }
    // Channels that waited for a session retry now.
    for (const channel of [...this.waitingForSession]) {
      this.waitingForSession.delete(channel);
      this.attach(channel);
    }
    if (this.subscriptions.size === 0) {
      return;
    }
    const asked = new Set(this.guardedTopics());
    const forced = this.forceRenewal;
    this.forceRenewal = false;
    // Already open under a valid token for these topics (the initial session event arrives late): nothing to ask.
    if (!forced && this.grant && this.grantExpiresAt - Date.now() > 60_000 && [...asked].every((topic) => this.lastAsked.has(topic)) && [...this.subscriptions.values()].every((sub) => sub.phoenix)) {
      return;
    }
    this.lastAsked = asked;
    const request = ++this.requests;
    const askedFor = this.options.auth?.userId() ?? null;
    const grant = await this.requestGrant([...asked]);
    // A channel added while this request was in flight has its own request behind it.
    if (request !== this.requests) {
      return;
    }
    // Answered for another account than the one signed in now (or than the
    // one it was asked for): never used; a fresh grant is asked.
    const now = this.options.auth?.userId() ?? null;
    if (String(askedFor) !== String(now) || (grant?.user_id !== undefined && String(grant.user_id) !== String(now))) {
      this.teardown();
      this.lastUser = now;
      this.schedule();
      return;
    }
    if (!grant?.enabled || !grant.url || !grant.token) {
      this.subscriptions.forEach((sub) => sub.owners.forEach((owner) => owner.setWaiting()));
      this.schedule(this.options.retryDelayMs ?? 10_000);
      return;
    }
    this.useGrant(grant);

    const granted = new Set(grant.topics ?? []);
    for (const subscription of this.subscriptions.values()) {
      if (guardedTopic(subscription.topic) && !granted.has(subscription.topic)) {
        if (asked.has(subscription.topic)) {
          const error = new RealtimeError(`The channel ${subscription.topic} is refused to this account.`, 403, 'forbidden');
          subscription.owners.forEach((owner) => owner.topicState(subscription.topic, 'failed', error));
        } else {
          this.schedule();
        }
      } else if (!subscription.phoenix) {
        this.open(subscription);
      }
    }
    this.armRenewal(grant);
  }

  private useGrant(grant: RealtimeGrant): void {
    this.grant = grant;
    this.grantedFor = grant.user_id ?? this.options.auth?.userId() ?? null;
    this.grantExpiresAt = Date.now() + (grant.expires_in ?? 600) * 1000;
    this.forceRefresh = false;
    if (!this.socket) {
      this.socket = new PhoenixSocket(grant.url as string, {
        params: () => ({ apikey: this.grant?.token ?? '' }),
        WebSocket: this.options.WebSocket,
        heartbeatIntervalMs: this.options.heartbeatIntervalMs,
        timeout: this.options.timeout,
        reconnectAfterMs: this.options.reconnectAfterMs,
        beforeConnect: () => this.refreshIfStale(),
        logger: this.options.logger
      });
      this.socket.onClose(() => {
        // Whatever the cause, the next connection uses a fresh token.
        this.forceRefresh = true;
      });
      this.socket.connect();
    } else {
      // New token for the channels already joined: the server swaps it in place.
      for (const subscription of this.subscriptions.values()) {
        if (subscription.phoenix?.isJoined) {
          void subscription.phoenix.push('access_token', { access_token: grant.token });
        }
      }
    }
  }

  /** Called before each (re)connection: a token near its end, or one that outlived a closed socket, is renewed. */
  private async refreshIfStale(): Promise<void> {
    if (!this.grant || (!this.forceRefresh && this.grantExpiresAt - Date.now() > 60_000)) {
      return;
    }
    const grant = await this.requestGrant(this.guardedTopics());
    if (grant?.enabled && grant.token) {
      this.grant = { ...this.grant, ...grant, url: this.grant.url };
      this.grantExpiresAt = Date.now() + (grant.expires_in ?? 600) * 1000;
      this.forceRefresh = false;
    }
  }

  private armRenewal(grant: RealtimeGrant): void {
    if (this.renewal !== null) {
      clearTimeout(this.renewal);
    }
    this.renewal = setTimeout(() => {
      this.renewal = null;
      this.forceRenewal = true;
      this.schedule(0);
    }, Math.max(30, (grant.expires_in ?? 600) - 60) * 1000);
    (this.renewal as { unref?: () => void }).unref?.();
  }

  private presenceKey(): string {
    return String(this.grant?.user_id ?? this.options.auth?.userId() ?? 'anonymous');
  }

  private open(subscription: TopicSubscription): void {
    const socket = this.socket;
    if (!socket) {
      return;
    }
    const topic = subscription.topic;
    const presence = topic.startsWith('presence-');
    const phoenix = socket.channel(`realtime:${topic}`, () => ({
      config: {
        broadcast: { self: false, ack: false },
        presence: presence ? { key: this.presenceKey() } : { key: '' },
        postgres_changes: [],
        private: guardedTopic(topic)
      },
      access_token: this.grant?.token
    }));
    subscription.phoenix = phoenix;

    phoenix.on('*', (payload, message) => {
      if (message.event === 'broadcast' || message.event === 'presence_state' || message.event === 'presence_diff') {
        subscription.owners.forEach((owner) => owner.deliver(topic, message.event, payload));
      }
    });
    phoenix.hooks = {
      onJoin: () => {
        subscription.everJoined = true;
        subscription.owners.forEach((owner) => owner.topicState(topic, 'joined'));
      },
      onJoinError: (reason, timedOut) => {
        const refused = /permission|unauthori[sz]ed|forbidden/i.test(JSON.stringify(reason));
        if (refused && !subscription.everJoined) {
          const error = new RealtimeError(`The channel ${topic} is refused to this account.`, 403, 'forbidden', null, reason);
          subscription.owners.forEach((owner) => owner.topicState(topic, 'failed', error));
          return false;
        }
        const error = new RealtimeError(timedOut ? `Joining ${topic} timed out.` : `Joining ${topic} failed.`, 0, timedOut ? 'timeout' : 'subscription_error', null, reason);
        subscription.owners.forEach((owner) => owner.topicState(topic, 'failed', error, timedOut));
        return true;
      },
      onInterrupted: () => {
        subscription.owners.forEach((owner) => owner.topicState(topic, 'joining'));
      }
    };
    phoenix.join();
  }

  private teardown(): void {
    for (const timer of [this.pending, this.renewal]) {
      if (timer !== null) {
        clearTimeout(timer);
      }
    }
    this.pending = null;
    this.renewal = null;
    this.requests++;
    this.socket?.disconnect();
    this.socket = null;
    this.grant = null;
    this.grantedFor = undefined;
    this.lastAsked = new Set<string>();
    // Channels keep their listeners and join again, under the new account, at the next sign-in.
    for (const subscription of this.subscriptions.values()) {
      subscription.owners.forEach((owner) => {
        owner.setWaiting();
        this.waitingForSession.add(owner);
      });
    }
    this.subscriptions.clear();
  }
}
