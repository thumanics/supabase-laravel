import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { Observable, firstValueFrom, of } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RestRequest, RestResponse } from '../data-client/rest-types';
import { ConnectivityService } from './connectivity.service';
import {
  OFFLINE_ERROR_UNAVAILABLE,
  OFFLINE_ERROR_WRITE,
  OFFLINE_MAX_AGE_MS,
  OfflineCache
} from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore, queryKey } from './offline-store';

const DAY = 24 * 60 * 60 * 1000;

describe('OfflineCache', () => {
  let cache: OfflineCache;
  let store: OfflineStore;
  let connectivity: ConnectivityService;
  let user: ReturnType<typeof signal<{ id: string } | null>>;
  let now: jasmine.Spy;
  let calls: number;

  const T0 = 1_760_000_000_000;
  const read = (table = 'countries', query = 'select=*'): RestRequest => ({
    method: 'GET',
    table,
    query,
    headers: {}
  });
  const rows = [{ id: 1 }, { id: 2 }];

  /** A network that answers `response` and counts its calls. */
  const network =
    (response: RestResponse<unknown>): (() => Observable<RestResponse<unknown>>) =>
    () => {
      calls++;
      return of(response);
    };
  const ok: RestResponse<unknown> = { data: rows, error: null, count: 2, status: 200 };
  const down: RestResponse<unknown> = {
    data: null,
    error: { code: 'PT0', message: 'Http failure response', details: null, hint: null },
    count: null,
    status: 0
  };

  const run = (request: RestRequest, response: RestResponse<unknown>) =>
    firstValueFrom(cache.execute(request, network(response)));

  beforeEach(() => {
    calls = 0;
    user = signal<{ id: string } | null>({ id: 'user-a' });
    TestBed.configureTestingModule({
      providers: [
        { provide: OFFLINE_DB_NAME, useValue: `offline-cache-spec-${Math.random().toString(36).slice(2)}` },
        { provide: AuthClient, useValue: { user } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } }
      ]
    });
    now = spyOn(Date, 'now').and.returnValue(T0);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    connectivity = TestBed.inject(ConnectivityService);
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    await store.destroy();
  });

  const goOffline = () => window.dispatchEvent(new Event('offline'));

  describe('online', () => {
    it('answers from the network and records the answer with its fetched_at', async () => {
      const response = await run(read(), ok);
      await cache.idle();

      expect(response).toEqual(ok);
      expect(calls).toBe(1);
      const saved = await store.getQuery(queryKey('countries', 'select=*', {}));
      expect(saved?.fetchedAt).toBe(T0);
      expect(saved?.rows).toBe(2);
      expect(saved?.count).toBe(2);
      expect(saved?.data).toEqual(rows);
      expect(cache.lastFetchAt()).toBe(T0);
    });

    it('replaces the copy of a query with the newest answer', async () => {
      await run(read(), ok);
      now.and.returnValue(T0 + 1000);
      await run(read(), { ...ok, data: [{ id: 9 }] });
      await cache.idle();

      const saved = await store.getQuery(queryKey('countries', 'select=*', {}));
      expect(saved?.data).toEqual([{ id: 9 }]);
      expect(saved?.fetchedAt).toBe(T0 + 1000);
    });

    it('falls back to the copy when the network fails', async () => {
      await run(read(), ok);
      const response = await run(read(), down);

      expect(response.error).toBeNull();
      expect(response.data).toEqual(rows);
      expect(response.fromCache).toEqual({ fetchedAt: T0, stale: false });
    });

    it('keeps a copy for a user whose id is a number, as the API sends it', async () => {
      user.set({ id: 152 } as unknown as { id: string });
      await cache.bindUser('152');

      await run(read(), ok);
      const response = await run(read(), down);

      expect(response.error).toBeNull();
      expect(response.data).toEqual(rows);
    });

    it('lets an answer of the server through, never the copy (a 403 is a verdict)', async () => {
      await run(read(), ok);
      const forbidden: RestResponse<unknown> = {
        data: null,
        error: { code: '42501', message: 'denied', details: null, hint: null },
        count: null,
        status: 403
      };
      const response = await run(read(), forbidden);

      expect(response).toEqual(forbidden);
      expect(response.fromCache).toBeUndefined();
    });

    it('does not record an error answer', async () => {
      await run(read(), down);
      await cache.idle();
      expect(await store.listQueries()).toEqual([]);
    });

    it('does not record anything without a known session', async () => {
      user.set(null);
      await run(read(), ok);
      await cache.idle();
      expect(await store.listQueries()).toEqual([]);
    });

    it('does not cache a table outside the list', async () => {
      await run(read('users'), ok);
      await cache.idle();
      expect(await store.listQueries()).toEqual([]);
    });
  });

  describe('offline', () => {
    it('serves the copy without calling the network', async () => {
      await run(read(), ok);
      goOffline();
      calls = 0;

      const response = await run(read(), down);
      expect(calls).toBe(0);
      expect(response.data).toEqual(rows);
      expect(response.count).toBe(2);
      expect(response.fromCache?.fetchedAt).toBe(T0);
    });

    it('gives a clear error when nothing is cached for the query', async () => {
      await run(read(), ok);
      goOffline();

      const response = await run(read('countries', 'select=name'), down);
      expect(response.data).toBeNull();
      expect(response.error?.code).toBe(OFFLINE_ERROR_UNAVAILABLE);
      expect(response.error?.message).toBe('offline.not_available');
    });

    it('gives the same clear error for a table that is not cached at all', async () => {
      goOffline();
      const response = await run(read('users'), down);
      expect(response.error?.code).toBe(OFFLINE_ERROR_UNAVAILABLE);
    });

    it('fails a write at once, without sending it', async () => {
      goOffline();
      const response = await run({ method: 'POST', table: 'categories', query: '', headers: {}, body: {} }, ok);

      expect(calls).toBe(0);
      expect(response.error?.code).toBe(OFFLINE_ERROR_WRITE);
      expect(response.error?.message).toBe('offline.online_only');
    });

    it('turns the raw network error of a write into the same message', async () => {
      const response = await run({ method: 'PATCH', table: 'categories', query: 'id=eq.1', headers: {} }, down);
      expect(response.error?.code).toBe(OFFLINE_ERROR_WRITE);
      expect(response.error?.message).toBe('offline.online_only');
    });

    it('lets a write through while online', async () => {
      const response = await run({ method: 'POST', table: 'categories', query: '', headers: {}, body: {} }, ok);
      expect(response).toEqual(ok);
      expect(calls).toBe(1);
    });

    it('reads the copy back when the server is reported unreachable by a request failure', async () => {
      await run(read(), ok);
      connectivity.reportFailure();
      // The browser still claims to be online: the network is tried, fails, the copy answers.
      const response = await run(read(), down);
      expect(calls).toBe(2);
      expect(response.fromCache).toBeDefined();
    });
  });

  describe('staleness', () => {
    it('marks an answer older than 7 days as stale', async () => {
      await run(read(), ok);
      now.and.returnValue(T0 + 7 * DAY + 1);
      goOffline();

      const response = await run(read(), down);
      expect(response.fromCache?.stale).toBeTrue();
      expect(cache.stale()).toBeTrue();
    });

    it('does not mark an answer of exactly 7 days', async () => {
      await run(read(), ok);
      now.and.returnValue(T0 + OFFLINE_MAX_AGE_MS);
      goOffline();

      const response = await run(read(), down);
      expect(response.fromCache?.stale).toBeFalse();
      expect(cache.stale()).toBeFalse();
    });

    it('is not stale while online, even with an old copy', async () => {
      await run(read(), ok);
      now.and.returnValue(T0 + 30 * DAY);
      expect(cache.stale()).toBeFalse();
    });
  });

  describe('owner of the copy', () => {
    it('drops the copy on sign-out', async () => {
      await cache.bindUser('user-a');
      await run(read(), ok);
      await cache.idle();

      await cache.onSignedOut();
      expect(await store.listQueries()).toEqual([]);
      expect(await store.getMeta('owner')).toBeUndefined();
      expect(cache.lastFetchAt()).toBeNull();

      user.set({ id: 'user-a' });
      goOffline();
      expect((await run(read(), down)).error?.code).toBe(OFFLINE_ERROR_UNAVAILABLE);
    });

    it('drops the copy when another user signs in on the same browser', async () => {
      await cache.bindUser('user-a');
      await run(read(), ok);
      await cache.idle();

      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');

      expect(await store.listQueries()).toEqual([]);
      expect(await store.getMeta('owner')).toBe('user-b');
    });

    it('keeps the copy when the same user signs in again', async () => {
      await cache.bindUser('user-a');
      await run(read(), ok);
      await cache.idle();

      await cache.bindUser('user-a');
      expect((await store.listQueries()).length).toBe(1);
      expect(cache.lastFetchAt()).toBe(T0);
    });

    it('never serves the copy of someone else, even before the sign-in event arrived', async () => {
      await cache.bindUser('user-a');
      await run(read(), ok);
      await cache.idle();

      user.set({ id: 'user-b' });
      goOffline();
      const response = await run(read(), down);
      expect(response.data).toBeNull();
      expect(response.error?.code).toBe(OFFLINE_ERROR_UNAVAILABLE);
    });

    it('drops an answer that arrives after the sign-out', async () => {
      await cache.bindUser('user-a');
      const pending = run(read(), ok);
      const cleared = cache.onSignedOut();
      user.set(null);
      await pending;
      await cleared;
      await cache.idle();

      expect(await store.listQueries()).toEqual([]);
    });
  });

  describe('summary', () => {
    it('lists the cached tables with rows, fetch date and size', async () => {
      await cache.bindUser('user-a');
      await run(read('countries', 'a=1'), ok);
      await run(read('countries', 'a=2'), { ...ok, data: [{ id: 1 }] });
      await run(read('menus'), ok);
      await cache.idle();

      const summary = await cache.summary();
      expect(summary.map((line) => line.table)).toEqual(['countries', 'menus']);
      const countries = summary[0];
      expect(countries.queries).toBe(2);
      expect(countries.rows).toBe(2);
      expect(countries.fetchedAt).toBe(T0);
      expect(countries.bytes).toBeGreaterThan(0);
    });

    it('is empty without a session', async () => {
      await run(read(), ok);
      user.set(null);
      expect(await cache.summary()).toEqual([]);
    });
  });
});
