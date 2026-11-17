import { HttpClient, HttpErrorResponse, HttpResponse, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';
import { AuthClient } from '../auth-client/auth-client.service';
import { ConnectivityService } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import {
  OFFLINE_COPY_HEADER,
  OFFLINE_HTTP_ALLOW_LIST,
  canonicalJson,
  findOfflineRule,
  httpKey,
  offlineHttpCacheInterceptor
} from './offline-http-cache.interceptor';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';

const API = environment.apiUrl.replace(/\/+$/, '');
const ROOT = API.replace(/\/api$/, '');

describe('httpKey / allow-list helpers', () => {
  it('gives the same key to the same JSON body in another key order, and another key to another body', () => {
    const query = new URLSearchParams('page=1&limit=15');
    const a = httpKey('POST', 'roles/search', query, { search: { value: 'x' }, filters: [{ field: 'a', value: 1 }] });
    const b = httpKey('POST', 'roles/search', query, { filters: [{ value: 1, field: 'a' }], search: { value: 'x' } });
    const c = httpKey('POST', 'roles/search', query, { search: { value: 'y' }, filters: [{ field: 'a', value: 1 }] });
    expect(a).toBe(b);
    expect(a).not.toBe(c);
  });

  it('sorts the query parameters and tells methods and paths apart', () => {
    expect(httpKey('GET', 'roles', new URLSearchParams('b=2&a=1'), null)).toBe(
      httpKey('GET', 'roles', new URLSearchParams('a=1&b=2'), null)
    );
    expect(httpKey('GET', 'roles', new URLSearchParams(), null)).not.toBe(httpKey('GET', 'permissions', new URLSearchParams(), null));
    expect(httpKey('GET', 'roles', new URLSearchParams(), null)).not.toBe(httpKey('POST', 'roles', new URLSearchParams(), null));
  });

  it('canonicalJson ignores key order but not array order', () => {
    expect(canonicalJson({ b: 1, a: [1, 2] })).toBe(canonicalJson({ a: [1, 2], b: 1 }));
    expect(canonicalJson([1, 2])).not.toBe(canonicalJson([2, 1]));
  });

  it('every line of the allow-list says why, and none is a user, auth or chat endpoint', () => {
    for (const rule of OFFLINE_HTTP_ALLOW_LIST) {
      expect(rule.why.length).toBeGreaterThan(10);
      expect(rule.path).not.toMatch(/^(auth|users?|chat|notifications?|login|logout|verify|authenticate|sessions?|documents?|upload|files?)(\/|$)/);
    }
  });

  it('finds a rule by method and exact path only', () => {
    expect(findOfflineRule('GET', 'roles')).not.toBeNull();
    expect(findOfflineRule('GET', '/roles/')).not.toBeNull();
    expect(findOfflineRule('POST', 'roles/search')).not.toBeNull();
    expect(findOfflineRule('POST', 'roles')).toBeNull();
    expect(findOfflineRule('GET', 'roles/3')).toBeNull();
    expect(findOfflineRule('DELETE', 'roles/search')).toBeNull();
    expect(findOfflineRule('GET', 'users')).toBeNull();
  });
});

describe('offlineHttpCacheInterceptor', () => {
  let http: HttpClient;
  let mock: HttpTestingController;
  let store: OfflineStore;
  let cache: OfflineCache;
  let user: ReturnType<typeof signal<{ id: number | string } | null>>;
  let offlineSession: ReturnType<typeof signal<boolean>>;
  let browserOffline: ReturnType<typeof signal<boolean>>;
  /** The server was found unreachable by a request (the browser itself still says online). */
  let unreachable: ReturnType<typeof signal<boolean>>;
  let clock: number;

  const down = (url: string, method = 'GET') =>
    mock
      .expectOne((req) => req.url === url && req.method === method)
      .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

  const get = (url: string) => firstValueFrom(http.get(url, { observe: 'response' }));
  const fail = async (promise: Promise<unknown>): Promise<HttpErrorResponse> => {
    try {
      await promise;
    } catch (error) {
      return error as HttpErrorResponse;
    }
    throw new Error('expected a failure');
  };

  const online = async (url: string, body: object, method = 'GET', payload?: unknown) => {
    const request = firstValueFrom(
      method === 'GET' ? http.get(url, { observe: 'response' }) : http.post(url, (payload ?? {}) as object, { observe: 'response' })
    );
    mock.expectOne((req) => req.url === url && req.method === method).flush(body);
    await request;
    await cache.idle();
  };

  beforeEach(() => {
    user = signal<{ id: number | string } | null>({ id: 7 });
    offlineSession = signal(false);
    browserOffline = signal(false);
    unreachable = signal(false);
    clock = 1_000_000;
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([offlineHttpCacheInterceptor])),
        provideHttpClientTesting(),
        { provide: OFFLINE_DB_NAME, useValue: `http-cache-spec-${Math.random().toString(36).slice(2)}` },
        { provide: AuthClient, useValue: { user, offlineSession } },
        {
          provide: ConnectivityService,
          useValue: { browserOffline, offline: () => browserOffline() || unreachable() }
        },
        { provide: TranslateService, useValue: { instant: (key: string) => key } }
      ]
    });
    http = TestBed.inject(HttpClient);
    mock = TestBed.inject(HttpTestingController);
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    spyOn(cache as unknown as { now(): number }, 'now').and.callFake(() => clock);
  });

  afterEach(async () => {
    await cache.idle();
    await store.destroy();
  });

  it('serves the stored answer of an allow-listed read when the network fails, with the marker header', async () => {
    await online(`${API}/roles`, { data: [{ id: 1, name: 'admin' }] });

    const pending = get(`${API}/roles`);
    down(`${API}/roles`);
    const response = (await pending) as HttpResponse<{ data: unknown[] }>;

    expect(response.status).toBe(200);
    expect(response.body).toEqual({ data: [{ id: 1, name: 'admin' }] });
    expect(Number(response.headers.get(OFFLINE_COPY_HEADER))).toBeGreaterThan(0);
  });

  it('binds the copy to a NUMERIC user id (the API sends a number)', async () => {
    await online(`${API}/settings`, { site_name: 'App' });

    expect(await store.getMeta('owner')).toBe('7');
    expect((await store.listResponses()).length).toBe(1);

    const pending = get(`${API}/settings`);
    down(`${API}/settings`);
    expect(((await pending) as HttpResponse<{ site_name: string }>).body?.site_name).toBe('App');
  });

  it('serves the copy at once when the browser is offline, without a request', async () => {
    await online(`${API}/user-menus`, { data: [{ id: 1 }] });
    browserOffline.set(true);

    const response = await get(`${API}/user-menus`);

    expect(response.status).toBe(200);
    mock.expectNone(`${API}/user-menus`);
  });

  it('answers the original error when nothing is stored (network failure) and a clear one with no request when the browser is offline', async () => {
    const pending = fail(get(`${API}/countries`));
    down(`${API}/countries`);
    expect((await pending).status).toBe(0);

    browserOffline.set(true);
    const offline = await fail(get(`${API}/countries`));
    expect(offline.error.code).toBe('OFFLINE_UNAVAILABLE');
    expect(offline.error.message).toBe('offline.not_available');
  });

  it('lets a server verdict through and leaves the copy alone', async () => {
    await online(`${API}/roles`, { data: [1] });

    const pending = fail(get(`${API}/roles`));
    mock.expectOne(`${API}/roles`).flush({ message: 'Forbidden' }, { status: 403, statusText: 'Forbidden' });
    expect((await pending).status).toBe(403);

    const serverError = fail(get(`${API}/roles`));
    mock.expectOne(`${API}/roles`).flush({ message: 'boom' }, { status: 500, statusText: 'Server Error' });
    expect((await serverError).status).toBe(500);
    expect((await store.listResponses()).length).toBe(1);
  });

  it('serves a gateway failure (502 / 503 / 504) from the copy too', async () => {
    await online(`${API}/permissions`, { data: [1] });
    for (const status of [502, 503, 504]) {
      const pending = get(`${API}/permissions`);
      mock.expectOne(`${API}/permissions`).flush('gateway', { status, statusText: 'Gateway' });
      expect((await pending).status).toBe(200);
    }
  });

  it('keeps an Orion POST search: same filters in another key order hit, other filters miss', async () => {
    const url = `${API}/roles/search?page=1&limit=15`;
    await online(url, { data: [{ id: 1 }] }, 'POST', { search: { value: '' }, filters: [{ field: 'a', operator: '=', value: 1 }] });
    expect((await store.listResponses())[0].group).toBe('roles');

    const same = firstValueFrom(
      http.post(`${API}/roles/search?limit=15&page=1`, { filters: [{ value: 1, operator: '=', field: 'a' }], search: { value: '' } }, { observe: 'response' })
    );
    mock.expectOne((req) => req.method === 'POST').error(new ProgressEvent('error'), { status: 0, statusText: 'x' });
    expect(((await same) as HttpResponse<{ data: unknown[] }>).body?.data).toEqual([{ id: 1 }]);

    const other = fail(
      firstValueFrom(http.post(url, { search: { value: 'zzz' }, filters: [] }, { observe: 'response' }))
    );
    mock.expectOne((req) => req.method === 'POST').error(new ProgressEvent('error'), { status: 0, statusText: 'x' });
    expect((await other).status).toBe(0);
  });

  it('never keeps what is not on the allow-list: auth, tokens, OTP, users, chat, notifications, uploads, session', async () => {
    const reads = [
      `${ROOT}/auth/v1/user`,
      `${API}/authenticate`,
      `${API}/users`,
      `${API}/notifications`,
      `${API}/chat/channels`,
      `${API}/documents`,
      `${API}/roles/count`,
      `${API}/roles/3`,
      `${API}/csrf-cookie`
    ];
    for (const url of reads) {
      await online(url, { data: [{ secret: 'x' }] });
    }
    const writes = [
      `${API}/login`,
      `${API}/verify-otp`,
      `${API}/send-otp`,
      `${API}/reset-password`,
      `${API}/users/search`,
      `${API}/documents`,
      `${API}/roles`,
      `${ROOT}/auth/v1/token`
    ];
    for (const url of writes) {
      await online(url, { data: [{ secret: 'x' }] }, 'POST', { password: 'p' });
    }

    expect(await store.listResponses()).toEqual([]);
    expect(await store.getMeta('owner')).toBeUndefined();
  });

  it('does not keep anything without a known session', async () => {
    user.set(null);
    await online(`${API}/roles`, { data: [1] });
    expect(await store.listResponses()).toEqual([]);
  });

  it('does not serve the copy of one account to another', async () => {
    await online(`${API}/roles`, { data: [1] });
    user.set({ id: 8 });

    const pending = fail(get(`${API}/roles`));
    down(`${API}/roles`);
    expect((await pending).status).toBe(0);
  });

  it('a write that is not on the list fails at once offline with the translated message, and never reaches the network', async () => {
    browserOffline.set(true);
    const error = await fail(firstValueFrom(http.post(`${API}/documents`, {})));

    expect(error.error.code).toBe('OFFLINE_WRITE');
    expect(error.error.message).toBe('offline.online_only');
    mock.expectNone(`${API}/documents`);
  });

  it('a write is refused too while the session is only a local snapshot, even if the network answers', async () => {
    offlineSession.set(true);
    const error = await fail(firstValueFrom(http.put(`${API}/roles/1`, {})));

    expect(error.error.code).toBe('OFFLINE_WRITE');
    mock.expectNone(`${API}/roles/1`);
  });

  it('a write that meets a network failure gets the translated message', async () => {
    const pending = fail(firstValueFrom(http.post(`${API}/documents`, {})));
    down(`${API}/documents`, 'POST');
    expect((await pending).error.message).toBe('offline.online_only');
  });

  it('a read that is not on the list says it is not available offline', async () => {
    const pending = fail(get(`${API}/users`));
    down(`${API}/users`);
    const error = await pending;

    expect(error.error.code).toBe('OFFLINE_UNAVAILABLE');
    expect(error.error.message).toBe('offline.not_available');
  });

  it('leaves the requests outside the API alone', async () => {
    const pending = fail(get('https://cdn.example.com/font.json'));
    mock.expectOne('https://cdn.example.com/font.json').error(new ProgressEvent('error'), { status: 0, statusText: 'x' });
    const error = await pending;
    expect(error.error instanceof ProgressEvent).toBeTrue();
  });

  it('never stores an answer that arrives after another user signed in (A started it, B is signed in)', async () => {
    const pending = get(`${API}/roles`);
    user.set({ id: 8 });
    mock.expectOne(`${API}/roles`).flush({ data: [{ id: 1, owner: 'A' }] });
    await pending;
    await cache.idle();

    expect(await store.listResponses()).toEqual([]);
    expect(await store.getMeta('owner')).toBeUndefined();
  });

  it('never stores an answer that arrives after the copy was cleared (sign-out)', async () => {
    const pending = get(`${API}/roles`);
    await cache.clear();
    mock.expectOne(`${API}/roles`).flush({ data: [1] });
    await pending;
    await cache.idle();

    expect(await store.listResponses()).toEqual([]);
  });

  describe('server known to be unreachable', () => {
    it('answers the allow-listed reads from the copy at once, without trying the network', async () => {
      await online(`${API}/user-menus`, { data: [{ id: 1 }] });
      unreachable.set(true);
      clock += 60_000;
      // The first call after the failure is the probe (it goes to the network)...
      const probe = get(`${API}/user-menus`);
      down(`${API}/user-menus`);
      expect((await probe).status).toBe(200);

      // ...the following ones do not.
      for (let i = 0; i < 4; i++) {
        expect((await get(`${API}/user-menus`)).status).toBe(200);
      }
      mock.expectNone(`${API}/user-menus`);
    });

    it('lets one request through every 15 s so the return of the server is noticed', async () => {
      await online(`${API}/roles`, { data: [1] });
      unreachable.set(true);
      clock += 60_000;
      const first = get(`${API}/roles`);
      down(`${API}/roles`);
      await first;
      await get(`${API}/roles`);
      mock.expectNone(`${API}/roles`);

      clock += 15_000;
      const probe = get(`${API}/roles`);
      mock.expectOne(`${API}/roles`).flush({ data: [2] });
      expect(((await probe) as HttpResponse<{ data: number[] }>).body?.data).toEqual([2]);
    });

    it('tries the network when nothing is stored, and fails reads that are not allow-listed at once', async () => {
      unreachable.set(true);
      clock += 60_000;
      const first = fail(get(`${API}/users`));
      down(`${API}/users`);
      await first;

      const stored = fail(get(`${API}/countries`));
      // The copy is looked up first (IndexedDB), then the network is tried.
      await new Promise((resolve) => setTimeout(resolve, 100));
      mock.expectOne(`${API}/countries`).error(new ProgressEvent('error'), { status: 0, statusText: 'x' });
      await stored;

      const immediate = await fail(get(`${API}/users`));
      expect(immediate.error.code).toBe('OFFLINE_UNAVAILABLE');
      mock.expectNone(`${API}/users`);
    });

    it('the session check always reaches the network', async () => {
      unreachable.set(true);
      clock += 60_000;
      // The probe slot is taken by another read...
      const other = fail(get(`${API}/users`));
      down(`${API}/users`);
      await other;
      // ...and the session check still goes out.
      const check = fail(get(`${API}/authenticate`));
      down(`${API}/authenticate`);
      expect((await check).status).toBe(0);
    });
  });

  it('lets the sign-out request through while offline (it fails on the network, the caller clears the local state)', async () => {
    offlineSession.set(true);
    const pending = fail(firstValueFrom(http.post(`${API}/logout`, {})));
    down(`${API}/logout`, 'POST');
    expect((await pending).error.code).toBe('OFFLINE_WRITE');
  });

  it('is cleared by the "clear the local copy" button (and with it, the synchronisation lines)', async () => {
    await online(`${API}/roles`, { data: [1, 2] });
    expect((await cache.summary()).map((line) => line.table)).toEqual(['api/roles']);

    await cache.clear();

    expect(await store.listResponses()).toEqual([]);
    expect(await cache.summary()).toEqual([]);
  });

  it('is cleared on sign-out, and a different user signing in drops it', async () => {
    await online(`${API}/roles`, { data: [1] });
    await cache.bindUser('8');
    expect(await store.listResponses()).toEqual([]);

    user.set({ id: 8 });
    await online(`${API}/roles`, { data: [1] });
    await cache.onSignedOut();
    expect(await store.listResponses()).toEqual([]);
  });
});
