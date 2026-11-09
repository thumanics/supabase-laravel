/**
 * Types of the RealtimeClient, mirroring supabase-js `supabase.channel()`
 * (RealtimeChannel) on top of Soketi (Pusher protocol) and packages/realtime.
 *
 * Sources (Supabase):
 * - https://supabase.com/docs/reference/javascript/subscribe
 * - https://supabase.com/docs/reference/javascript/broadcastmessage
 * - https://supabase.com/docs/guides/realtime/postgres-changes
 * - https://supabase.com/docs/guides/realtime/presence
 *
 * Difference with supabase-js, on purpose: `on()` returns an Observable and
 * the subscription of that Observable joins the channel (no `subscribe()`
 * callback), which fits Angular (async pipe, takeUntilDestroyed).
 */

export type RealtimeChangeType = 'INSERT' | 'UPDATE' | 'DELETE';

/** `postgres_changes` filter: the table is required, the event defaults to `*`. */
export interface PostgresChangesFilter {
  event?: RealtimeChangeType | '*';
  schema?: string;
  table: string;
}

/**
 * Payload of a database change as packages/realtime broadcasts it
 * (packages/realtime/README.md, "Payload"): `old_record` never carries more
 * than the primary key in row visibility.
 */
export interface PostgresChangesPayload<T extends Record<string, unknown> = Record<string, unknown>> {
  type: RealtimeChangeType;
  schema: string;
  table: string;
  commit_timestamp: string;
  record: T | null;
  old_record: Partial<T> | null;
}

/** `broadcast` filter: the event name, or `*` for every event of the channel. */
export interface BroadcastFilter {
  event: string;
}

/**
 * A message between clients, relayed by POST /realtime/v1/broadcast
 * (`{payload, from}` on the room channel) or broadcast by the API on an
 * application channel (raw payload, `from` null).
 */
export interface BroadcastMessage<T = unknown> {
  event: string;
  payload: T;
  /** Id of the member who sent it through the relay; null for a server event. */
  from: number | string | null;
}

export type PresenceEvent = 'sync' | 'join' | 'leave';

export interface PresenceFilter {
  event: PresenceEvent;
}

/**
 * A member of a room: the information returned by the server at join
 * (`realtime.rooms.member`, `id` always) merged with the state they `track()`.
 */
export interface PresenceMember {
  id: number | string;
  [key: string]: unknown;
}

/** supabase-js `presenceState()`: members keyed by their id. */
export type PresenceState<T extends Record<string, unknown> = Record<string, unknown>> = Record<string, Array<PresenceMember & T>>;

export interface PresenceJoin<T extends Record<string, unknown> = Record<string, unknown>> {
  key: string;
  currentPresences: Array<PresenceMember & T>;
  newPresences: Array<PresenceMember & T>;
}

export interface PresenceLeave<T extends Record<string, unknown> = Record<string, unknown>> {
  key: string;
  currentPresences: Array<PresenceMember & T>;
  leftPresences: Array<PresenceMember & T>;
}

/**
 * What a channel name designates:
 * - `room` (default): a room of packages/realtime, `presence-realtime.room.{name}`
 *   (presence, messages between clients through the relay);
 * - `private`: an application private channel, `private-{name}` (`menus`,
 *   `global-backup-status`...), broadcast events of the API only.
 * `postgres_changes` listeners join the table channels whatever the kind.
 */
export type RealtimeChannelKind = 'room' | 'private';

export interface RealtimeChannelOptions {
  kind?: RealtimeChannelKind;
}

/**
 * supabase-js `REALTIME_SUBSCRIBE_STATES`, plus `waiting`: observers exist
 * but the session is not open yet (or the user signed out), the channel
 * joins as soon as the AuthClient reports a signed-in user.
 */
export type RealtimeChannelStatus = 'closed' | 'waiting' | 'subscribing' | 'subscribed' | 'channel_error';

/** pusher-js connection states (https://pusher.com/docs/channels/using_channels/connection/#connection-states). */
export type RealtimeConnectionState =
  | 'initialized'
  | 'connecting'
  | 'connected'
  | 'unavailable'
  | 'failed'
  | 'disconnected';

export type RealtimeErrorCode =
  | 'subscription_error'
  | 'not_supported'
  | 'not_joined'
  | 'network_error'
  | 'validation_failed'
  | 'forbidden'
  | 'unauthenticated'
  | 'server_error';

export class RealtimeError extends Error {
  override readonly name = 'RealtimeError';

  constructor(
    message: string,
    readonly code: RealtimeErrorCode,
    readonly status: number | null = null,
    readonly details: Record<string, string[]> | null = null
  ) {
    super(message);
  }
}

export interface RealtimeResult<T> {
  data: T | null;
  error: RealtimeError | null;
}

/** Argument of `channel.send()`, as in supabase-js. */
export interface BroadcastSend<T = unknown> {
  type: 'broadcast';
  event: string;
  payload?: T;
}

/** Channel name patterns and event name of packages/realtime (config/realtime.php). */
export interface RealtimeChannelNames {
  table: string;
  user: string;
  room: string;
  event: string;
}
