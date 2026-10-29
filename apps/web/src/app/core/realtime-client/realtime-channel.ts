import { NgZone } from '@angular/core';
import { BehaviorSubject, Observable, Subscriber } from 'rxjs';
import {
  BroadcastFilter,
  BroadcastMessage,
  BroadcastSend,
  PostgresChangesFilter,
  PostgresChangesPayload,
  PresenceFilter,
  PresenceJoin,
  PresenceLeave,
  PresenceMember,
  PresenceState,
  RealtimeChannelKind,
  RealtimeChannelNames,
  RealtimeChannelOptions,
  RealtimeChannelStatus,
  RealtimeError,
  RealtimeResult
} from './realtime-client.types';

/** The subset of a Laravel Echo (pusher) channel the client relies on; tests fake it. */
export interface EchoChannelLike {
  subscription: {
    bind_global(callback: (event: string, data: unknown) => void): unknown;
    unbind_global(callback?: (event: string, data: unknown) => void): unknown;
  };
}

export type EchoChannelType = 'private' | 'presence';

/** What a channel needs from the RealtimeClient (one Echo, one session). */
export interface RealtimeChannelHost {
  readonly names: RealtimeChannelNames;
  readonly zone: NgZone;
  /** Id of the signed-in user, null while the session is closed. */
  userId(): number | string | null;
  socketId(): string | null;
  acquire(type: EchoChannelType, name: string): EchoChannelLike;
  release(type: EchoChannelType, name: string): void;
  relay(room: string, event: string, payload: Record<string, unknown>, socketId: string | null): Promise<RealtimeResult<'ok'>>;
}

/** Relay events carrying the state a member `track()`s (never surfaced as broadcast). */
export const PRESENCE_TRACK_EVENT = 'realtime.presence.track';
export const PRESENCE_UNTRACK_EVENT = 'realtime.presence.untrack';

type Binding =
  | { type: 'postgres_changes'; filter: Required<Pick<PostgresChangesFilter, 'event' | 'schema' | 'table'>>; subscriber: Subscriber<PostgresChangesPayload> }
  | { type: 'broadcast'; filter: BroadcastFilter; subscriber: Subscriber<BroadcastMessage> }
  | { type: 'presence'; filter: PresenceFilter; subscriber: Subscriber<unknown> };

interface Handle {
  key: string;
  type: EchoChannelType;
  name: string;
  channel: EchoChannelLike;
  listener: (event: string, data: unknown) => void;
  joined: boolean;
}

/**
 * supabase-js RealtimeChannel (https://supabase.com/docs/reference/javascript/subscribe)
 * over Laravel Echo: `on()` returns an Observable whose subscription joins
 * the underlying Pusher channels, and whose unsubscription leaves them when
 * nobody listens any more.
 *
 * - `postgres_changes` {table}: joins `private-realtime.{table}` (records the
 *   subscription server side) AND `private-realtime.user.{id}` (receives the
 *   rows the RLS policies allow) in one go, as packages/realtime/README.md
 *   asks ("Conception du filtrage RLS"). Whatever the visibility of the
 *   table, the change arrives on one of the two and is matched on its table.
 * - `broadcast` / `presence` on a room: `presence-realtime.room.{topic}`;
 *   messages leave through POST /realtime/v1/broadcast (`send()`).
 * - `broadcast` on an application private channel (`kind: 'private'`):
 *   `private-{topic}`, raw payload of the API event.
 *
 * The channel only joins while the AuthClient reports an open session; the
 * RealtimeClient suspends it on SIGNED_OUT and resumes it on SIGNED_IN, the
 * observers staying subscribed in between (status `waiting`).
 */
export class RealtimeChannel {
  readonly kind: RealtimeChannelKind;

  private readonly bindings = new Set<Binding>();
  private readonly handles = new Map<string, Handle>();
  private readonly statusSubject = new BehaviorSubject<RealtimeChannelStatus>('closed');
  private readonly members = new Map<string, PresenceMember>();
  private readonly trackedStates = new Map<string, Record<string, unknown>>();
  private tracked: Record<string, unknown> | null = null;
  private closed = false;

  /** `closed` | `waiting` | `subscribing` | `subscribed` | `channel_error`. */
  readonly status$: Observable<RealtimeChannelStatus> = this.statusSubject.asObservable();

  constructor(
    readonly topic: string,
    options: RealtimeChannelOptions,
    private readonly host: RealtimeChannelHost
  ) {
    this.kind = options.kind ?? 'room';
  }

  get status(): RealtimeChannelStatus {
    return this.statusSubject.value;
  }

  // ---------------------------------------------------------------------
  // on()
  // ---------------------------------------------------------------------

  on<T extends Record<string, unknown> = Record<string, unknown>>(
    type: 'postgres_changes',
    filter: PostgresChangesFilter
  ): Observable<PostgresChangesPayload<T>>;
  on<T = unknown>(type: 'broadcast', filter: BroadcastFilter): Observable<BroadcastMessage<T>>;
  on<T extends Record<string, unknown> = Record<string, unknown>>(
    type: 'presence',
    filter: { event: 'sync' }
  ): Observable<PresenceState<T>>;
  on<T extends Record<string, unknown> = Record<string, unknown>>(
    type: 'presence',
    filter: { event: 'join' }
  ): Observable<PresenceJoin<T>>;
  on<T extends Record<string, unknown> = Record<string, unknown>>(
    type: 'presence',
    filter: { event: 'leave' }
  ): Observable<PresenceLeave<T>>;
  on(
    type: 'postgres_changes' | 'broadcast' | 'presence',
    filter: PostgresChangesFilter | BroadcastFilter | PresenceFilter
  ): Observable<unknown> {
    return new Observable<unknown>((subscriber) => {
      if (this.closed) {
        subscriber.error(new RealtimeError(`Channel [${this.topic}] was removed.`, 'not_joined'));
        return undefined;
      }
      const binding = this.toBinding(type, filter, subscriber as Subscriber<never>);
      this.bindings.add(binding);
      this.sync();
      return () => {
        this.bindings.delete(binding);
        this.sync();
      };
    });
  }

  // ---------------------------------------------------------------------
  // Presence and broadcast
  // ---------------------------------------------------------------------

  /** Members of the room, keyed by id, each with the state they track. */
  presenceState<T extends Record<string, unknown> = Record<string, unknown>>(): PresenceState<T> {
    const state: PresenceState<T> = {};
    this.members.forEach((member, key) => {
      state[key] = [{ ...member, ...(this.trackedStates.get(key) ?? {}) } as PresenceMember & T];
    });
    return state;
  }

  /**
   * Share a state with the other members (supabase-js `track()`). Pusher
   * presence carries the member information fixed at join; the tracked state
   * travels through the relay and is sent again to every newcomer.
   */
  async track(state: Record<string, unknown>): Promise<RealtimeResult<'ok'>> {
    this.tracked = state;
    const self = this.host.userId();
    if (self !== null) {
      this.trackedStates.set(String(self), state);
      this.emitPresence('sync');
    }
    if (!this.roomJoined()) {
      return { data: 'ok', error: null };
    }
    return this.host.relay(this.topic, PRESENCE_TRACK_EVENT, state, this.host.socketId());
  }

  async untrack(): Promise<RealtimeResult<'ok'>> {
    this.tracked = null;
    const self = this.host.userId();
    if (self !== null && this.trackedStates.delete(String(self))) {
      this.emitPresence('sync');
    }
    if (!this.roomJoined()) {
      return { data: 'ok', error: null };
    }
    return this.host.relay(this.topic, PRESENCE_UNTRACK_EVENT, {}, this.host.socketId());
  }

  /**
   * supabase-js `send({type: 'broadcast', event, payload})`: relayed by the
   * API to the other members of the room (the sender is excluded by its
   * socket id, like `self: false`).
   * https://supabase.com/docs/guides/realtime/broadcast#send-messages-using-rest-api
   */
  send<T extends Record<string, unknown>>(message: BroadcastSend<T>): Promise<RealtimeResult<'ok'>> {
    if (this.kind !== 'room') {
      return Promise.resolve({
        data: null,
        error: new RealtimeError(`Channel [${this.topic}] is an application channel: only the API broadcasts on it.`, 'not_supported')
      });
    }
    return this.host.relay(this.topic, message.event, message.payload ?? {}, this.host.socketId());
  }

  /** Leaves everything and completes the observers (supabase-js `unsubscribe()`). */
  unsubscribe(): void {
    this.closed = true;
    const bindings = [...this.bindings];
    this.bindings.clear();
    this.sync();
    bindings.forEach((binding) => binding.subscriber.complete());
    this.statusSubject.complete();
  }

  // ---------------------------------------------------------------------
  // Session lifecycle (called by the RealtimeClient)
  // ---------------------------------------------------------------------

  /** @internal The session opened, or the user changed: join if someone listens. */
  resume(): void {
    this.sync();
  }

  /** @internal The session closed: leave, forget the members, keep the observers. */
  suspend(): void {
    this.sync();
  }

  // ---------------------------------------------------------------------
  // Internals
  // ---------------------------------------------------------------------

  private toBinding(
    type: 'postgres_changes' | 'broadcast' | 'presence',
    filter: PostgresChangesFilter | BroadcastFilter | PresenceFilter,
    subscriber: Subscriber<never>
  ): Binding {
    switch (type) {
      case 'postgres_changes': {
        const changes = filter as PostgresChangesFilter;
        return {
          type,
          filter: { event: changes.event ?? '*', schema: changes.schema ?? 'public', table: changes.table },
          subscriber
        };
      }
      case 'broadcast':
        return { type, filter: filter as BroadcastFilter, subscriber };
      case 'presence':
        return { type, filter: filter as PresenceFilter, subscriber };
    }
  }

  /** Reconcile the joined Echo channels with the bindings and the session. */
  private sync(): void {
    const required = this.requiredChannels();

    this.handles.forEach((handle, key) => {
      if (!required.has(key)) {
        this.drop(handle);
      }
    });
    required.forEach((spec, key) => {
      if (!this.handles.has(key)) {
        this.open(key, spec.type, spec.name);
      }
    });

    this.updateStatus();
  }

  private requiredChannels(): Map<string, { type: EchoChannelType; name: string }> {
    const required = new Map<string, { type: EchoChannelType; name: string }>();
    const userId = this.host.userId();
    if (userId === null || this.bindings.size === 0) {
      return required;
    }

    this.bindings.forEach((binding) => {
      if (binding.type === 'postgres_changes') {
        const table = this.host.names.table.replace('{table}', binding.filter.table);
        const user = this.host.names.user.replace('{id}', String(userId));
        required.set(`private:${table}`, { type: 'private', name: table });
        required.set(`private:${user}`, { type: 'private', name: user });
      } else {
        const main = this.mainChannel();
        required.set(`${main.type}:${main.name}`, main);
      }
    });
    return required;
  }

  private mainChannel(): { type: EchoChannelType; name: string } {
    return this.kind === 'room'
      ? { type: 'presence', name: this.host.names.room.replace('{room}', this.topic) }
      : { type: 'private', name: this.topic };
  }

  private open(key: string, type: EchoChannelType, name: string): void {
    const channel = this.host.acquire(type, name);
    const listener = (event: string, data: unknown): void => {
      this.host.zone.run(() => this.dispatch(key, event, data));
    };
    channel.subscription.bind_global(listener);
    this.handles.set(key, { key, type, name, channel, listener, joined: false });
  }

  private drop(handle: Handle): void {
    handle.channel.subscription.unbind_global(handle.listener);
    this.handles.delete(handle.key);
    this.host.release(handle.type, handle.name);
    if (handle.type === 'presence') {
      this.members.clear();
      this.trackedStates.clear();
    }
  }

  private roomJoined(): boolean {
    const main = this.mainChannel();
    return this.kind === 'room' && this.handles.get(`${main.type}:${main.name}`)?.joined === true;
  }

  private updateStatus(): void {
    if (this.closed) {
      return;
    }
    let next: RealtimeChannelStatus;
    if (this.bindings.size === 0) {
      next = 'closed';
    } else if (this.handles.size === 0) {
      next = 'waiting';
    } else {
      next = [...this.handles.values()].every((handle) => handle.joined) ? 'subscribed' : 'subscribing';
    }
    if (next !== this.statusSubject.value) {
      this.statusSubject.next(next);
    }
  }

  private dispatch(key: string, event: string, data: unknown): void {
    const handle = this.handles.get(key);
    if (!handle) {
      return;
    }
    switch (event) {
      case 'pusher:subscription_succeeded':
        handle.joined = true;
        if (handle.type === 'presence') {
          this.setMembers((data as { members?: Record<string, PresenceMember> } | null)?.members ?? {});
          this.emitPresence('sync');
          if (this.tracked !== null) {
            void this.host.relay(this.topic, PRESENCE_TRACK_EVENT, this.tracked, this.host.socketId());
          }
        }
        this.updateStatus();
        return;
      case 'pusher:subscription_error':
        this.fail(handle, data);
        return;
      case 'pusher:member_added':
        this.memberAdded(data as { id: string; info?: PresenceMember });
        return;
      case 'pusher:member_removed':
        this.memberRemoved(data as { id: string; info?: PresenceMember });
        return;
      default:
        break;
    }
    if (event.startsWith('pusher:') || event.startsWith('pusher_internal:')) {
      return;
    }
    const main = this.mainChannel();
    if (handle.key !== `${main.type}:${main.name}`) {
      // A table or user channel: database changes only.
      if (event === this.host.names.event) {
        this.dispatchChange(data as PostgresChangesPayload);
      }
      return;
    }
    if (handle.type === 'presence' && (event === PRESENCE_TRACK_EVENT || event === PRESENCE_UNTRACK_EVENT)) {
      this.dispatchTracked(event, data as { payload?: Record<string, unknown>; from?: number | string });
      return;
    }
    this.dispatchBroadcast(event, data);
  }

  private dispatchChange(payload: PostgresChangesPayload): void {
    if (!payload || typeof payload.table !== 'string') {
      return;
    }
    this.bindings.forEach((binding) => {
      if (
        binding.type === 'postgres_changes' &&
        binding.filter.table === payload.table &&
        binding.filter.schema === (payload.schema ?? 'public') &&
        (binding.filter.event === '*' || binding.filter.event === payload.type)
      ) {
        binding.subscriber.next(payload);
      }
    });
  }

  private dispatchBroadcast(event: string, data: unknown): void {
    const message: BroadcastMessage =
      this.kind === 'room'
        ? {
            event,
            payload: (data as { payload?: unknown } | null)?.payload ?? data,
            from: (data as { from?: number | string } | null)?.from ?? null
          }
        : { event, payload: data, from: null };
    this.bindings.forEach((binding) => {
      if (binding.type === 'broadcast' && (binding.filter.event === '*' || binding.filter.event === event)) {
        binding.subscriber.next(message);
      }
    });
  }

  private dispatchTracked(event: string, data: { payload?: Record<string, unknown>; from?: number | string }): void {
    if (data?.from === undefined || data.from === null) {
      return;
    }
    const key = String(data.from);
    if (event === PRESENCE_TRACK_EVENT) {
      this.trackedStates.set(key, data.payload ?? {});
    } else {
      this.trackedStates.delete(key);
    }
    this.emitPresence('sync');
  }

  private setMembers(members: Record<string, PresenceMember>): void {
    this.members.clear();
    this.trackedStates.clear();
    Object.keys(members).forEach((id) => this.members.set(id, { ...members[id], id: members[id]?.id ?? id }));
    const self = this.host.userId();
    if (self !== null && this.tracked !== null) {
      this.trackedStates.set(String(self), this.tracked);
    }
  }

  private memberAdded(member: { id: string; info?: PresenceMember }): void {
    if (!member || member.id === undefined) {
      return;
    }
    const key = String(member.id);
    const info: PresenceMember = { ...(member.info ?? {}), id: member.info?.id ?? member.id };
    this.members.set(key, info);
    const presence = this.presenceState();
    this.emitPresenceEvent('join', { key, currentPresences: presence[key] ?? [], newPresences: presence[key] ?? [] });
    this.emitPresence('sync');
    // The newcomer has not seen our state: send it again (to the whole room,
    // the relay has no addressee; the others overwrite an identical state).
    if (this.tracked !== null && this.roomJoined() && key !== String(this.host.userId())) {
      void this.host.relay(this.topic, PRESENCE_TRACK_EVENT, this.tracked, this.host.socketId());
    }
  }

  private memberRemoved(member: { id: string; info?: PresenceMember }): void {
    if (!member || member.id === undefined) {
      return;
    }
    const key = String(member.id);
    const left = this.presenceState()[key] ?? [];
    this.members.delete(key);
    this.trackedStates.delete(key);
    this.emitPresenceEvent('leave', { key, currentPresences: [], leftPresences: left });
    this.emitPresence('sync');
  }

  private emitPresence(event: 'sync'): void {
    this.emitPresenceEvent(event, this.presenceState());
  }

  private emitPresenceEvent(event: 'sync' | 'join' | 'leave', value: unknown): void {
    this.bindings.forEach((binding) => {
      if (binding.type === 'presence' && binding.filter.event === event) {
        binding.subscriber.next(value);
      }
    });
  }

  /** A refused subscription (403 of /api/broadcasting/auth): every observer errors, the channel leaves. */
  private fail(handle: Handle, data: unknown): void {
    const status = (data as { status?: number } | null)?.status ?? null;
    const error = new RealtimeError(`Subscription to [${handle.name}] refused.`, 'subscription_error', status);
    const bindings = [...this.bindings];
    this.bindings.clear();
    // Erroring unsubscribes the observers (teardown -> sync()); the status
    // is set last so it reads `channel_error`, not `closed`.
    bindings.forEach((binding) => binding.subscriber.error(error));
    this.sync();
    this.statusSubject.next('channel_error');
  }
}
