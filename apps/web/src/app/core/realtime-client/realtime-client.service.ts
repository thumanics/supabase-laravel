import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, NgZone, OnDestroy, inject, signal } from '@angular/core';
import { BehaviorSubject, Observable, firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client/auth-client.service';
import { AuthChangeEvent, AuthSession, AuthSubscription } from '../auth-client/auth-client.types';
import { EchoChannelLike, EchoChannelType, RealtimeChannel, RealtimeChannelHost } from './realtime-channel';
import { REALTIME_CHANNEL_NAMES, REALTIME_URL } from './realtime-client.config';
import {
  RealtimeChannelOptions,
  RealtimeConnectionState,
  RealtimeError,
  RealtimeErrorCode,
  RealtimeResult
} from './realtime-client.types';
import { REALTIME_ECHO, REALTIME_ENABLED } from './realtime-echo';

/** The pusher-js instance behind Laravel Echo, as far as the client drives it. */
interface PusherLike {
  connect(): void;
  disconnect(): void;
  user?: { signin_requested: boolean };
  connection: {
    state: string;
    socket_id?: string;
    bind(event: 'state_change', callback: (change: { previous: string; current: string }) => void): unknown;
    unbind(event: 'state_change', callback: (change: { previous: string; current: string }) => void): unknown;
  };
}

/**
 * Client Angular of packages/realtime, on the model of supabase-js
 * `supabase.channel()` / `removeChannel()` / `removeAllChannels()`
 * (https://supabase.com/docs/reference/javascript/subscribe), on top of the
 * ONE Laravel Echo connection of the application (shared with the legacy
 * WebsocketService, which keeps its channels: user.{id}, App.Models.User.{id},
 * presence-online-users).
 *
 * Lifecycle, bound to the AuthClient session:
 * - INITIAL_SESSION / SIGNED_IN with an open session (no pending second
 *   factor, account not blocked): the socket connects, the Pusher user
 *   sign-in binds it to the account (https://pusher.com/docs/channels/using_channels/user-authentication/,
 *   so the API can terminate the connections of a blocked account), and the
 *   channels somebody listens to join;
 * - SIGNED_OUT (or a session that closes): every channel leaves, the members
 *   are forgotten, the socket disconnects; the observers stay subscribed and
 *   the channels join again at the next sign-in, under the new user id;
 * - a dropped socket: pusher-js reconnects by itself and re-authorizes every
 *   channel (which records the row subscriptions again server side);
 *   `connectionState` exposes it.
 */
@Injectable({ providedIn: 'root' })
export class RealtimeClient implements OnDestroy, RealtimeChannelHost {
  private readonly echo = inject(REALTIME_ECHO);
  private readonly enabled = inject(REALTIME_ENABLED);
  private readonly auth = inject(AuthClient);
  private readonly http = inject(HttpClient);
  private readonly url = inject(REALTIME_URL).replace(/\/+$/, '');
  readonly names = inject(REALTIME_CHANNEL_NAMES);
  readonly zone = inject(NgZone);

  private readonly channels = new Map<string, RealtimeChannel>();
  private readonly handles = new Map<string, { channel: EchoChannelLike; count: number }>();
  private readonly currentUserId = signal<number | string | null>(null);
  private readonly connection = new BehaviorSubject<RealtimeConnectionState>('initialized');
  private readonly authSubscription: AuthSubscription;
  private readonly onStateChange = (change: { current: string }): void => {
    this.zone.run(() => this.connection.next(change.current as RealtimeConnectionState));
  };

  /** Id of the user whose channels are open, null while the session is closed. */
  readonly userId = this.currentUserId.asReadonly();
  /** pusher-js connection state (`connected`, `unavailable`...). */
  readonly connectionState$: Observable<RealtimeConnectionState> = this.connection.asObservable();

  constructor() {
    const pusher = this.pusher();
    if (pusher) {
      this.connection.next(pusher.connection.state as RealtimeConnectionState);
      pusher.connection.bind('state_change', this.onStateChange);
    }
    this.authSubscription = this.auth.onAuthStateChange((event, session) => this.onAuthChange(event, session)).data.subscription;
  }

  ngOnDestroy(): void {
    this.authSubscription.unsubscribe();
    this.pusher()?.connection.unbind('state_change', this.onStateChange);
    this.removeAllChannels();
    this.connection.complete();
  }

  // ---------------------------------------------------------------------
  // supabase-js surface
  // ---------------------------------------------------------------------

  /**
   * The channel of a topic (one instance per topic and kind, like
   * supabase-js). `room` (default): `presence-realtime.room.{topic}`;
   * `private`: an application channel `private-{topic}`.
   */
  channel(topic: string, options: RealtimeChannelOptions = {}): RealtimeChannel {
    const key = `${options.kind ?? 'room'}:${topic}`;
    let channel = this.channels.get(key);
    if (!channel) {
      channel = new RealtimeChannel(topic, options, this);
      this.channels.set(key, channel);
    }
    return channel;
  }

  getChannels(): RealtimeChannel[] {
    return [...this.channels.values()];
  }

  /** Leaves the channel and completes its observers. */
  removeChannel(channel: RealtimeChannel): void {
    this.channels.delete(`${channel.kind}:${channel.topic}`);
    channel.unsubscribe();
  }

  removeAllChannels(): void {
    this.getChannels().forEach((channel) => this.removeChannel(channel));
  }

  // ---------------------------------------------------------------------
  // RealtimeChannelHost (used by the channels)
  // ---------------------------------------------------------------------

  socketId(): string | null {
    return this.echo.socketId() ?? null;
  }

  /** One Echo channel per name, shared by the RealtimeChannels that need it, left when the last one releases it. */
  acquire(type: EchoChannelType, name: string): EchoChannelLike {
    const key = `${type}:${name}`;
    let handle = this.handles.get(key);
    if (!handle) {
      const channel = (type === 'presence' ? this.echo.join(name) : this.echo.private(name)) as unknown as EchoChannelLike;
      handle = { channel, count: 0 };
      this.handles.set(key, handle);
    }
    handle.count += 1;
    return handle.channel;
  }

  release(type: EchoChannelType, name: string): void {
    const key = `${type}:${name}`;
    const handle = this.handles.get(key);
    if (!handle) {
      return;
    }
    handle.count -= 1;
    if (handle.count <= 0) {
      this.handles.delete(key);
      this.echo.leave(name);
    }
  }

  /** POST /realtime/v1/broadcast {room, event, payload, socket_id} -> 202. */
  async relay(room: string, event: string, payload: Record<string, unknown>, socketId: string | null): Promise<RealtimeResult<'ok'>> {
    // Realtime is off (or this is the console): nobody is listening, nothing is sent.
    if (!this.enabled) {
      return { data: 'ok', error: null };
    }
    try {
      await firstValueFrom(this.http.post(`${this.url}/broadcast`, { room, event, payload, socket_id: socketId }));
      return { data: 'ok', error: null };
    } catch (err) {
      return { data: null, error: toRealtimeError(err) };
    }
  }

  // ---------------------------------------------------------------------
  // Session lifecycle
  // ---------------------------------------------------------------------

  private onAuthChange(event: AuthChangeEvent, session: AuthSession | null): void {
    const id = session?.user.id ?? session?.user.uuid ?? null;
    const open = event !== 'SIGNED_OUT' && session !== null && !session.mfaPending && !session.user.is_blocked && id !== null;

    if (!open) {
      this.close();
      return;
    }
    this.open(id as number | string);
  }

  private open(id: number | string): void {
    if (this.currentUserId() === id) {
      return;
    }
    if (this.currentUserId() !== null) {
      // Another account in the same tab: its channels first.
      this.close();
    }
    this.currentUserId.set(id);
    const pusher = this.pusher();
    if (pusher) {
      pusher.connect();
      try {
        this.echo.connector.signin();
      } catch (err) {
        console.warn('[RealtimeClient] Pusher user sign-in failed', err);
      }
    }
    this.channels.forEach((channel) => channel.resume());
  }

  private close(): void {
    if (this.currentUserId() !== null) {
      this.currentUserId.set(null);
      this.channels.forEach((channel) => channel.suspend());
    }
    const pusher = this.pusher();
    if (!pusher) {
      return;
    }
    // Otherwise pusher-js would sign in again at the next connection, with
    // a cookie that no longer opens a session (401 in the console).
    if (pusher.user) {
      pusher.user.signin_requested = false;
    }
    if (pusher.connection.state !== 'disconnected') {
      pusher.disconnect();
    }
  }

  private pusher(): PusherLike | null {
    return (this.echo.connector as { pusher?: PusherLike } | undefined)?.pusher ?? null;
  }
}

/** HTTP failure of the relay -> RealtimeError with a machine code and the field details. */
export function toRealtimeError(err: unknown): RealtimeError {
  if (err instanceof RealtimeError) {
    return err;
  }
  if (err instanceof HttpErrorResponse) {
    const body = (err.error ?? {}) as { message?: string; errors?: Record<string, string[]>; error?: { message?: string } };
    const message = body.message ?? body.error?.message ?? err.message;
    const code: RealtimeErrorCode =
      err.status === 0
        ? 'network_error'
        : err.status === 401
          ? 'unauthenticated'
          : err.status === 403
            ? 'forbidden'
            : err.status === 422
              ? 'validation_failed'
              : 'server_error';
    return new RealtimeError(message, code, err.status || null, body.errors ?? null);
  }
  return new RealtimeError(err instanceof Error ? err.message : 'Realtime request failed', 'server_error');
}
