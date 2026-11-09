import { InjectionToken } from '@angular/core';
import { environment } from 'src/environments/environment';
import { RealtimeChannelNames } from './realtime-client.types';

const apiHost = (): string => environment.apiUrl.replace(/\/api\/?$/, '');
const apiBase = (): string => environment.apiUrl.replace(/\/+$/, '');

/** Base URL of packages/realtime (".../realtime/v1"): the broadcast relay. */
export const REALTIME_URL = new InjectionToken<string>('REALTIME_URL', {
  providedIn: 'root',
  factory: () => apiHost() + '/realtime/v1'
});

/** Channel authorization endpoint (Broadcast::routes, routes/api.php). */
export const BROADCAST_AUTH_URL = new InjectionToken<string>('BROADCAST_AUTH_URL', {
  providedIn: 'root',
  factory: () => apiBase() + '/broadcasting/auth'
});

/**
 * Pusher user authentication endpoint (Broadcast::userRoutes): binds the
 * socket to the account so the server can terminate its connections.
 * https://pusher.com/docs/channels/using_channels/user-authentication/
 */
export const BROADCAST_USER_AUTH_URL = new InjectionToken<string>('BROADCAST_USER_AUTH_URL', {
  providedIn: 'root',
  factory: () => apiBase() + '/broadcasting/user-auth'
});

/** Same values as config/realtime.php `channels` and `event`. */
export const REALTIME_CHANNEL_NAMES = new InjectionToken<RealtimeChannelNames>('REALTIME_CHANNEL_NAMES', {
  providedIn: 'root',
  factory: () => ({
    table: 'realtime.{table}',
    user: 'realtime.user.{id}',
    room: 'realtime.room.{room}',
    event: 'postgres_changes'
  })
});
