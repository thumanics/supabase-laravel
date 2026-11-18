import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, TestRequest, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom, of } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RestRequest, RestResponse } from '../data-client/rest-types';
import { ConnectivityService } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { PullResponse, SWEEP_INTERVAL_MS, SWEEP_MAX_CHUNKS, SyncService } from './sync.service';
import { parseSyncState } from './sync-state';

const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

type Answer = PullResponse | { status: number; body?: unknown };
type Handler = (table: string, cursor: string | null, call: number) => Answer;
/** Answers a read of the Data API made by a sweep: the rows to return and the total the server announces. */
type RestHandler = (table: string, keys: string[]) => { rows: Record<string, unknown>[]; total?: number };

const page = (
  table: string,
  options: Partial<PullResponse> & {
    upserts?: Record<string, unknown>[];
    deleted?: string[];
    removed?: string[];
    sweep?: boolean;
  } = {}
): PullResponse => ({
  epoch: options.epoch ?? 'e1',
  resync: options.resync ?? false,
  reason: options.reason,
  mode: options.mode ?? 'changes',
  tables: {
    [table]: {
      primary_key: 'id',
      upserts: options.upserts ?? [],
      deleted: options.deleted ?? [],
      removed: options.removed ?? [],
      ...(options.sweep === undefined ? {} : { sweep: options.sweep })
    }
  },
  next_cursor: options.next_cursor === undefined ? 'cursor-next' : options.next_cursor,
  has_more: options.has_more ?? false
});

describe('SyncService', () => {
  let service: SyncService;
  let store: OfflineStore;
  let cache: OfflineCache;
  let http: HttpTestingController;
  let user: ReturnType<typeof signal<{ id: string } | null>>;
  let requests: { table: string; cursor: string | null }[];
  let calls: Record<string, number>;
  let sweeps: { table: string; filter: string; prefer: string | null; select: string | null }[];
  let visits: { table: string; keys: string[] }[];
  let stillVisible: (keys: string[]) => string[];

  const urlOf = (request: TestRequest) => ({
    table: request.request.params.get('tables') ?? '',
    cursor: request.request.params.get('cursor')
  });

  /** Answers every pull the service sends until its run ends. */
  const serve = async (handler: Handler, rest?: RestHandler): Promise<void> => {
    const run = service.syncAll();
    let done = false;
    void run.then(() => (done = true));
    while (!done) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))) {
        const { table, cursor } = urlOf(request);
        requests.push({ table, cursor });
        calls[table] = (calls[table] ?? 0) + 1;
        const answer = handler(table, cursor, calls[table]);
        if ('status' in answer) {
          request.flush(answer.body ?? { message: 'no' }, { status: answer.status, statusText: 'x' });
        } else {
          request.flush(answer);
        }
      }
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/visible') || candidate.url.includes('/sync/v1/visible?'))) {
        const table = request.request.params.get('table') ?? '';
        const keys = (request.request.params.get('keys') ?? '').split(',');
        visits.push({ table, keys });
        request.flush({ table, keys: stillVisible(keys) });
      }
      for (const request of http.match((candidate) => candidate.url.includes('/rest/v1/'))) {
        const table = decodeURIComponent(request.request.url.split('/rest/v1/')[1].split('?')[0]);
        const filter = request.request.params.get('id') ?? '';
        sweeps.push({ table, filter, prefer: request.request.headers.get('Prefer'), select: request.request.params.get('select') });
        const keys = filter.replace(/^in\.\(|\)$/g, '').split(',');
        const answer = rest?.(table, keys) ?? { rows: [] };
        request.flush(answer.rows, {
          headers: { 'Content-Range': `0-${Math.max(answer.rows.length - 1, 0)}/${answer.total ?? answer.rows.length}` }
        });
      }
      await tick();
    }
  };

  /** Quiet server: every table is empty and current. */
  const quiet: Handler = (table) => page(table);

  beforeEach(() => {
    requests = [];
    calls = {};
    sweeps = [];
    visits = [];
    stillVisible = (keys) => keys;
    user = signal<{ id: string } | null>(null);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OFFLINE_DB_NAME, useValue: `sync-spec-${Math.random().toString(36).slice(2)}` },
        { provide: AuthClient, useValue: { user, notifySignedOut: jasmine.createSpy('notifySignedOut') } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } }
      ]
    });
    service = TestBed.inject(SyncService);
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(async () => {
    window.dispatchEvent(new Event('online'));
    await cache.idle();
    await store.destroy();
  });

  const signIn = async (id = 'user-a') => {
    user.set({ id });
    await cache.bindUser(id);
  };

  /** Lets the service's own run (started by the sign-in effect) go through a quiet server first. */
  const settle = async () => {
    TestBed.tick();
    await serve(quiet);
    requests = [];
    calls = {};
  };

  it('copies a table page by page and calls it ready only when the replay is done', async () => {
    await signIn();
    await settle();
    await store.resetTable('countries', null);

    await serve((table, cursor, call) => {
      if (table !== 'countries') {
        return page(table);
      }
      if (call === 1) {
        expect(cursor).toBeNull();
        return page(table, { mode: 'snapshot', upserts: [{ id: 1 }, { id: 2 }], next_cursor: 'snap-1', has_more: true });
      }
      if (call === 2) {
        expect(cursor).toBe('snap-1');
        return page(table, { mode: 'snapshot', upserts: [{ id: 3 }], next_cursor: 'replay-0', has_more: true });
      }
      expect(cursor).toBe('replay-0');
      return page(table, { upserts: [{ id: 3, name: 'changed' }], next_cursor: 'cursor-final', has_more: false });
    });

    const state = parseSyncState(await store.getMeta('sync:countries'));
    expect(state).toEqual(jasmine.objectContaining({ epoch: 'e1', cursor: 'cursor-final', ready: true, primaryKey: 'id' }));
    expect((await store.listRows('countries')).map((r) => r.row)).toEqual([{ id: 1 }, { id: 2 }, { id: 3, name: 'changed' }]);
    expect(requests.filter((r) => r.table === 'countries').map((r) => r.cursor)).toEqual([null, 'snap-1', 'replay-0']);
  });

  it('is not ready while the snapshot is unfinished', async () => {
    await signIn();
    await settle();

    // The server stops answering after the first page of the snapshot.
    const run = service.syncAll('countries');
    let first = false;
    while (!first) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))) {
        request.flush(page('countries', { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'snap-1', has_more: true }));
        first = true;
      }
      await tick();
    }
    let stuck: TestRequest | null = null;
    while (stuck === null) {
      stuck = http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))[0] ?? null;
      await tick();
    }
    expect(stuck.request.params.get('cursor')).toBe('snap-1');
    stuck.flush({ message: 'down' }, { status: 503, statusText: 'x' });
    await run;

    const state = parseSyncState(await store.getMeta('sync:countries'));
    expect(state.ready).toBeFalse();
    expect(state.cursor).toBe('snap-1');
    expect(await store.countRows('countries')).toBe(1);
  });

  it('applies upserts, deletions and rows that left the visibility in one page', async () => {
    await signIn();
    await settle();
    await serve((table, _cursor, call) =>
      table === 'categories' && call === 1
        ? page(table, { mode: 'snapshot', upserts: [{ id: 1, name: 'a' }, { id: 2, name: 'b' }, { id: 3, name: 'c' }], next_cursor: 'r', has_more: true })
        : page(table, { next_cursor: 'k1' })
    );
    expect(await store.countRows('categories')).toBe(3);

    await serve((table, _cursor) =>
      table === 'categories'
        ? page(table, { upserts: [{ id: 1, name: 'a2' }, { id: 4, name: 'd' }], deleted: ['2'], removed: ['3', '99'], next_cursor: 'k2' })
        : page(table, { next_cursor: 'k1' })
    );

    expect((await store.listRows('categories')).map((r) => r.row)).toEqual([
      { id: 1, name: 'a2' },
      { id: 4, name: 'd' }
    ]);
    expect(parseSyncState(await store.getMeta('sync:categories')).cursor).toBe('k2');
    expect(requests.some((r) => r.table === 'categories' && r.cursor === 'k1')).toBeTrue();
  });

  it('wipes the table and starts again from a snapshot when the server says resync', async () => {
    await signIn();
    await settle();
    await serve((table, _cursor, call) =>
      table === 'menus' && call === 1
        ? page(table, { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'c0', has_more: true })
        : page(table, { next_cursor: 'c1' })
    );
    requests = [];
    calls = {};

    await serve((table, cursor, call) => {
      if (table !== 'menus') {
        return page(table);
      }
      if (call === 1) {
        expect(cursor).toBe('c1');
        return page(table, { resync: true, reason: 'epoch', mode: 'resync', epoch: 'e2', next_cursor: null });
      }
      expect(cursor).toBeNull();
      return page(table, { epoch: 'e2', mode: 'snapshot', upserts: [{ id: 7 }], next_cursor: 'c9', has_more: false });
    });

    expect((await store.listRows('menus')).map((r) => r.row)).toEqual([{ id: 7 }]);
    expect(parseSyncState(await store.getMeta('sync:menus')).epoch).toBe('e2');
  });

  it('drops the copy of a table whose answer carries another epoch than the copy', async () => {
    await signIn();
    await settle();
    await serve((table) => (table === 'roles' ? page(table, { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'c1' }) : page(table)));

    await serve((table, cursor) => {
      if (table !== 'roles') {
        return page(table);
      }
      return cursor === null
        ? page(table, { epoch: 'e9', mode: 'snapshot', upserts: [{ id: 5 }], next_cursor: 'n1' })
        : page(table, { epoch: 'e9', upserts: [{ id: 6 }], next_cursor: 'n2' });
    });

    expect((await store.listRows('roles')).map((r) => r.key)).toContain('5');
    expect((await store.listRows('roles')).map((r) => r.key)).not.toContain('1');
  });

  it('drops a page that arrives after a sign-out', async () => {
    await signIn();
    await settle();

    const run = service.syncAll('countries');
    let held: TestRequest | null = null;
    while (held === null) {
      held = http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))[0] ?? null;
      await tick();
    }

    user.set(null);
    await cache.onSignedOut();
    held.flush(page('countries', { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'c' }));
    await run;
    await cache.idle();

    expect(await store.countRows('countries')).toBe(0);
    expect(await store.getMeta('sync:countries')).toBeUndefined();
    expect(await store.getMeta('owner')).toBeUndefined();
  });

  it('drops a page that arrives after another user signed in', async () => {
    await signIn('user-a');
    await settle();

    const run = service.syncAll('countries');
    let held: TestRequest | null = null;
    while (held === null) {
      held = http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))[0] ?? null;
      await tick();
    }

    user.set({ id: 'user-b' });
    await cache.bindUser('user-b');
    held.flush(page('countries', { mode: 'snapshot', upserts: [{ id: 1, secret: 'of user a' }], next_cursor: 'c' }));
    // The new account gets its own pass, on a quiet server.
    await serve(quiet);
    await run;
    await cache.idle();

    expect(await store.countRows('countries')).toBe(0);
    expect(await store.getMeta('owner')).toBe('user-b');
  });

  it('clears the copies of the tables when the user changes', async () => {
    await signIn('user-a');
    await settle();
    await serve((table) => (table === 'countries' ? page(table, { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'c' }) : page(table)));
    expect(await store.countRows('countries')).toBe(1);

    await cache.bindUser('user-b');

    expect(await store.countRows('countries')).toBe(0);
    expect(await store.getMeta('sync:countries')).toBeUndefined();
  });

  it('keeps going when one table is refused, and says which', async () => {
    await signIn();
    await settle();

    await serve((table) => (table === 'roles' ? { status: 403 } : page(table, { mode: 'snapshot', upserts: [{ id: 1 }], next_cursor: 'c' })));

    const lines = Object.fromEntries(service.status().map((line) => [line.table, line]));
    expect(lines['roles'].error).toBe('HTTP 403');
    expect(lines['categories'].error).toBeNull();
    expect(lines['categories'].rows).toBe(1);
    expect(lines['countries'].lastPullAt).not.toBeNull();
  });

  it('does not call the server while offline, and pulls again when it comes back', async () => {
    await signIn();
    await settle();
    const connectivity = TestBed.inject(ConnectivityService);

    window.dispatchEvent(new Event('offline'));
    await service.syncAll();
    expect(http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))).toEqual([]);
    expect(connectivity.online()).toBeFalse();

    window.dispatchEvent(new Event('online'));
    TestBed.tick();
    const run = service.syncAll();
    let done = false;
    void run.then(() => (done = true));
    let asked = 0;
    while (!done) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))) {
        asked++;
        request.flush(page(urlOf(request).table));
      }
      await tick();
    }
    expect(asked).toBeGreaterThan(0);
  });

  describe('sweep of a table the application serves itself (the records of the modules)', () => {
    it('asks the sync endpoint which of ITS keys it still sees, never the Data API, and drops the others', async () => {
      await signIn();
      await settle();
      await store.applyPage('module_records', {
        upserts: [1, 2, 3].map((id) => ({ table: 'module_records', key: String(id), row: { id, module_id: 3, data__reference: `R${id}` } })),
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'c0', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false, lastSweepAt: Date.now() })
      });
      stillVisible = (keys) => keys.filter((key) => key !== '2');

      await serve((table) => (table === 'module_records' ? page(table, { sweep: true, next_cursor: 'c1' }) : page(table)));

      expect(visits).toEqual([{ table: 'module_records', keys: ['1', '2', '3'] }]);
      expect(sweeps).toEqual([]);
      expect((await store.listRows('module_records')).map((r) => r.key)).toEqual(['1', '3']);
      expect(parseSyncState(await store.getMeta('sync:module_records')).sweepPending).toBeFalse();
    });

    it('keeps a row the server still lists', async () => {
      await signIn();
      await settle();
      await store.applyPage('module_records', {
        upserts: [{ table: 'module_records', key: '1', row: { id: 1, module_id: 3 } }],
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'c0', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false, lastSweepAt: Date.now() })
      });
      stillVisible = () => ['1'];

      await serve((table) => (table === 'module_records' ? page(table, { sweep: true, next_cursor: 'c1' }) : page(table)));

      expect(await store.countRows('module_records')).toBe(1);
    });
  });

  describe('sweep of a row-scoped table', () => {
    const hold = async (ids: number[]) => {
      await signIn();
      await settle();
      await store.applyPage('countries', {
        upserts: ids.map((id) => ({ table: 'countries', key: String(id), row: { id } })),
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'c0', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false, lastSweepAt: Date.now() })
      });
    };
    const sweepAnswer = (table: string) => (table === 'countries' ? page(table, { sweep: true, next_cursor: 'c1' }) : page(table));

    it('checks the keys it holds against the Data API on the primary and drops the ones no longer returned', async () => {
      await hold([1, 2, 3]);

      await serve(
        (table) => sweepAnswer(table),
        (_table, keys) => ({ rows: keys.filter((key) => key !== '2').map((id) => ({ id: Number(id) })) })
      );

      expect((await store.listRows('countries')).map((r) => r.key)).toEqual(['1', '3']);
      expect(sweeps.length).toBe(1);
      expect(sweeps[0]).toEqual({ table: 'countries', filter: 'in.(1,2,3)', prefer: 'count=exact, read=primary', select: 'id' });
      const state = parseSyncState(await store.getMeta('sync:countries'));
      expect(state.sweepPending).toBeFalse();
      expect(state.cursor).toBe('c1');
    });

    it('sweeps in chunks, once per table per cycle', async () => {
      await hold(Array.from({ length: 450 }, (_, i) => i + 1));

      await serve(
        (table) => sweepAnswer(table),
        (_table, keys) => ({ rows: keys.filter((key) => key !== '5').map((id) => ({ id: Number(id) })) })
      );

      expect(sweeps.map((sweep) => sweep.filter.split(',').length)).toEqual([200, 200, 50]);
      expect(await store.countRows('countries')).toBe(449);
      expect((await store.listRows('countries')).some((r) => r.key === '5')).toBeFalse();
    });

    it('never takes a row cap of the server for a loss', async () => {
      await hold([1, 2, 3, 4]);

      // The server answers two rows at most, and says how many matched.
      await serve(
        (table) => sweepAnswer(table),
        (_table, keys) => ({ rows: keys.slice(0, 2).map((id) => ({ id: Number(id) })), total: keys.length })
      );

      expect((await store.listRows('countries')).map((r) => r.key)).toEqual(['1', '2', '3', '4']);
      expect(sweeps.length).toBeGreaterThan(1);
    });

    it('does not sweep when the table did not ask for it', async () => {
      await hold([1, 2]);

      await serve((table) => page(table, { next_cursor: 'c1' }));

      expect(sweeps).toEqual([]);
      expect(await store.countRows('countries')).toBe(2);
    });

    it('keeps the sweep owed when the Data API cannot be asked, and does it next cycle', async () => {
      await hold([1, 2]);
      const run = service.syncAll('countries');
      let blocked = false;
      while (!blocked) {
        for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))) {
          request.flush(page('countries', { sweep: true, next_cursor: 'c1' }));
        }
        for (const request of http.match((candidate) => candidate.url.includes('/rest/v1/'))) {
          request.flush({ message: 'down' }, { status: 503, statusText: 'x' });
          blocked = true;
        }
        await tick();
      }
      await run;
      expect(parseSyncState(await store.getMeta('sync:countries')).sweepPending).toBeTrue();
      expect(await store.countRows('countries')).toBe(2);

      await serve(
        (table) => page(table, { next_cursor: 'c2' }),
        (_table, keys) => ({ rows: keys.slice(1).map((id) => ({ id: Number(id) })) })
      );

      expect((await store.listRows('countries')).map((r) => r.key)).toEqual(['2']);
      expect(parseSyncState(await store.getMeta('sync:countries')).sweepPending).toBeFalse();
    });
  });

  describe('what the server says about the account (step 6)', () => {
    const forbidden = { status: 403, body: { code: '42501', details: null, hint: null, message: 'permission denied', reason: 'forbidden' } };
    const blocked = { status: 403, body: { code: '42501', details: '{"is_blocked":true}', hint: null, message: 'x', reason: 'blocked' } };

    const copy = async () => {
      await signIn();
      await settle();
      for (const table of ['countries', 'categories']) {
        await store.applyPage(table, {
          upserts: [{ table, key: '1', row: { id: 1 } }],
          remove: [],
          state: JSON.stringify({ epoch: 'e1', cursor: 'c0', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false, lastSweepAt: Date.now() })
        });
      }
    };

    it('a table that is no longer allowed leaves the device, says why in the line of the screen, and the other tables are still pulled', async () => {
      await copy();

      await serve((table) => (table === 'countries' ? forbidden : page(table, { next_cursor: 'c1' })));

      expect(await store.countRows('countries')).toBe(0);
      expect(await store.getMeta('sync:countries')).toBeUndefined();
      expect(service.status().find((line) => line.table === 'countries')?.error).toBe('forbidden');
      expect(await store.countRows('categories')).toBe(1);
      expect(parseSyncState(await store.getMeta('sync:categories')).cursor).toBe('c1');
      expect(requests.map((request) => request.table)).toContain('menus');
    });

    it('a blocked account: the copy is erased, no other table is asked, nothing is retried', async () => {
      await copy();

      await serve((table) => (table === 'countries' ? blocked : page(table, { next_cursor: 'c1' })));

      expect(requests.map((request) => request.table)).toEqual(['countries']);
      expect(await store.countRows('categories')).toBe(0);
      expect(await store.getMeta('owner')).toBeUndefined();
      expect(service.status().find((line) => line.table === 'countries')?.error).toBe('blocked');

      // A new run does nothing: the account is suspended until somebody signs in again.
      requests = [];
      await service.syncAll();
      http.expectNone((request) => request.url.endsWith('/sync/v1/pull'));
      expect(requests).toEqual([]);
    });
  });

  describe('visibility sweep (step 6)', () => {
    /** A copy of `ids` that is ready; `state` overrides the pull state. */
    const hold = async (ids: number[], state: Record<string, unknown> = {}) => {
      await signIn();
      await settle();
      await store.applyPage('countries', {
        upserts: ids.map((id) => ({ table: 'countries', key: String(id), row: { id } })),
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'c0', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false, visibility: 'row_scoped', lastSweepAt: Date.now(), ...state })
      });
    };
    const stateOf = async () => parseSyncState(await store.getMeta('sync:countries'));
    const flagged = (table: string) => (table === 'countries' ? page(table, { sweep: true, next_cursor: 'c1' }) : page(table));

    /** Runs a sync; `rest` answers each sweep request with rows or a status. */
    const serveRaw = async (handler: Handler, rest: (keys: string[], call: number) => Record<string, unknown>[] | { status: number }) => {
      const run = service.syncAll();
      let done = false;
      void run.then(() => (done = true));
      let call = 0;
      while (!done) {
        for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/pull'))) {
          const { table, cursor } = urlOf(request);
          requests.push({ table, cursor });
          calls[table] = (calls[table] ?? 0) + 1;
          request.flush(handler(table, cursor, calls[table]) as PullResponse);
        }
        for (const request of http.match((candidate) => candidate.url.includes('/rest/v1/'))) {
          const filter = request.request.params.get('id') ?? '';
          const keys = filter.replace(/^in\.\(|\)$/g, '').split(',');
          sweeps.push({ table: 'countries', filter, prefer: null, select: null });
          const answer = rest(keys, ++call);
          if ('status' in answer) {
            request.flush({ message: 'no' }, { status: answer.status, statusText: 'x' });
          } else {
            request.flush(answer, { headers: { 'Content-Range': `0-${Math.max(answer.length - 1, 0)}/${answer.length}` } });
          }
        }
        await tick();
      }
    };

    it('never drops an unsent optimistic creation, nor a row with a queued edit: they are not even asked about', async () => {
      await hold([1, 2, 3]);
      // A creation made offline with a reserved id (the server has never heard of it) and an edit of row 3.
      await store.poolAdd('user-a', 'countries', [9], Date.now() + 1e9);
      const created = await store.stageInsert({
        userId: 'user-a', table: 'countries', primaryKey: 'id', keyKind: 'int', uuid: 'x', values: { name: 'new' }, newId: 'n1', now: Date.now()
      });
      expect(created.kind).toBe('queued');
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '3', changes: { name: 'edited' }, newId: 'e3', now: Date.now() });

      // The server shows nothing at all: every key it is asked about is "gone".
      await serveRaw(flagged, () => []);

      expect(sweeps.map((sweep) => sweep.filter)).toEqual(['in.(1,2)']);
      expect((await store.listRows('countries')).map((row) => row.key).sort()).toEqual(['3', '9']);
      expect((await store.listOutbox('user-a')).map((entry) => entry.key).sort()).toEqual(['3', '9']);
      expect((await stateOf()).sweepPending).toBeFalse();
    });

    it('a conflict, or a change too old to be sent, no longer pins its row: the row goes with the server, the entry says so', async () => {
      await hold([1, 2, 3]);
      const now = Date.now();
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '1', changes: { name: 'mine' }, newId: 'c1', now });
      await store.settle('user-a', 'c1', { kind: 'conflict', server: { id: 1, name: 'theirs' } });
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '2', changes: { name: 'old' }, newId: 'o2', now: now - 46 * 24 * 3600 * 1000 });
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '3', changes: { name: 'fresh' }, newId: 'f3', now });

      // The account lost access to every row.
      await serveRaw(flagged, () => []);

      expect(sweeps.map((sweep) => sweep.filter)).toEqual(['in.(1,2)']);
      expect((await store.listRows('countries')).map((row) => row.key)).toEqual(['3']);
      const entries = await store.listOutbox('user-a');
      const conflict = entries.find((entry) => entry.id === 'c1');
      expect(conflict?.state).toBe('conflict');
      expect(conflict?.server).toBeNull();
      expect(conflict?.lastError?.code).toBe('gone');
      const stale = entries.find((entry) => entry.id === 'o2');
      expect(stale?.state).toBe('rejected');
      expect(stale?.lastError?.code).toBe('gone');
      expect(entries.find((entry) => entry.id === 'f3')?.state).toBe('pending');
    });

    it('a trim of the copy passes over only the rows a change is about to send', async () => {
      await hold([1, 2, 3]);
      const now = Date.now();
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '1', changes: { name: 'mine' }, newId: 'c1', now });
      await store.settle('user-a', 'c1', { kind: 'conflict', server: { id: 1 } });
      await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '3', changes: { name: 'fresh' }, newId: 'f3', now });

      expect(await store.evictTable('countries', '{}', now)).toBe(2);
      expect((await store.listRows('countries')).map((row) => row.key)).toEqual(['3']);
    });

    it('the store itself refuses to drop a row a change stands for, even when asked to', async () => {
      await hold([1]);
      await store.poolAdd('user-a', 'countries', [9], Date.now() + 1e9);
      await store.stageInsert({ userId: 'user-a', table: 'countries', primaryKey: 'id', keyKind: 'int', uuid: 'x', values: {}, newId: 'n1', now: Date.now() });

      await store.applyPage('countries', { upserts: [], remove: ['1', '9'], state: JSON.stringify(await stateOf()) }, 'user-a', { keepLive: true });

      expect((await store.listRows('countries')).map((row) => row.key)).toEqual(['9']);
    });

    it('resumes where it stopped after a refusal, a reload and a restart, without asking again about what it checked', async () => {
      const ids = Array.from({ length: 450 }, (_, i) => i + 1);
      await hold(ids);
      const sorted = ids.map(String).sort();

      // First run: the second chunk is refused (429).
      await serveRaw(flagged, (keys, call) => (call === 2 ? { status: 429 } : keys.filter((key) => key !== sorted[3]).map((id) => ({ id: Number(id) }))));

      let state = await stateOf();
      expect(state.sweepPending).toBeTrue();
      expect(state.sweepAfter).toBe(sorted[199]);
      expect(sweeps.length).toBe(2);
      expect((await store.listRows('countries')).some((row) => row.key === sorted[3])).toBeFalse();

      // A reload: a new service on the same database picks the owed sweep up (nothing says "sweep" any more).
      sweeps = [];
      await serveRaw((table) => page(table, { next_cursor: 'c2' }), (keys) => keys.map((id) => ({ id: Number(id) })));

      expect(sweeps.map((sweep) => sweep.filter.split(',').length)).toEqual([200, 50]);
      const again = sweeps.flatMap((sweep) => sweep.filter.replace(/^in\.\(|\)$/g, '').split(','));
      expect(again.every((key) => key > sorted[199])).toBeTrue();
      expect(again.length).toBe(250);
      state = await stateOf();
      expect(state.sweepPending).toBeFalse();
      expect(state.sweepAfter).toBeNull();
      expect(state.lastSweepAt).not.toBeNull();
    });

    it('goes on at the next run when a run reached its cap of requests', async () => {
      await hold(Array.from({ length: 2500 }, (_, i) => i + 1));

      await serveRaw(flagged, (keys) => keys.map((id) => ({ id: Number(id) })));
      expect(sweeps.length).toBe(SWEEP_MAX_CHUNKS);
      expect((await stateOf()).sweepPending).toBeTrue();

      sweeps = [];
      await serveRaw((table) => page(table, { next_cursor: 'c2' }), (keys) => keys.map((id) => ({ id: Number(id) })));
      expect(sweeps.length).toBe(3);
      expect((await stateOf()).sweepPending).toBeFalse();
    });

    it('starts again from the first key when a pull says keys left during a sweep', async () => {
      await hold([1, 2, 3], { sweepPending: true, sweepAfter: '2' });

      await serveRaw(flagged, (keys) => keys.map((id) => ({ id: Number(id) })));

      expect(sweeps[0].filter).toBe('in.(1,2,3)');
    });

    it('checks a row-scoped table every SWEEP_INTERVAL_MS even when nothing says keys left', async () => {
      await hold([1, 2], { lastSweepAt: Date.now() - SWEEP_INTERVAL_MS - 1000 });

      // Row 2 left the caller's view without any journal entry for the caller.
      await serveRaw((table) => page(table, { next_cursor: 'c1' }), (keys) => keys.filter((key) => key !== '2').map((id) => ({ id: Number(id) })));

      expect((await store.listRows('countries')).map((row) => row.key)).toEqual(['1']);
      expect((await stateOf()).lastSweepAt).toBeGreaterThan(Date.now() - 5000);
    });

    it('does not check again before the interval, and never checks a shared table', async () => {
      await hold([1, 2], { lastSweepAt: Date.now() - 1000 });
      await serveRaw((table) => page(table, { next_cursor: 'c1' }), () => []);
      expect(sweeps).toEqual([]);

      await store.applyPage('countries', {
        upserts: [],
        remove: [],
        state: JSON.stringify({ ...(await stateOf()), lastSweepAt: Date.now() - SWEEP_INTERVAL_MS - 1000 })
      });
      const shared = (table: string) => {
        const answer = page(table, { next_cursor: 'c2' });
        answer.tables[table].visibility = 'shared';
        return answer;
      };
      await serveRaw(shared, () => []);
      expect(sweeps).toEqual([]);
      expect((await store.listRows('countries')).length).toBe(2);
    });

    it('measures the interval with the server clock, not the device clock', async () => {
      await hold([1, 2], { lastSweepAt: Date.now() - 1000 });
      // The server says it is a day later than the device believes: the sweep is due.
      const later = new Date(Date.now() + 24 * 3600 * 1000).toISOString();
      await serveRaw(
        (table) => ({ ...page(table, { next_cursor: 'c1' }), server_time: later }),
        (keys) => keys.map((id) => ({ id: Number(id) }))
      );
      expect(sweeps.length).toBe(1);
    });
  });

  it('never inherits the pull state of the previous owner of the copy', async () => {
    await store.setMeta('owner', 'user-a');
    await store.applyPage('countries', {
      upserts: [{ table: 'countries', key: '1', row: { id: 1, secret: 'of user a' } }],
      remove: [],
      state: JSON.stringify({ epoch: 'e1', cursor: 'old-cursor', ready: true, primaryKey: 'id', lastPullAt: 5, sweepPending: false })
    });

    // Another account signs in; the owner switch of the cache has not run yet.
    user.set({ id: 'user-b' });
    TestBed.tick();
    await serve((table, _cursor, call) =>
      table === 'countries' && call === 1 ? page(table, { mode: 'snapshot', upserts: [{ id: 9 }], next_cursor: 'b1' }) : page(table)
    );

    expect(requests.find((r) => r.table === 'countries')?.cursor).toBeNull();
    expect((await store.listRows('countries')).map((r) => r.key)).toEqual(['9']);
    expect(await store.getMeta('owner')).toBe('user-b');
  });

  describe('reading the copy while offline', () => {
    const read = (table: string, query: string): RestRequest => ({ method: 'GET', table, query, headers: {} });
    const unreachable: RestResponse<unknown> = {
      data: null,
      error: { code: 'PT0', message: 'down', details: null, hint: null },
      count: null,
      status: 0
    };
    const ask = (request: RestRequest) => firstValueFrom(cache.execute(request, () => of(unreachable)));

    const copied = async () => {
      await signIn();
      await settle();
      await serve((table) =>
        table === 'categories'
          ? page(table, {
              mode: 'snapshot',
              upserts: [
                { id: 1, name: 'b' },
                { id: 2, name: 'a' },
                { id: 3, name: 'c' }
              ],
              next_cursor: 'c1'
            })
          : page(table)
      );
      // The snapshot's replay was the same answer: mark it complete.
      await serve((table) => page(table, { next_cursor: 'c2' }));
    };

    it('answers a simple query from the table copy', async () => {
      await copied();
      expect(parseSyncState(await store.getMeta('sync:categories')).ready).toBeTrue();
      window.dispatchEvent(new Event('offline'));

      const response = await ask(read('categories', 'select=id,name&id=gte.2&order=name.asc'));

      expect(response.error).toBeNull();
      expect(response.data).toEqual([
        { id: 2, name: 'a' },
        { id: 3, name: 'c' }
      ]);
      expect(response.fromCache?.fetchedAt).toBe(parseSyncState(await store.getMeta('sync:categories')).lastPullAt!);
    });

    it('sees a deletion that the pull applied', async () => {
      await copied();
      await serve((table) => (table === 'categories' ? page(table, { deleted: ['1'], next_cursor: 'c3' }) : page(table)));
      window.dispatchEvent(new Event('offline'));

      const response = await ask(read('categories', 'select=*'));

      expect((response.data as { id: number }[]).map((r) => r.id)).toEqual([2, 3]);
    });

    it('falls back to the per-query copy (here: none) for a query it cannot evaluate', async () => {
      await copied();
      window.dispatchEvent(new Event('offline'));

      const response = await ask(read('categories', 'name=ilike.a*'));

      expect(response.error?.code).toBe('OFFLINE_UNAVAILABLE');
    });

    it('does not answer from a table whose copy is not complete', async () => {
      await signIn();
      await settle();
      await store.applyPage('categories', {
        upserts: [{ table: 'categories', key: '1', row: { id: 1 } }],
        remove: [],
        state: JSON.stringify({ epoch: 'e1', cursor: 'snap', ready: false, primaryKey: 'id', lastPullAt: 5 })
      });
      window.dispatchEvent(new Event('offline'));

      const response = await ask(read('categories', 'select=*'));

      expect(response.error?.code).toBe('OFFLINE_UNAVAILABLE');
    });
  });
});
