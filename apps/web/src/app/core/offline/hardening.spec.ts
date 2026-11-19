import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom, of } from 'rxjs';
import { AuthClient } from '../auth-client/auth-client.service';
import { AuthSession, AuthUser } from '../auth-client/auth-client.types';
import { DATA_API_URL, DataClient } from '../data-client/data-client.service';
import { RestRequest, RestResponse } from '../data-client/rest-types';
import { AccountStateService } from './account-state.service';
import { OfflineCache } from './offline-cache.service';
import { LOCAL_STORAGE_ALLOW_LIST, PERSONAL_STORAGE_KEYS } from './local-state';
import { KEPT_WITH_COPY, OFFLINE_DB_NAME, OFFLINE_STORES, OfflineStore } from './offline-store';
import { OUTBOX_MAX_ENTRIES, OUTBOX_STALE_MS } from './outbox-model';
import { OFFLINE_ERROR_OUTBOX_FULL, OFFLINE_ERROR_STORAGE_FULL, OutboxService } from './outbox.service';
import { ServerClock } from './server-clock.service';
import { SessionSnapshotService } from './session-snapshot.service';
import { StorageBudgetService, isQuotaError } from './storage-budget.service';
import { parseSyncState } from './sync-state';

const base = 'http://api.test/rest/v1';
const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const DAY = 24 * 3600 * 1000;
const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

const providers = (user: ReturnType<typeof signal<{ id: string } | null>>, extra: unknown[] = []) => [
  provideHttpClient(withXhr()),
  provideHttpClientTesting(),
  { provide: DATA_API_URL, useValue: base },
  { provide: AuthClient, useValue: { user, notifySignedOut: jasmine.createSpy('notifySignedOut') } },
  { provide: TranslateService, useValue: { instant: (key: string, params?: Record<string, unknown>) => `${key}${params ? JSON.stringify(params) : ''}` } },
  { provide: Router, useValue: { url: '/', navigate: () => Promise.resolve(true) } },
  { provide: MatSnackBar, useValue: { open: jasmine.createSpy('open') } },
  { provide: OFFLINE_DB_NAME, useValue: `hardening-${Math.random().toString(36).slice(2)}` },
  ...(extra as never[])
];

describe('the trusted clock (a wrong device clock extends no window)', () => {
  let clock: ServerClock;
  let store: OfflineStore;
  let nowSpy: jasmine.Spy;
  const realNow = Date.now.bind(Date);
  /** What the device believes it is, moved by the tests. */
  let device: number;

  beforeEach(() => {
    device = realNow();
    nowSpy = spyOn(Date, 'now').and.callFake(() => device);
    TestBed.configureTestingModule({ providers: providers(signal({ id: 'user-a' })) });
    clock = TestBed.inject(ServerClock);
    store = TestBed.inject(OfflineStore);
  });

  afterEach(async () => {
    nowSpy.and.callFake(realNow);
    await store.destroy();
  });

  it('follows the server once it has spoken, with a monotonic timer, whatever the device clock does', () => {
    const server = realNow() + 3 * DAY;
    clock.observe(new Date(server).toISOString());
    expect(Math.abs(clock.now() - server)).toBeLessThan(1000);

    // The person sets the clock back a year: nothing moves.
    device -= 365 * DAY;
    expect(Math.abs(clock.now() - server)).toBeLessThan(1000);
    expect(clock.skew()).toBeLessThan(-300 * DAY);
  });

  it('ignores an answer without a usable time', () => {
    const before = clock.now();
    clock.observe(undefined);
    clock.observe('not a date');
    expect(clock.skew()).toBeNull();
    expect(Math.abs(clock.now() - before)).toBeLessThan(1000);
  });

  it('is read back after a reload; a device clock set back while the page was closed gives no time back', async () => {
    const server = realNow() + DAY;
    clock.observe(new Date(server).toISOString());
    await tick();
    await tick();

    // Closed, and the clock moved: forward by an hour, then back by a year.
    for (const [shift, expected] of [
      [3600 * 1000, 3600 * 1000],
      [-365 * DAY, 0]
    ] as const) {
      const fresh = TestBed.runInInjectionContext(() => new ServerClock());
      const saved = device;
      device = saved + shift;
      await fresh.ready();
      expect(Math.abs(fresh.now() - (server + expected))).withContext(`shift ${shift}`).toBeLessThan(2000);
      device = saved;
    }
  });

  it('measures the 7 days of the session snapshot with it: set back, an expired snapshot stays expired', async () => {
    const snapshots = TestBed.inject(SessionSnapshotService);
    const session = { user: { id: 'user-a', email: 'a@x.test' }, aal: 'aal1', nextLevel: 'aal1', mfaPending: false, otpId: null, checkedAt: 0 } as unknown as AuthSession;
    clock.observe(new Date(device).toISOString());
    await snapshots.save(session);
    expect(await snapshots.load()).not.toBeNull();

    // Eight days later by the server's account; the device's clock says it is still the day it was saved.
    clock.observe(new Date(realNow() + 8 * DAY).toISOString());
    device = realNow() - 30 * DAY;
    expect(await snapshots.load()).toBeNull();
    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('measures the life of a reserved id with it', async () => {
    const cache = TestBed.inject(OfflineCache);
    const expires = realNow() + 60 * DAY;
    await cache.bindUser('user-a');
    await store.poolAdd('user-a', 'categories', [1, 2], expires);
    expect(await store.poolLevels('user-a', cache.timestamp())).toEqual({ categories: 2 });

    // The server says the block is over, whatever the device believes.
    clock.observe(new Date(expires + 1000).toISOString());
    device = realNow() - DAY;
    expect(await store.poolLevels('user-a', cache.timestamp())).toEqual({});
  });
});

describe('a queued change older than the ledger retention', () => {
  let outbox: OutboxService;
  let store: OfflineStore;
  let cache: OfflineCache;
  let clock: ServerClock;
  const realNow = Date.now.bind(Date);
  let device: number;

  beforeEach(async () => {
    device = realNow();
    spyOn(Date, 'now').and.callFake(() => device);
    TestBed.configureTestingModule({ providers: providers(signal({ id: 'user-a' })) });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    outbox = TestBed.inject(OutboxService);
    clock = TestBed.inject(ServerClock);
    await cache.bindUser('user-a');
    await cache.commit(cache.captureOwner(), () =>
      store.applyPage('categories', { upserts: [{ table: 'categories', key: '1', row: { id: 1, name: 'A' } }], remove: [], state: READY })
    );
  });

  afterEach(async () => {
    await cache.idle();
    await store.destroy();
  });

  const queue = async (ageMs: number) => {
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { name: 'B' }, newId: 'old', now: cache.timestamp() - ageMs });
    await outbox.refresh();
  };

  it('is shown as too old, not counted as sendable, and never taken by the sender on its own', async () => {
    await queue(OUTBOX_STALE_MS + DAY);

    expect(outbox.stale().map((entry) => entry.id)).toEqual(['old']);
    expect(outbox.pending()).toEqual([]);
    expect(outbox.unsynced()).toBe(1);
    expect(await store.takeBatch('user-a', 10, cache.timestamp())).toEqual([]);
    expect((await store.listOutbox('user-a'))[0].state).toBe('pending');
  });

  it('a recent change is sent as usual', async () => {
    await queue(OUTBOX_STALE_MS - DAY);

    expect(outbox.stale()).toEqual([]);
    expect(outbox.pending().length).toBe(1);
    expect((await store.takeBatch('user-a', 10, cache.timestamp())).length).toBe(1);
  });

  it('leaves for the server only when the person says so, and then it is an ordinary change', async () => {
    await queue(OUTBOX_STALE_MS + DAY);

    expect(await outbox.sendStale('old')).toBeTrue();

    expect(outbox.stale()).toEqual([]);
    expect(outbox.pending().map((entry) => entry.id)).toEqual(['old']);
    expect((await store.takeBatch('user-a', 10, cache.timestamp())).map((entry) => entry.id)).toEqual(['old']);
  });

  it('cannot be made young again by setting the device clock back', async () => {
    clock.observe(new Date(device).toISOString());
    await queue(OUTBOX_STALE_MS - 1000);
    expect(outbox.stale()).toEqual([]);

    // Time passes on the monotonic timer while the device clock is pulled back: age is judged on the trusted time.
    clock.observe(new Date(device + 2 * DAY).toISOString());
    device -= 400 * DAY;
    await outbox.refresh();

    expect(outbox.stale().map((entry) => entry.id)).toEqual(['old']);
  });

  it('an old drop-in entry written by a previous version still reads (no kind, no base, no error)', async () => {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
      const request = indexedDB.open(TestBed.inject(OFFLINE_DB_NAME));
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    await new Promise<void>((resolve) => {
      const tx = db.transaction('outbox', 'readwrite');
      tx.objectStore('outbox').add({ id: 'legacy', userId: 'user-a', table: 'categories', key: '9', createdAt: cache.timestamp() });
      tx.objectStore('outbox').add({ nonsense: true, userId: 'user-a' });
      tx.oncomplete = () => resolve();
    });
    db.close();

    const entries = await store.listOutbox('user-a');

    expect(entries.map((entry) => entry.id)).toEqual(['legacy']);
    expect(entries[0]).toEqual(jasmine.objectContaining({ changes: {}, base: {}, lastError: null, state: 'pending', attempts: 0, server: null }));
  });
});

describe('the room the local copy takes', () => {
  let budget: StorageBudgetService;
  let store: OfflineStore;
  let cache: OfflineCache;
  let usageOf: () => Promise<number>;
  const quota = 60_000;
  let persisted: boolean;
  let persistCalls: number;

  /** A browser whose `estimate()` reports what the store really holds, against a small quota. */
  const fakeStorage = () => ({
    estimate: async () => ({ usage: await usageOf(), quota }),
    persisted: async () => persisted,
    persist: async () => {
      persistCalls++;
      persisted = true;
      return true;
    }
  });

  beforeEach(() => {
    persisted = false;
    persistCalls = 0;
    spyOnProperty(Navigator.prototype, 'storage', 'get').and.callFake(() => fakeStorage() as unknown as StorageManager);
    TestBed.configureTestingModule({ providers: providers(signal({ id: 'user-a' })) });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    usageOf = async () => (await store.measure()).total;
    budget = TestBed.inject(StorageBudgetService);
  });

  afterEach(async () => {
    await cache.idle();
    await store.destroy();
  });

  const fat = (table: string, id: number) => ({ table, key: String(id), row: { id, pad: 'x'.repeat(10_000) } });

  const seed = async () => {
    await cache.bindUser('user-a');
    // Three tables of about 20 000 bytes each, the least recently pulled first.
    let at = 100;
    for (const table of ['categories', 'countries', 'menus']) {
      await store.applyPage(table, {
        upserts: [fat(table, 1)],
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: at++, sweepPending: false })
      });
    }
    await store.putQuery({ key: 'k', table: 'categories', query: 'select=*', fetchedAt: 1, rows: 1, bytes: 5_000, count: null, data: [] });
    await store.putResponse({ key: 'GET x', group: 'roles', fetchedAt: 1, rows: 1, bytes: 3_000, body: [] });
    await store.poolAdd('user-a', 'categories', [10, 11], Date.now() + 1e10);
    // A change waiting, and a recent history line.
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { name: 'wait' }, newId: 'w1', now: Date.now() });
    await store.stageUpdate({ userId: 'user-a', table: 'menus', key: '1', changes: { name: 'sent' }, newId: 'h1', now: Date.now() });
    await store.settle('user-a', 'h1', { kind: 'applied', row: { id: 1, pad: 'x'.repeat(10_000) } });
  };

  it('measures the copy per table, and the browser quota and persistence', async () => {
    await seed();

    const report = await budget.refresh();

    expect(report?.byTable['categories']).toBeGreaterThan(20_000);
    expect(Object.keys(report?.byTable ?? {}).sort()).toEqual(['categories', 'countries', 'menus']);
    expect(report?.quota).toBe(quota);
    expect(report?.outbox).toBeGreaterThan(0);
    expect(budget.persisted()).toBeFalse();
    expect(budget.persistSupported()).toBeTrue();
  });

  it('asks for persistent storage, once, and on demand', async () => {
    await budget.afterSync();
    await budget.afterSync();
    expect(persistCalls).toBe(1);
    expect(budget.persisted()).toBeTrue();

    persisted = false;
    expect(await budget.persist()).toBeTrue();
    expect(persistCalls).toBe(2);
  });

  it('gives up, in this order, the per-query caches, the history, then the least recently used table, and nothing else', async () => {
    await seed();
    // `countries` was read just now. `categories` is the least recently used but a change waits for its only row:
    // passed over. `menus` is the next one.
    budget.touch('countries');
    const steps: string[] = [];
    // Watch the order: what each step removed is read back after the run through `degraded` and the store.
    expect(await usageOf()).toBeGreaterThan(quota * 0.8);

    await budget.maintain();

    expect((await store.measure()).queries).toBe(0);
    expect((await store.measure()).responses).toBe(0);
    expect((await store.measure()).history).toBe(0);
    expect(await store.countRows('menus')).toBe(0);
    expect(await store.countRows('countries')).toBe(1);
    expect(await store.countRows('categories')).toBe(1);
    expect(parseSyncState(await store.getMeta('sync:categories')).ready).toBeTrue();
    const evicted = parseSyncState(await store.getMeta('sync:menus'));
    expect(evicted.ready).toBeFalse();
    expect(evicted.cursor).toBeNull();
    expect(evicted.evictedAt).not.toBeNull();
    expect(budget.degraded()?.step).toBe('table');
    expect(budget.degraded()?.table).toBe('menus');
    steps.push(budget.degraded()?.step ?? '');
    // Never: the outbox, the reserved ids.
    expect((await store.listOutbox('user-a')).map((entry) => entry.id)).toEqual(['w1']);
    expect((await store.poolAll()).length).toBe(2);
    expect(await usageOf()).toBeLessThanOrEqual(quota * 0.8);
    expect(steps).toEqual(['table']);
  });

  it('stops as soon as it is under budget: the caches alone are enough when they are', async () => {
    await cache.bindUser('user-a');
    await store.applyPage('countries', {
      upserts: [fat('countries', 1)],
      remove: [],
      state: JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false })
    });
    await store.putQuery({ key: 'k', table: 'countries', query: 'select=*', fetchedAt: 1, rows: 1, bytes: 40_000, count: null, data: [] });
    expect(await usageOf()).toBeGreaterThan(quota * 0.8);

    await budget.maintain();

    expect(budget.degraded()?.step).toBe('caches');
    expect(await store.countRows('countries')).toBe(1);
    expect(await store.listQueries()).toEqual([]);
  });

  it('does nothing when there is room', async () => {
    await cache.bindUser('user-a');
    await store.applyPage('countries', { upserts: [{ table: 'countries', key: '1', row: { id: 1 } }], remove: [], state: READY });
    await store.putQuery({ key: 'k', table: 'countries', query: 'select=*', fetchedAt: 1, rows: 1, bytes: 1, count: null, data: [] });

    await budget.maintain();

    expect(budget.degraded()).toBeNull();
    expect((await store.listQueries()).length).toBe(1);
  });

  it('a table given up is not copied again straight away', async () => {
    await seed();
    await budget.maintain();
    const states = await store.listSyncState();
    const evicted = Object.entries(states).filter(([, text]) => parseSyncState(text).evictedAt !== null);
    expect(evicted.map(([table]) => table)).toEqual(['countries']);
    expect(parseSyncState(evicted[0][1]).cursor).toBeNull();
    expect(parseSyncState(evicted[0][1]).ready).toBeFalse();
  });

  describe('a write that fails with QuotaExceededError', () => {
    const quotaError = () => new DOMException('The quota has been exceeded.', 'QuotaExceededError');

    it('is recognised', () => {
      expect(isQuotaError(quotaError())).toBeTrue();
      expect(isQuotaError({ name: 'QuotaExceededError' })).toBeTrue();
      expect(isQuotaError(new Error('Storage quota reached'))).toBeTrue();
      expect(isQuotaError(new Error('other'))).toBeFalse();
      expect(isQuotaError(null)).toBeFalse();
    });

    it('trims at once, in the same order, even when the estimate says there is room', async () => {
      await seed();
      usageOf = async () => 0;

      await budget.onQuotaExceeded();

      expect(budget.quotaHit()).toBeFalse();
      expect((await store.measure()).queries).toBe(0);
      expect(budget.degraded()).not.toBeNull();
      expect((await store.listOutbox('user-a')).length).toBe(1);
      expect((await store.poolAll()).length).toBe(2);
    });

    it('is what the cache does when a copy cannot be written: the budget is called, the answer still reaches the caller', async () => {
      await cache.bindUser('user-a');
      const trim = spyOn(budget, 'onQuotaExceeded').and.resolveTo();
      spyOn(store, 'putQuery').and.rejectWith(quotaError());
      const request: RestRequest = { method: 'GET', table: 'countries', query: 'select=*', headers: {} };
      const answer: RestResponse<unknown> = { data: [{ id: 1 }], error: null, count: 1, status: 200 };

      const response = await firstValueFrom(cache.execute(request, () => of(answer)));
      await cache.idle();

      expect(response.data).toEqual([{ id: 1 }]);
      expect(trim).toHaveBeenCalledTimes(1);
    });
  });
});

describe('the cap of the queue', () => {
  let db: DataClient;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let budget: StorageBudgetService;

  beforeEach(async () => {
    TestBed.configureTestingModule({ providers: providers(signal({ id: 'user-a' })) });
    db = TestBed.inject(DataClient);
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    TestBed.inject(OutboxService);
    budget = TestBed.inject(StorageBudgetService);
    await cache.bindUser('user-a');
    await cache.commit(cache.captureOwner(), () =>
      store.applyPage('categories', {
        upserts: [1, 2].map((id) => ({ table: 'categories', key: String(id), row: { id, name: `n${id}`, icon: 'x', order: id } })),
        remove: [],
        state: READY
      })
    );
    window.dispatchEvent(new Event('offline'));
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    http.verify();
    await store.destroy();
  });

  const edit = (id: number, values: Record<string, unknown>) => firstValueFrom(db.from('categories').update(values as never).eq('id', id).select());

  it('refuses a NEW change once the count is reached, says to reconnect, and queues nothing', async () => {
    spyOn(store, 'outboxStats').and.resolveTo({ count: OUTBOX_MAX_ENTRIES, bytes: 10 });

    const answer = await edit(1, { name: 'x' });

    expect(answer.error?.code).toBe(OFFLINE_ERROR_OUTBOX_FULL);
    expect(answer.error?.message).toBe('outbox.too_many');
    expect(await store.listOutbox('user-a')).toEqual([]);
  });

  it('still lets an edit join the change that already waits for the same row', async () => {
    expect((await edit(1, { name: 'first' })).queued).toBeTrue();
    spyOn(store, 'outboxStats').and.resolveTo({ count: OUTBOX_MAX_ENTRIES, bytes: 10 });

    const joined = await edit(1, { name: 'second' });
    const other = await edit(2, { name: 'refused' });

    expect(joined.queued).toBeTrue();
    expect(other.error?.code).toBe(OFFLINE_ERROR_OUTBOX_FULL);
    expect((await store.listOutbox('user-a')).length).toBe(1);
  });

  it('refuses anything once the queue weighs too much', async () => {
    spyOn(store, 'outboxStats').and.resolveTo({ count: 1, bytes: 6 * 1024 * 1024 });

    expect((await edit(1, { name: 'x' })).error?.code).toBe(OFFLINE_ERROR_OUTBOX_FULL);
  });

  it('refuses when the browser is nearly full (95 %), with its own message', async () => {
    budget.full.set(true);

    const answer = await edit(1, { name: 'x' });

    expect(answer.error?.code).toBe(OFFLINE_ERROR_STORAGE_FULL);
    expect(answer.error?.message).toBe('outbox.storage_full');
    expect(await store.listOutbox('user-a')).toEqual([]);
    // The copy still shows the row as it was.
    expect((await store.listRows('categories')).find((row) => row.key === '1')?.row['name']).toBe('n1');
  });

  it('answers a write the browser refused for lack of room with the storage message, not "offline"', async () => {
    spyOn(store, 'stageUpdate').and.rejectWith(new DOMException('full', 'QuotaExceededError'));
    spyOn(budget, 'onQuotaExceeded').and.callFake(async () => {
      budget.quotaHit.set(true);
    });

    const answer = await edit(1, { name: 'x' });

    expect(answer.error?.code).toBe(OFFLINE_ERROR_STORAGE_FULL);
  });
});

/**
 * A store added to the database later must be wiped with the copy. The stores are READ from the open
 * database, each is given one record of whatever shape its key asks for, and each way the device
 * lets go of an account is run: nothing may be left but what is meant to stay.
 */
describe('shared-device hygiene: every store of the database', () => {
  let store: OfflineStore;
  let cache: OfflineCache;
  let user: ReturnType<typeof signal<{ id: string } | null>>;
  let names: string[];

  const open = (): Promise<IDBDatabase> =>
    new Promise((resolve, reject) => {
      const request = indexedDB.open(TestBed.inject(OFFLINE_DB_NAME));
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });

  /** One record in every store, shaped by its own key definition. */
  const fillEveryStore = async (): Promise<void> => {
    await store.storeNames(); // opens (and migrates) the database
    const db = await open();
    names = Array.from(db.objectStoreNames);
    for (const name of names) {
      await new Promise<void>((resolve, reject) => {
        const tx = db.transaction(name, 'readwrite');
        const target = tx.objectStore(name);
        const value = (path: string): string => (path === 'userId' ? 'user-a' : 'probe');
        if (target.keyPath === null) {
          target.put('probe', 'probe');
        } else if (Array.isArray(target.keyPath)) {
          target.put(Object.fromEntries(target.keyPath.map((path) => [path, value(path)])));
        } else if (target.autoIncrement) {
          target.add({ userId: 'user-a', id: `probe-${name}`, table: 'probe', key: 'probe' });
        } else {
          target.put({ [target.keyPath]: 'probe', userId: 'user-a', table: 'probe' });
        }
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error);
      });
    }
    db.close();
  };

  const counts = async (): Promise<Record<string, number>> => {
    const db = await open();
    try {
      const result: Record<string, number> = {};
      for (const name of Array.from(db.objectStoreNames)) {
        result[name] = await new Promise<number>((resolve) => {
          const request = db.transaction(name).objectStore(name).count();
          request.onsuccess = () => resolve(request.result);
        });
      }
      return result;
    } finally {
      db.close();
    }
  };

  const notEmpty = (c: Record<string, number>): string[] => Object.keys(c).filter((name) => c[name] > 0).sort();

  beforeEach(() => {
    user = signal<{ id: string } | null>({ id: 'user-a' });
    TestBed.configureTestingModule({ providers: providers(user) });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
  });

  afterEach(async () => {
    await cache.idle();
    await store.destroy();
  });

  it('knows every store of the database (a new one must be declared, then it is wiped by default)', async () => {
    await fillEveryStore();

    expect([...names].sort()).toEqual([...OFFLINE_STORES].sort());
    expect(KEPT_WITH_COPY.every((name) => names.includes(name))).toBeTrue();
    expect(notEmpty(await counts())).toEqual([...names].sort());
  });

  it('a sign-out (and a lock, and the end of a session) leaves nothing but the queue and the clock', async () => {
    await fillEveryStore();

    await cache.onSignedOut();

    // `meta` keeps nothing of the probe either (only the clock reading would stay), the outbox is kept for its user.
    expect(notEmpty(await counts())).toEqual(['chat_queue', 'outbox', 'uploads']);
  });

  it('the sign-out the person confirms, and "clear the local copy", leave nothing at all', async () => {
    await fillEveryStore();

    await cache.clear();
    await TestBed.inject(OutboxService).discardAll();

    expect(notEmpty(await counts())).toEqual([]);
  });

  it('another account taking over leaves only the metadata and the queue, which are bound to their user', async () => {
    await fillEveryStore();

    await store.clearForNewOwner();

    expect(notEmpty(await counts())).toEqual([...KEPT_WITH_COPY].sort());
  });

  it('a suspended account (blocked or banned) leaves nothing at all, the queue included', async () => {
    await fillEveryStore();

    await TestBed.inject(AccountStateService).suspend('banned', '2030-01-01T00:00:00Z');

    expect(notEmpty(await counts())).toEqual([]);
  });

  describe('what stays in the browser storage', () => {
    const seed = () => {
      localStorage.clear();
      sessionStorage.clear();
      for (const key of [...PERSONAL_STORAGE_KEYS, ...LOCAL_STORAGE_ALLOW_LIST]) {
        localStorage.setItem(key, 'x');
      }
      sessionStorage.setItem('studio_sql_last_query', 'select * from users');
    };
    const remaining = (area: Storage): string[] => Object.keys(area).sort();

    afterEach(() => {
      localStorage.clear();
      sessionStorage.clear();
    });

    it('after a sign-out only the allow-listed keys are left (the last SQL, uploads and jobs are gone)', async () => {
      seed();

      await cache.onSignedOut();

      expect(remaining(localStorage)).toEqual([...LOCAL_STORAGE_ALLOW_LIST].sort());
      expect(remaining(sessionStorage)).toEqual([]);
      expect(PERSONAL_STORAGE_KEYS).toContain('studio_sql_last_query');
    });

    it('the same after a suspended account and after another user signs in', async () => {
      seed();
      await TestBed.inject(AccountStateService).suspend('blocked');
      expect(remaining(localStorage)).toEqual([...LOCAL_STORAGE_ALLOW_LIST].sort());

      seed();
      await cache.bindUser('user-a');
      await cache.bindUser('user-b');
      expect(remaining(localStorage)).toEqual([...LOCAL_STORAGE_ALLOW_LIST].sort());
    });

    it('keeps the sign-out the server has not heard of (it must survive)', async () => {
      seed();

      await cache.clear();

      expect(localStorage.getItem('pending_signout_at')).not.toBeNull();
    });
  });

  it('keeps the clock reading through a wipe (it holds nothing personal)', async () => {
    await store.setMeta('clock', JSON.stringify({ trusted: 1, device: 1 }));
    await store.setMeta('owner', 'user-a');

    await store.clearAll();

    expect(await store.getMeta('clock')).toBeDefined();
    expect(await store.getMeta('owner')).toBeUndefined();
  });
});

describe('no secret or token is ever stored', () => {
  const secrets = ['sk-live-123456', 'refresh-abc', 'hunter2', 'otp-seed-XYZ', 'csrf-777'];
  let snapshots: SessionSnapshotService;
  let store: OfflineStore;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: providers(signal({ id: 'user-a' })) });
    snapshots = TestBed.inject(SessionSnapshotService);
    store = TestBed.inject(OfflineStore);
  });

  afterEach(async () => {
    await store.destroy();
  });

  const keysOf = (value: unknown, path = ''): string[] => {
    if (Array.isArray(value)) {
      return value.flatMap((item) => keysOf(item, path));
    }
    if (typeof value === 'object' && value !== null) {
      return Object.entries(value).flatMap(([key, item]) => [`${path}${key}`, ...keysOf(item, `${path}${key}.`)]);
    }
    return [];
  };

  it('keeps the allow-listed fields of the user, whatever else the profile carries', async () => {
    const user = {
      id: 7,
      uuid: 'u-1',
      email: 'a@x.test',
      first_name: 'A',
      last_name: 'B',
      access_token: secrets[0],
      refresh_token: secrets[1],
      password: secrets[2],
      two_factor_secret: secrets[3],
      csrf_token: secrets[4],
      api_key: 'k',
      remember_token: 't',
      roles: [{ id: 1, name: 'admin', guard_name: 'api', token: secrets[0], pivot: { secret: 'p' } }],
      permissions: [{ id: 2, name: 'x.view', api_secret: secrets[1] }],
      preferred_language: { code: 'fr', session_token: secrets[4] }
    } as unknown as AuthUser;
    const session = { user, aal: 'aal2', nextLevel: 'aal2', mfaPending: false, otpId: null, checkedAt: 0 } as unknown as AuthSession;

    await snapshots.save(session);
    const raw = (await store.getMeta('session')) ?? '';
    const stored = JSON.parse(raw) as Record<string, unknown>;

    expect(Object.keys(stored).sort()).toEqual(['aal', 'nextLevel', 'savedAt', 'user', 'userId', 'version']);
    const bad = /token|secret|password|passphrase|api_?key|cookie|csrf|jwt|credential/i;
    expect(keysOf(stored).filter((key) => bad.test(key))).toEqual([]);
    for (const secret of secrets) {
      expect(raw).not.toContain(secret);
    }
    expect(Object.keys(stored['user'] as object).sort()).toEqual(['email', 'first_name', 'id', 'is_blocked', 'last_name', 'permissions', 'preferred_language', 'roles', 'uuid']);
  });

  it('keeps no secret anywhere else in the database: only what the API showed the user, plus the pull state', async () => {
    // The pull state holds a cursor: opaque and bound to the account on the server, no credential.
    await store.setMeta('sync:categories', READY);
    await store.setMeta('owner', 'user-a');
    const metaKeys: string[] = [];
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
      const request = indexedDB.open(TestBed.inject(OFFLINE_DB_NAME));
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    await new Promise<void>((resolve) => {
      const request = db.transaction('meta').objectStore('meta').getAllKeys();
      request.onsuccess = () => {
        metaKeys.push(...(request.result as string[]));
        resolve();
      };
    });
    db.close();

    expect(metaKeys.sort()).toEqual(['owner', 'sync:categories']);
  });
});

describe('the service worker caches the shell and never an API answer', () => {
  type Listener = (event: unknown) => void;
  let listeners: Record<string, Listener>;
  let put: jasmine.Spy;
  let upstream: { ok: boolean; type: string; headers: { get: (name: string) => string | null }; clone: () => unknown };

  const origin = 'https://app.test';

  beforeAll(async () => {
    // Served as a test asset (angular.json).
    const code = await (await fetch('/service-worker.js')).text();
    listeners = {};
    put = jasmine.createSpy('put').and.resolveTo();
    const cacheApi = { add: () => Promise.resolve(), put };
    const fakeSelf = {
      registration: { scope: `${origin}/` },
      location: { origin },
      clients: { claim: () => Promise.resolve() },
      addEventListener: (type: string, listener: Listener) => (listeners[type] = listener)
    };
    const fakeCaches = { open: () => Promise.resolve(cacheApi), match: () => Promise.resolve(undefined), keys: () => Promise.resolve([]), delete: () => Promise.resolve(true) };
    const fakeFetch = () => Promise.resolve(upstream);
    new Function('self', 'caches', 'fetch', code)(fakeSelf, fakeCaches, fakeFetch);
  });

  beforeEach(() => {
    put.calls.reset();
    upstream = { ok: true, type: 'basic', headers: { get: () => null }, clone: () => upstream };
  });

  /** Fires a fetch event; resolves with whether the worker took the request and what it answered. */
  const fire = async (url: string, method = 'GET', mode = 'cors'): Promise<{ handled: boolean }> => {
    let handled = false;
    let answer: Promise<unknown> | null = null;
    listeners['fetch']({
      request: { method, url, mode },
      respondWith: (promise: Promise<unknown>) => {
        handled = true;
        answer = promise;
      }
    });
    await answer;
    await tick();
    return { handled };
  };

  it('does not take any call to the backend', async () => {
    for (const path of ['/api/documents', '/rest/v1/categories?select=*', '/sync/v1/pull?tables=a', '/auth/v1/user', '/storage/v1/object/x.png', '/realtime/v1/x', '/graphql', '/vector/v1/search', '/sanctum/csrf-cookie', '/broadcasting/auth']) {
      expect((await fire(origin + path)).handled).withContext(path).toBeFalse();
    }
    expect(put).not.toHaveBeenCalled();
  });

  it('does not take another origin, a write, or a JSON file that is not a translation', async () => {
    expect((await fire('https://api.other.test/rest/v1/categories')).handled).toBeFalse();
    expect((await fire(`${origin}/main.js`, 'POST')).handled).toBeFalse();
    expect((await fire(`${origin}/data/me.json`)).handled).toBeFalse();
    expect((await fire(`${origin}/something`)).handled).toBeFalse();
  });

  it('takes the static files of the build, and the translations', async () => {
    expect((await fire(`${origin}/main-ABCD1234.js`)).handled).toBeTrue();
    expect((await fire(`${origin}/assets/i18n/fr.json`)).handled).toBeTrue();
    upstream.headers = { get: (name: string) => (name.toLowerCase() === 'content-type' ? 'text/html; charset=utf-8' : null) };
    expect((await fire(`${origin}/page`, 'GET', 'navigate')).handled).toBeTrue();
    expect(put).toHaveBeenCalled();
  });

  it('keeps no redirected answer, and a navigation answer that is not a page', async () => {
    const html = (name: string) => (name.toLowerCase() === 'content-type' ? 'text/html' : null);
    upstream = { ...upstream, redirected: true, headers: { get: html } } as typeof upstream;
    await fire(`${origin}/page`, 'GET', 'navigate');
    expect(put).not.toHaveBeenCalled();

    upstream = { ok: true, type: 'basic', headers: { get: (name: string) => (name.toLowerCase() === 'content-type' ? 'application/json' : null) }, clone: () => upstream };
    await fire(`${origin}/page`, 'GET', 'navigate');
    expect(put).not.toHaveBeenCalled();
  });

  it('keeps nothing that says it is private or not to be stored', async () => {
    upstream.headers = { get: (name: string) => (name.toLowerCase() === 'cache-control' ? 'no-store, private' : null) };

    await fire(`${origin}/assets/i18n/en.json`);

    expect(put).not.toHaveBeenCalled();
  });
});
