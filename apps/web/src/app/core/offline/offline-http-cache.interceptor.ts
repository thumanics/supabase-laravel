import {
  HttpErrorResponse,
  HttpEvent,
  HttpHeaders,
  HttpInterceptorFn,
  HttpRequest,
  HttpResponse
} from '@angular/common/http';
import { inject } from '@angular/core';
import { Observable, catchError, from, of, switchMap, tap, throwError } from 'rxjs';
import { environment } from 'src/environments/environment';
import { AuthClient } from '../auth-client/auth-client.service';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { OFFLINE_ERROR_UNAVAILABLE, OFFLINE_ERROR_WRITE, OfflineCache } from './offline-cache.service';
import { CachedResponse } from './offline-store';

/** Header of an answer served from the local copy: the `fetched_at` of the copy (epoch ms). */
export const OFFLINE_COPY_HEADER = 'X-From-Offline-Copy';

/** An answer bigger than this is not kept (the copy is for lists and settings, not for dumps). */
export const OFFLINE_MAX_ENTRY_BYTES = 2 * 1024 * 1024;

/** One read endpoint the offline copy may keep. */
export interface OfflineHttpRule {
  readonly method: 'GET' | 'POST';
  /** Path relative to the API base (`environment.apiUrl`), no leading slash. Exact match. */
  readonly path: string;
  /** Why this one is safe and useful to keep. */
  readonly why: string;
}

/**
 * THE allow-list of the HTTP reads kept for offline use. Anything not listed
 * here is never stored: that includes everything under `/auth/` (it is not
 * under the API base at all), tokens, OTP, passwords, uploads and downloads,
 * chat, notifications, the users lists (an administrator would put every
 * account in the browser), sessions, and every write. Adding a line here is
 * the only way to widen the copy: say why in `why`.
 *
 * A `POST .../search` is an Orion read (the filters travel in the body); its
 * key includes a stable hash of that body.
 */
export const OFFLINE_HTTP_ALLOW_LIST: readonly OfflineHttpRule[] = [
  { method: 'GET', path: 'settings', why: 'Boot of the shell: site name, logo, theme (read by the settings resolver).' },
  { method: 'GET', path: 'user-menus', why: 'Boot of the shell: the sidebar and the menu guard read the menus of the user.' },
  { method: 'GET', path: 'modules-manifest', why: 'Boot of the shell: the runtime-module manifest (sidebar entries, /index/m/:slug).' },
  { method: 'GET', path: 'countries', why: 'Select options: country and phone dial-code fields of the forms (reference data).' },
  { method: 'GET', path: 'categories', why: 'Reference list: categories screen and category select options.' },
  { method: 'POST', path: 'categories/search', why: 'Orion search of the categories screen (a read).' },
  { method: 'GET', path: 'menus', why: 'Reference list: menu management screen.' },
  { method: 'POST', path: 'menus/search', why: 'Orion search of the menu management screen (a read).' },
  { method: 'GET', path: 'roles', why: 'Reference list: roles screen and role select options.' },
  { method: 'POST', path: 'roles/search', why: 'Orion search of the roles screen (a read).' },
  { method: 'GET', path: 'permissions', why: 'Reference list: permissions screen and permission select options.' },
  { method: 'POST', path: 'permissions/search', why: 'Orion search of the permissions screen (a read).' }
];

/** The rule of a request, or null when the request must never be kept. */
export function findOfflineRule(method: string, relativePath: string): OfflineHttpRule | null {
  const path = relativePath.replace(/^\/+|\/+$/g, '');
  return OFFLINE_HTTP_ALLOW_LIST.find((rule) => rule.method === method.toUpperCase() && rule.path === path) ?? null;
}

/** Where a URL is, relative to the API base; null for anything outside it (other hosts, `/auth/v1`, assets). */
export function apiRelativePath(url: string): { path: string; query: URLSearchParams } | null {
  try {
    const target = new URL(url, window.location.href);
    const base = new URL(environment.apiUrl, window.location.href);
    const basePath = base.pathname.replace(/\/+$/, '');
    if (target.origin !== base.origin || !(target.pathname === basePath || target.pathname.startsWith(basePath + '/'))) {
      return null;
    }
    return { path: target.pathname.slice(basePath.length).replace(/^\/+|\/+$/g, ''), query: target.searchParams };
  } catch {
    return null;
  }
}

/** JSON with the keys of every object sorted: the same content always gives the same text. */
export function canonicalJson(value: unknown): string {
  if (Array.isArray(value)) {
    return `[${value.map((item) => canonicalJson(item)).join(',')}]`;
  }
  if (value !== null && typeof value === 'object') {
    const record = value as Record<string, unknown>;
    return `{${Object.keys(record)
      .filter((name) => record[name] !== undefined)
      .sort()
      .map((name) => `${JSON.stringify(name)}:${canonicalJson(record[name])}`)
      .join(',')}}`;
  }
  return JSON.stringify(value) ?? 'null';
}

/** cyrb53: a small, stable, well spread 53-bit text hash (a key, not a secret). */
export function stableHash(text: string): string {
  let h1 = 0xdeadbeef;
  let h2 = 0x41c6ce57;
  for (let i = 0; i < text.length; i++) {
    const code = text.charCodeAt(i);
    h1 = Math.imul(h1 ^ code, 2654435761);
    h2 = Math.imul(h2 ^ code, 1597334677);
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(36);
}

/**
 * Key of an HTTP read: method + path + query (parameters sorted) + a stable
 * hash of the JSON body, so two searches with the same filters in another key
 * order share one entry and two different filters never do.
 */
export function httpKey(
  method: string,
  path: string,
  query: URLSearchParams,
  body: unknown
): string {
  const sorted = [...query.entries()].sort(([a, x], [b, y]) => (a === b ? x.localeCompare(y) : a.localeCompare(b)));
  const search = sorted.map(([name, value]) => `${encodeURIComponent(name)}=${encodeURIComponent(value)}`).join('&');
  const hash = body === null || body === undefined ? '' : stableHash(canonicalJson(body));
  return `${method.toUpperCase()} ${path}?${search}#${hash}`;
}

function offlineError(request: HttpRequest<unknown>, kind: 'write' | 'read', cache: OfflineCache, status = 0): HttpErrorResponse {
  return new HttpErrorResponse({
    status,
    statusText: 'Offline',
    url: request.url,
    error: {
      message: cache.offlineMessage(kind),
      code: kind === 'write' ? OFFLINE_ERROR_WRITE : OFFLINE_ERROR_UNAVAILABLE
    }
  });
}

function estimateBytes(body: unknown): number {
  try {
    return (JSON.stringify(body) ?? '').length * 2;
  } catch {
    return 0;
  }
}

/**
 * HTTP-level read cache of the legacy `HttpClient` screens (settings, menus,
 * manifest, reference lists): the same policy as the Data API copy.
 *
 * - allow-listed read, online: the network answers, the answer replaces the copy;
 * - allow-listed read, status 0 / 502 / 503 / 504 or the browser offline: the
 *   stored answer (same body, 200, header `X-From-Offline-Copy`), the original
 *   error when nothing is stored; any other error is the server's verdict and
 *   passes through;
 * - any other request never touches the copy; a write offline (or while the
 *   session is only a local snapshot) fails at once with the translated
 *   "online only" message, a read fails with "not available offline".
 *
 * Order in `httpInterceptors`: FIRST. Outside `connectivityInterceptor` (which
 * must see the real failure to mark the server unreachable), outside
 * `jwtInterceptor` (its CSRF priming call fails offline too: that failure must
 * end in the copy), outside `errorInterceptor` (network failures pass it
 * untouched; its redirects only concern real answers of the server).
 */
export const offlineHttpCacheInterceptor: HttpInterceptorFn = (request, next) => {
  const target = apiRelativePath(request.url);
  if (target === null) {
    return next(request);
  }
  const cache = inject(OfflineCache);
  const connectivity = inject(ConnectivityService);
  const auth = inject(AuthClient);

  // The sign-out must always be tried (and then clear the local state
  // whatever happens), and the session check must always reach the network.
  const alwaysTry = target.path === 'logout';
  const probeOnly = target.path === 'authenticate';
  const method = request.method.toUpperCase();
  const isRead = method === 'GET' || method === 'HEAD';
  const rule = request.responseType === 'json' ? findOfflineRule(method, target.path) : null;

  if (rule === null) {
    if (!isRead) {
      if (!alwaysTry && (connectivity.browserOffline() || auth.offlineSession())) {
        return throwError(() => offlineError(request, 'write', cache));
      }
      return next(request).pipe(
        catchError((error: unknown) =>
          throwError(() =>
            error instanceof HttpErrorResponse && isNetworkFailure(error.status)
              ? offlineError(request, 'write', cache, error.status)
              : error
          )
        )
      );
    }
    if (connectivity.browserOffline() || (!probeOnly && cache.skipNetwork())) {
      return throwError(() => offlineError(request, 'read', cache));
    }
    return next(request).pipe(
      catchError((error: unknown) =>
        throwError(() =>
          error instanceof HttpErrorResponse && isNetworkFailure(error.status)
            ? offlineError(request, 'read', cache, error.status)
            : error
        )
      )
    );
  }

  const key = httpKey(method, target.path, target.query, request.body);
  // Who this answer will belong to is decided NOW, before the request leaves:
  // a user switch while it is on its way must not store it under the new user.
  const owner = cache.captureOwner();

  const copyResponse = (found: { entry: CachedResponse }): HttpResponse<unknown> =>
    new HttpResponse<unknown>({
      body: found.entry.body,
      status: 200,
      statusText: 'OK',
      url: request.url,
      headers: new HttpHeaders({ [OFFLINE_COPY_HEADER]: String(found.entry.fetchedAt) })
    });

  const fromCopy = (original: unknown): Observable<HttpResponse<unknown>> =>
    from(cache.readHttp(key)).pipe(
      switchMap((found) =>
        found === null
          ? throwError(() => original ?? offlineError(request, 'read', cache))
          : of(copyResponse(found))
      )
    );

  if (connectivity.browserOffline()) {
    return fromCopy(null);
  }

  // The network first; a network failure falls back to the copy.
  const fromNetwork = (): Observable<HttpEvent<unknown>> =>
    next(request).pipe(
      tap((event) => {
        if (event instanceof HttpResponse && event.status >= 200 && event.status < 300 && event.body !== null) {
          if (event.headers.has(OFFLINE_COPY_HEADER)) {
            return;
          }
          const bytes = estimateBytes(event.body);
          if (bytes > OFFLINE_MAX_ENTRY_BYTES) {
            return;
          }
          const body = event.body;
          const entry: CachedResponse = {
            key,
            group: target.path.replace(/\/search$/, ''),
            fetchedAt: cache.timestamp(),
            rows: Array.isArray(body)
              ? body.length
              : Array.isArray((body as { data?: unknown } | null)?.data)
                ? (body as { data: unknown[] }).data.length
                : 1,
            bytes,
            body
          };
          cache.rememberHttp(entry, owner);
        }
      }),
      catchError((error: unknown) =>
        error instanceof HttpErrorResponse && isNetworkFailure(error.status) ? fromCopy(error) : throwError(() => error)
      )
    );

  // The server is known to be unreachable: answer from the copy at once
  // instead of making every read wait for its own failed attempt. Nothing
  // stored (or one call in 15 s, the probe): try the network after all.
  if (!probeOnly && cache.skipNetwork()) {
    return from(cache.readHttp(key)).pipe(
      switchMap((found) => (found === null ? fromNetwork() : of(copyResponse(found))))
    );
  }
  return fromNetwork();
};
