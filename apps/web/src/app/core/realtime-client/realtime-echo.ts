import { HttpClient } from '@angular/common/http';
import { InjectionToken, inject } from '@angular/core';
import Echo, { EchoOptions } from 'laravel-echo';
import { environment } from 'src/environments/environment';
import { PLATFORM_CONSOLE } from '../platform-console';
import { PhoenixEcho } from './phoenix-echo';
import { BROADCAST_AUTH_URL, BROADCAST_USER_AUTH_URL } from './realtime-client.config';
import { SilentEcho } from './silent-echo';

/**
 * The deployment switch: the container variable `APP_REALTIME=off` (written
 * to `/env.js` as `realtime: "off"`, read by `environment.prod.ts`) says no
 * realtime server exists. Anything else, and `ng serve`, leaves realtime on.
 */
export function realtimeSwitchedOff(): boolean {
  return (environment as { realtime?: string }).realtime === 'off';
}

/**
 * May this page open a realtime connection? No when the deployment switched
 * realtime off, and no on the console of the platform (its host has no
 * project API to authorize a channel). `REALTIME_ECHO` is then a silent
 * stand-in: nothing connects, nothing throws, no observable emits.
 */
export const REALTIME_ENABLED = new InjectionToken<boolean>('REALTIME_ENABLED', {
  providedIn: 'root',
  factory: () => !inject(PLATFORM_CONSOLE) && !realtimeSwitchedOff()
});

/**
 * The ONE Laravel Echo (pusher-js) connection of the application, shared by
 * the RealtimeClient and the legacy WebsocketService: one socket, one
 * channel authorization, one Pusher user sign-in. Tests provide a fake.
 */
export const REALTIME_ECHO = new InjectionToken<Echo<'pusher'>>('REALTIME_ECHO', {
  providedIn: 'root',
  factory: () => {
    // Decided before anything is built: pusher-js connects as soon as it is
    // constructed, and "off" wins over the driver chosen in localStorage.
    if (!inject(REALTIME_ENABLED)) {
      return new SilentEcho() as unknown as Echo<'pusher'>;
    }
    const http = inject(HttpClient);
    const authUrl = inject(BROADCAST_AUTH_URL);
    const userAuthUrl = inject(BROADCAST_USER_AUTH_URL);
    // The Supabase Realtime (Phoenix) server instead of a Pusher one: the
    // adapter exposes the same surface, so nothing else changes.
    return realtimeDriver() === 'phoenix'
      ? (new PhoenixEcho(http, authUrl.replace(/\/auth$/, '/phoenix')) as unknown as Echo<'pusher'>)
      : createEcho(http, authUrl, userAuthUrl);
  }
});

/**
 * `environment.realtime_driver` ('pusher' by default, or 'phoenix'; in the
 * image it comes from the container variable `APP_REALTIME_DRIVER`). A value
 * kept in localStorage under `realtime_driver` wins, to try the other server
 * on one browser without a build.
 */
export function realtimeDriver(): 'pusher' | 'phoenix' {
  let chosen: string | null = null;
  try {
    chosen = localStorage.getItem('realtime_driver');
  } catch {
    chosen = null;
  }
  const driver = chosen ?? (environment as { realtime_driver?: string }).realtime_driver ?? 'pusher';
  return driver === 'phoenix' ? 'phoenix' : 'pusher';
}

/**
 * pusher-js builds `ws://{wsHost}:{wsPort}`: a host that already carries the
 * port ("192.168.1.13:6001") gives an invalid URL and the connection stays
 * "unavailable". Both forms are accepted.
 */
export function splitHost(raw: string): { host: string; port?: number } {
  const match = /^(?:wss?:\/\/)?([^/:]+)(?::(\d+))?\/?$/.exec((raw || '').trim());
  if (!match) {
    return { host: raw };
  }
  return { host: match[1], port: match[2] ? Number(match[2]) : undefined };
}

/**
 * Both authorizations go through the app HttpClient, so the interceptors add
 * the session cookie, the X-XSRF-TOKEN header and the language
 * (JwtInterceptor). Channel authorization: /api/broadcasting/auth; user
 * authentication (pusher `signin()`): /api/broadcasting/user-auth, same gates.
 */
export function createEcho(http: HttpClient, authUrl: string, userAuthUrl: string): Echo<'pusher'> {
  const { host, port } = splitHost(environment.pusher_host);

  // pusher-js `channelAuthorization` / `userAuthentication` with a
  // customHandler; Echo only types the `endpoint`/`headers` form, hence the cast.
  // `headers: {}` stays: laravel-echo writes
  // options.userAuthentication.headers['X-CSRF-TOKEN'] (and the channel one)
  // as soon as the page carries a csrf meta, a TypeError without the object.
  const options = {
    // pusher-js comes from the <script> of index.html (window.Pusher), as before.
    broadcaster: 'pusher',
    key: environment.pusher_app_key,
    wsHost: host,
    wsPort: port ?? (environment.production ? environment.pusher_port_prod : environment.pusher_port_dev),
    // Used when the page is served over https (pusher-js switches to wss).
    wssPort: port ?? environment.pusher_port_prod,
    forceTLS: environment.pusher_force_tls,
    disableStats: true,
    enabledTransports: environment.pusher_force_tls ? ['wss'] : ['ws', 'wss'],
    cluster: environment.cluster,
    channelAuthorization: {
      transport: 'ajax',
      endpoint: authUrl,
      headers: {},
      customHandler: (
        { socketId, channelName }: { socketId: string; channelName: string },
        callback: (error: Error | null, data: { auth: string; channel_data?: string } | null) => void
      ) => {
        http.post(authUrl, { socket_id: socketId, channel_name: channelName }, { withCredentials: true }).subscribe({
          next: (data) => callback(null, data as { auth: string; channel_data?: string }),
          error: (err: unknown) => callback(toError(err), null)
        });
      }
    },
    userAuthentication: {
      transport: 'ajax',
      endpoint: userAuthUrl,
      headers: {},
      customHandler: (
        { socketId }: { socketId: string },
        callback: (error: Error | null, data: { auth: string; user_data: string } | null) => void
      ) => {
        http.post(userAuthUrl, { socket_id: socketId }, { withCredentials: true }).subscribe({
          next: (data) => callback(null, data as { auth: string; user_data: string }),
          error: (err: unknown) => callback(toError(err), null)
        });
      }
    }
  };

  return new Echo<'pusher'>(options as unknown as EchoOptions<'pusher'>);
}

function toError(err: unknown): Error {
  if (err instanceof Error) {
    return err;
  }
  const status = (err as { status?: number } | null)?.status;
  return new Error(status ? `Authorization refused (${status})` : 'Authorization failed');
}
