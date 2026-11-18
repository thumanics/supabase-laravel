import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, TestRequest, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { DATA_API_URL, DataClient } from '../data-client/data-client.service';
import { IdPoolService, POOL_BLOCK_SIZE, POOL_LOW_WATER } from './id-pool.service';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { DEPENDENCY_CODE, OutboxEntry } from './outbox-model';
import { OFFLINE_ERROR_POOL_EMPTY, OutboxService } from './outbox.service';
import { PushResponse, PushResult, PushService } from './push.service';
import { SYNC_API_URL, SyncService } from './sync.service';

const base = 'http://api.test/rest/v1';
const syncBase = 'http://api.test/sync/v1';
const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const FAR = Date.now() + 30 * 24 * 3600 * 1000;
const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

type Wire = {
  id: string;
  kind?: string;
  table: string;
  key: string;
  changes?: Record<string, unknown>;
  base?: Record<string, unknown>;
  values?: Record<string, unknown>;
};

/** Creations and deletions made without a network (step 4): the queue, the pool of reserved ids, the push. */
describe('offline creations and deletions', () => {
  let db: DataClient;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let outbox: OutboxService;
  let user: ReturnType<typeof signal<{ id: string | number } | null>>;
  let offlineSession: ReturnType<typeof signal<boolean>>;
  let pulls: jasmine.Spy;
  let sent: Wire[][];

  const seed = async (userId = 'user-a', pool: number[] = [101, 102, 103]) => {
    await cache.bindUser(userId);
    await cache.commit(cache.captureOwner(), async () => {
      await store.applyPage('categories', {
        upserts: [
          { table: 'categories', key: '1', row: { id: 1, name: 'A', icon: 'x', order: 1 } },
          { table: 'categories', key: '2', row: { id: 2, name: 'B', icon: 'y', order: 2 } }
        ],
        remove: [],
        state: READY
      });
      await store.poolAdd(userId, 'categories', pool, FAR);
    });
  };

  const leaving = async (url: string): Promise<TestRequest> => {
    for (let i = 0; i < 100; i++) {
      const [request] = http.match(url);
      if (request !== undefined) {
        return request;
      }
      await tick();
    }
    throw new Error(`nothing was sent to ${url}`);
  };

  const offline = () => window.dispatchEvent(new Event('offline'));
  const rowsOf = async () => Object.fromEntries((await store.listRows('categories')).map((entry) => [entry.key, entry.row]));
  const insert = (values: Record<string, unknown>) => firstValueFrom(db.from('categories').insert(values as never).select());
  const edit = (id: number, values: Record<string, unknown>) => firstValueFrom(db.from('categories').update(values as never).eq('id', id).select());
  const remove = (id: number) => firstValueFrom(db.from('categories').delete().eq('id', id).select());
  const entries = (userId = 'user-a') => store.listOutbox(userId);
  const levels = async (userId = 'user-a') => (await store.poolLevels(userId, Date.now()))['categories'] ?? 0;

  const configure = () => {
    user = signal<{ id: string | number } | null>({ id: 'user-a' });
    offlineSession = signal(false);
    pulls = jasmine.createSpy('syncAll').and.resolveTo();
    sent = [];
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: base },
        { provide: SYNC_API_URL, useValue: syncBase },
        {
          provide: AuthClient,
          useValue: {
            user,
            isAuthenticated: signal(true),
            offlineSession,
            signOutPending: signal(false),
            refreshSession: jasmine.createSpy('refreshSession').and.resolveTo({})
          }
        },
        { provide: SyncService, useValue: { syncAll: pulls } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `writes-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    db = TestBed.inject(DataClient);
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    outbox = TestBed.inject(OutboxService);
  };

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    http.verify();
    await store.destroy();
  });

  describe('the queue', () => {
    beforeEach(configure);

    it('creates a row offline with a reserved id: optimistic copy, a creation in the outbox, the id leaves the pool', async () => {
      await seed();
      offline();

      const answer = await insert({ name: 'N', icon: 'n' });

      http.expectNone((request) => request.url.startsWith(base));
      expect(answer.error).toBeNull();
      expect(answer.queued).toBeTrue();
      expect(answer.status).toBe(201);
      expect(answer.data).toEqual([{ name: 'N', icon: 'n', id: 101 } as never]);
      expect((await rowsOf())['101']).toEqual({ name: 'N', icon: 'n', id: 101 });
      const [entry] = await entries();
      expect(entry).toEqual(jasmine.objectContaining({ kind: 'insert', table: 'categories', key: '101', changes: { name: 'N', icon: 'n' }, base: {}, state: 'pending' }));
      expect(await levels()).toBe(2);
      expect(outbox.pendingCreations().length).toBe(1);
    });

    it('fails with a translated message when no reserved id is left, and invents nothing', async () => {
      await seed('user-a', []);
      offline();

      const answer = await insert({ name: 'N' });

      expect(answer.data).toBeNull();
      expect(answer.error?.code).toBe(OFFLINE_ERROR_POOL_EMPTY);
      expect(answer.error?.message).toBe('outbox.pool_empty');
      expect(await entries()).toEqual([]);
      expect(Object.keys(await rowsOf())).toEqual(['1', '2']);
    });

    it('takes the ids in order, one per creation', async () => {
      await seed();
      offline();

      await insert({ name: 'N1' });
      await insert({ name: 'N2' });

      expect((await entries()).map((entry) => entry.key)).toEqual(['101', '102']);
    });

    it('queues a creation whose request failed on the network, and returns a server refusal as it is', async () => {
      await seed();

      const lost = insert({ name: 'N' });
      (await leaving(`${base}/categories?select=*`)).error(new ProgressEvent('error'), { status: 0 });
      expect((await lost).queued).toBeTrue();

      const refused = insert({ name: '' });
      (await leaving(`${base}/categories?select=*`)).flush({ code: 'PT422', message: 'no', details: null, hint: null }, { status: 422, statusText: 'x' });
      const answer = await refused;
      expect(answer.error?.code).toBe('PT422');
      expect(answer.queued).toBeUndefined();
      expect((await entries()).map((entry) => entry.key)).toEqual(['101']);
      expect(await levels()).toBe(2);
    });

    it('sends a creation straight to the network when online', async () => {
      await seed();

      const sentNow = insert({ name: 'N' });
      (await leaving(`${base}/categories?select=*`)).flush([{ id: 500, name: 'N' }], { status: 201, statusText: 'Created' });

      expect((await sentNow).data).toEqual([{ id: 500, name: 'N' } as never]);
      expect(await entries()).toEqual([]);
      expect(await levels()).toBe(3);
    });

    it('does not queue an upsert, several rows or a body that names the key', async () => {
      await seed();
      offline();

      const upsert = await firstValueFrom(db.from('categories').upsert({ name: 'N' } as never));
      const many = await firstValueFrom(db.from('categories').insert([{ name: 'a' }, { name: 'b' }] as never));
      const keyed = await insert({ id: 77, name: 'N' });

      for (const answer of [upsert, many, keyed]) {
        expect(answer.error).not.toBeNull();
        expect(answer.queued).toBeUndefined();
      }
      expect(await entries()).toEqual([]);
      expect(await levels()).toBe(3);
    });

    it('folds an update of a row whose creation is still queued into that creation', async () => {
      await seed();
      offline();
      await insert({ name: 'N', icon: 'n' });

      const answer = await edit(101, { name: 'N2' });

      expect(answer.queued).toBeTrue();
      const list = await entries();
      expect(list.length).toBe(1);
      expect(list[0]).toEqual(jasmine.objectContaining({ kind: 'insert', changes: { name: 'N2', icon: 'n' }, base: {} }));
      expect((await rowsOf())['101']['name']).toBe('N2');
    });

    it('removes both when a row whose creation is still queued is deleted: nothing to send, the id is not returned', async () => {
      await seed();
      offline();
      await insert({ name: 'N' });
      await edit(101, { icon: 'z' });

      const answer = await remove(101);

      expect(answer.error).toBeNull();
      expect(await entries()).toEqual([]);
      expect(Object.keys(await rowsOf())).toEqual(['1', '2']);
      expect(await levels()).toBe(2);
      expect(outbox.unsynced()).toBe(0);
    });

    it('turns an update then a delete of an existing row into ONE delete that keeps the ORIGINAL base', async () => {
      await seed();
      offline();
      await edit(1, { name: 'A2' });
      await edit(1, { name: 'A3', icon: 'x2' });

      const answer = await remove(1);

      expect(answer.data).toEqual([{ id: 1, name: 'A', icon: 'x', order: 1 } as never]);
      const list = await entries();
      expect(list.length).toBe(1);
      expect(list[0]).toEqual(
        jasmine.objectContaining({ kind: 'delete', key: '1', changes: {}, base: { name: 'A', icon: 'x' }, previous: { id: 1, name: 'A', icon: 'x', order: 1 } })
      );
      expect((await rowsOf())['1']).toBeUndefined();
    });

    it('queues the delete of an untouched row with what the device knew of it as its base', async () => {
      await seed();
      offline();

      const answer = await remove(2);

      expect(answer.queued).toBeTrue();
      expect(answer.status).toBe(200);
      const [entry] = await entries();
      expect(entry).toEqual(jasmine.objectContaining({ kind: 'delete', key: '2', base: { name: 'B', icon: 'y', order: 2 } }));
      expect(outbox.pendingDeletions().length).toBe(1);
    });

    it('builds the base of a delete and of an update from a Resource-shaped local row without inventing keys', async () => {
      await seed();
      const shaped = { id: 3, slug: 'c', name: 'C', display_name: 'Cat C', icon: 'z', order: 3, navigation_type: null, position_type: null, created_at: '2026-01-01T00:00:00Z', updated_at: '2026-01-02T00:00:00Z' };
      await cache.commit(cache.captureOwner(), () => store.applyPage('categories', { upserts: [{ table: 'categories', key: '3', row: shaped }], remove: [], state: READY }));
      offline();

      await edit(3, { name: 'C2' });
      expect((await entries())[0].base).toEqual({ name: 'C' });
      await store.clearOutbox('user-a');
      await cache.commit(cache.captureOwner(), () => store.applyPage('categories', { upserts: [{ table: 'categories', key: '3', row: shaped }], remove: [], state: READY }));

      await remove(3);
      const [entry] = await entries();
      expect(entry.base).toEqual({ name: 'C', icon: 'z', order: 3, navigation_type: null });
      expect(entry.previous).toEqual(shaped);
    });

    it('queues a delete that failed on the network, and one that waits behind an edit of the row even online', async () => {
      await seed();

      const lost = remove(1);
      (await leaving(`${base}/categories?id=eq.1&select=*`)).error(new ProgressEvent('error'), { status: 0 });
      expect((await lost).queued).toBeTrue();

      offline();
      await edit(2, { name: 'B2' });
      window.dispatchEvent(new Event('online'));
      const behind = await remove(2);
      http.expectNone((request) => request.url.startsWith(base));
      expect(behind.queued).toBeTrue();
      expect((await entries()).map((entry) => `${entry.kind ?? 'update'}:${entry.key}`)).toEqual(['delete:1', 'delete:2']);
    });

    it('keeps the pool and the outbox of a user away from another one: a switch clears the pool, never hands it over', async () => {
      await seed();
      offline();
      await insert({ name: 'N' });
      expect(await levels()).toBe(2);

      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');

      expect(await store.poolAll()).toEqual([]);
      expect(await store.listOutbox('user-b')).toEqual([]);
      expect((await store.listOutbox('user-a')).length).toBe(1);
      // The new user has no ids: the creation fails, nothing is invented.
      await cache.commit(cache.captureOwner(), () =>
        store.applyPage('categories', { upserts: [], remove: [], state: READY })
      );
      const answer = await insert({ name: 'X' });
      expect(answer.error?.code).toBe(OFFLINE_ERROR_POOL_EMPTY);
      expect(await store.listOutbox('user-b')).toEqual([]);
    });

    it('never hands out an id that expired', async () => {
      await seed('user-a', []);
      await cache.commit(cache.captureOwner(), () => store.poolAdd('user-a', 'categories', [9], Date.now() - 1000));
      offline();

      expect((await insert({ name: 'N' })).error?.code).toBe(OFFLINE_ERROR_POOL_EMPTY);
    });
  });

  describe('the push', () => {
    let push: PushService;

    const wireOf = (entry: OutboxEntry) => entry.id;

    /** Runs the loop, answering every push it sends until it ends. */
    const run = async (answer: (mutations: Wire[]) => PushResponse | { status: number }): Promise<void> => {
      let done = false;
      const running = push.sendNow().then(() => (done = true));
      while (!done) {
        for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/push'))) {
          const mutations = (request.request.body as { mutations: Wire[] }).mutations;
          sent.push(mutations);
          const reply = answer(mutations);
          if ('status' in reply) {
            request.error(new ProgressEvent('error'), { status: reply.status });
          } else {
            request.flush(reply);
          }
        }
        await tick();
      }
      await running;
    };

    beforeEach(() => {
      configure();
      push = TestBed.inject(PushService);
    });

    /** Offline session while the queue is built: nothing may leave. */
    const queueOffline = async (build: () => Promise<void>) => {
      offlineSession.set(true);
      offline();
      await build();
      await outbox.refresh();
      window.dispatchEvent(new Event('online'));
      offlineSession.set(false);
    };

    it('sends a creation and a deletion in their wire shapes, in order', async () => {
      await seed();
      await queueOffline(async () => {
        await insert({ name: 'N' });
        await remove(1);
      });

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult => ({ id: mutation.id, status: 'applied', row: { id: Number(mutation.key), name: 'N', slug: 'n' } }))
      }));

      expect(sent[0]).toEqual([
        { id: jasmine.any(String), kind: 'insert', table: 'categories', key: '101', values: { name: 'N' } },
        { id: jasmine.any(String), kind: 'delete', table: 'categories', key: '1', base: { name: 'A', icon: 'x', order: 1 } }
      ]);
    });

    it('takes the row the server stored for an applied creation, and an applied or gone deletion stays deleted', async () => {
      await seed();
      await queueOffline(async () => {
        await insert({ name: 'N' });
        await remove(1);
        await remove(2);
      });

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult => {
          if (mutation.kind === 'insert') {
            return { id: mutation.id, status: 'applied', row: { id: 101, name: 'N', slug: 'n', created_at: 'now' } };
          }
          return { id: mutation.id, status: mutation.key === '1' ? 'applied' : 'gone' };
        })
      }));

      expect(await entries()).toEqual([]);
      expect(await rowsOf()).toEqual({ '101': { id: 101, name: 'N', slug: 'n', created_at: 'now' } });
      expect(pulls).toHaveBeenCalled();
    });

    it('rolls back a refused creation (the optimistic row goes, the id is not returned) and what depended on it', async () => {
      await seed();
      let creation = '';
      await queueOffline(async () => {
        await insert({ name: 'N' });
        creation = (await entries())[0].id;
      });
      // The creation is in flight when the row is edited: the edit is an entry of its own.
      await store.takeBatch('user-a', 1);
      await edit(101, { icon: 'z' });
      await store.resetSending('user-a');

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult =>
          mutation.id === creation
            ? { id: mutation.id, status: 'rejected', error: { code: 'PT422', message: 'name taken', details: null } }
            : { id: mutation.id, status: 'rejected', error: { code: DEPENDENCY_CODE, message: 'depends', details: creation } }
        )
      }));

      expect(await rowsOf()).toEqual({ '1': jasmine.any(Object), '2': jasmine.any(Object) });
      const list = await entries();
      expect(list.map((entry) => entry.state)).toEqual(['rejected', 'rejected']);
      expect(list[0].lastError?.code).toBe('PT422');
      expect(list[1].lastError?.code).toBe(DEPENDENCY_CODE);
      expect(await levels()).toBe(2);
      expect(outbox.rejected().length).toBe(2);
      expect(outbox.unsynced()).toBe(0);
    });

    it('puts back a row whose deletion was refused, but not one whose creation never happened', async () => {
      await seed();
      await queueOffline(async () => {
        await remove(1);
      });
      const [deletion] = await entries();

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult => ({ id: mutation.id, status: 'rejected', error: { code: '42501', message: 'no', details: null } }))
      }));

      expect((await rowsOf())['1']).toEqual({ id: 1, name: 'A', icon: 'x', order: 1 });
      expect((await entries())[0].id).toBe(wireOf(deletion));
      expect((await entries())[0].state).toBe('rejected');
    });

    it('shows a deletion in conflict with both choices: delete anyway sends it without a base, keep the server row puts it back', async () => {
      await seed();
      await queueOffline(async () => {
        await remove(1);
        await remove(2);
      });
      const server = { id: 1, name: 'A-theirs', icon: 'x', order: 1 };

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult =>
          mutation.key === '1'
            ? { id: mutation.id, status: 'conflict', columns: ['name'], server }
            : { id: mutation.id, status: 'conflict', columns: ['name'], server: { id: 2, name: 'B-theirs', icon: 'y', order: 2 } }
        )
      }));

      expect(outbox.conflicts().length).toBe(2);
      expect((await rowsOf())['1']).toBeUndefined();
      const [first, second] = await entries();

      expect(await outbox.takeTheirs(first.id)).toBeTrue();
      expect((await rowsOf())['1']).toEqual(server);

      expect(await outbox.keepMine(second.id)).toBeTrue();
      const [again] = await entries();
      expect(again.id).not.toBe(second.id);
      expect(again.base).toEqual({});
      await run((mutations) => ({ results: mutations.map((mutation): PushResult => ({ id: mutation.id, status: 'applied' })) }));
      expect(sent[1]).toEqual([{ id: again.id, kind: 'delete', table: 'categories', key: '2' }]);
      expect(await entries()).toEqual([]);
      expect((await rowsOf())['2']).toBeUndefined();
    });

    it('keeps a conflict whose row the caller can no longer see as a message: nothing to keep, only to drop', async () => {
      await seed();
      await queueOffline(async () => {
        await remove(1);
      });

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult => ({ id: mutation.id, status: 'duplicate', outcome: { status: 'conflict', columns: ['name'], server: null } }))
      }));

      const [entry] = await entries();
      expect(entry.state).toBe('conflict');
      expect(entry.server).toBeNull();
      expect(await outbox.keepMine(entry.id)).toBeFalse();
      expect(await outbox.takeTheirs(entry.id)).toBeFalse();
      expect(await outbox.discard(entry.id)).toBeTrue();
      expect(await entries()).toEqual([]);
      expect((await rowsOf())['1']).toBeUndefined();
    });

    it('treats a creation refused for its key (SYNC053) as rejected: the optimistic row goes, the id is not returned', async () => {
      await seed();
      await queueOffline(async () => {
        await insert({ name: 'N' });
      });

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult => ({ id: mutation.id, status: 'rejected', error: { code: 'SYNC053', message: 'key', details: null } }))
      }));

      expect((await entries())[0].state).toBe('rejected');
      expect((await rowsOf())['101']).toBeUndefined();
      expect(await levels()).toBe(2);
    });

    it('sends the SAME ids after a network failure mid-batch, and the duplicate answers settle each once', async () => {
      await seed();
      await queueOffline(async () => {
        await insert({ name: 'N' });
        await remove(1);
      });

      await run(() => ({ status: 0 }));
      const first = sent[0].map((mutation) => mutation.id);
      expect((await entries()).map((entry) => entry.state)).toEqual(['pending', 'pending']);
      expect((await rowsOf())['101']).toEqual({ name: 'N', id: 101 });
      expect((await rowsOf())['1']).toBeUndefined();

      await run((mutations) => ({
        results: mutations.map((mutation): PushResult =>
          mutation.kind === 'insert'
            ? { id: mutation.id, status: 'duplicate', outcome: { status: 'applied', row: { id: 101, name: 'N', slug: 'n' } } }
            : { id: mutation.id, status: 'duplicate', outcome: { status: 'applied' } }
        )
      }));

      expect(sent[1].map((mutation) => mutation.id)).toEqual(first);
      expect(await entries()).toEqual([]);
      expect((await rowsOf())['101']).toEqual({ id: 101, name: 'N', slug: 'n' });
    });
  });

  describe('the pool of reserved ids', () => {
    let pool: IdPoolService;

    const ids = (from: number, count: number) => Array.from({ length: count }, (_, index) => from + index);
    const block = (userId: string, from = 1000, count = POOL_BLOCK_SIZE) => ({
      user: userId,
      table: 'categories',
      ids: ids(from, count),
      expires_at: new Date(FAR).toISOString()
    });

    beforeEach(() => {
      configure();
    });

    const until = async (condition: () => Promise<boolean>) => {
      for (let i = 0; i < 100 && !(await condition()); i++) {
        await tick();
      }
    };

    it('is filled at sign-in when below the low-water mark, once per need', async () => {
      await seed('user-a', []);
      pool = TestBed.inject(IdPoolService);

      const request = await leaving(`${syncBase}/reserve`);
      expect(request.request.body).toEqual({ table: 'categories', count: POOL_BLOCK_SIZE });
      request.flush(block('user-a'));
      await until(async () => (await levels()) === POOL_BLOCK_SIZE);
      await pool.refreshLevels();

      expect(pool.levels()['categories']).toBe(POOL_BLOCK_SIZE);
      await tick();
      http.expectNone(`${syncBase}/reserve`);
    });

    it('does not ask while it holds enough', async () => {
      await seed('user-a', ids(1, POOL_LOW_WATER));
      pool = TestBed.inject(IdPoolService);

      await pool.refill();

      http.expectNone(`${syncBase}/reserve`);
      expect(await levels()).toBe(POOL_LOW_WATER);
    });

    it('does not ask while offline', async () => {
      await seed('user-a', []);
      offline();
      pool = TestBed.inject(IdPoolService);

      await pool.refill();

      http.expectNone(`${syncBase}/reserve`);
      expect(await levels()).toBe(0);
    });

    it('drops a block that names another account', async () => {
      await seed('user-a', []);
      pool = TestBed.inject(IdPoolService);

      (await leaving(`${syncBase}/reserve`)).flush(block('user-b'));
      await cache.idle();

      expect(await store.poolAll()).toEqual([]);
    });

    it('drops a block that arrives after the user changed, and stores nothing for the new user', async () => {
      await seed('user-a', []);
      pool = TestBed.inject(IdPoolService);

      const request = await leaving(`${syncBase}/reserve`);
      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');
      request.flush(block('user-a'));
      await cache.idle();
      TestBed.tick();
      await tick();
      await cache.idle();

      // The block of A is nowhere, for nobody. The new user is, on their own, below the low-water mark: the pool may
      // (depending on when the effect of the session change runs) ask for THEIR block; that request is theirs, is
      // asked for the session that holds them, and is at most one. It is answered here so that nothing stays open.
      const late = http.match(`${syncBase}/reserve`);
      expect(late.length).toBeLessThanOrEqual(1);
      for (const theirs of late) {
        expect(theirs.request.body).toEqual({ table: 'categories', count: POOL_BLOCK_SIZE });
        theirs.flush(block('user-b', 5000));
      }
      await cache.idle();
      await tick();

      const held = await store.poolAll();
      expect(held.every((item) => item.userId === 'user-b')).toBeTrue();
      expect(held.some((item) => item.id >= 1000 && item.id < 1000 + POOL_BLOCK_SIZE)).toBeFalse();
      expect(await levels('user-a')).toBe(0);
    });

    it('keeps what it holds when the server refuses (cap, offline)', async () => {
      await seed('user-a', ids(1, 3));
      pool = TestBed.inject(IdPoolService);

      (await leaving(`${syncBase}/reserve`)).flush({ code: 'SYNC060', message: 'cap', details: null, hint: null }, { status: 429, statusText: 'x' });
      await cache.idle();
      await pool.refreshLevels();

      expect(pool.levels()['categories']).toBe(3);
    });
  });
});
