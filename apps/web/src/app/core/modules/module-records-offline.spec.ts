import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, TestRequest, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom, of, throwError } from 'rxjs';
import { AuthClient } from '../auth-client';
import { DATA_API_URL } from '../data-client/data-client.service';
import { AccountStateService } from '../offline/account-state.service';
import { IdPoolService } from '../offline/id-pool.service';
import { OfflineCache } from '../offline/offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from '../offline/offline-store';
import { OutboxService } from '../offline/outbox.service';
import { PushService } from '../offline/push.service';
import { SYNC_API_URL, SyncService } from '../offline/sync.service';
import { queryLocalRecords, rowOf, toColumns } from './module-local-query';
import { ModuleAccessService } from './module-access.service';
import { ModuleRecordsOffline, QueuedChange } from './module-records-offline.service';
import { ModuleRegistryService } from './module-registry.service';
import { ModuleDefinition } from './module.model';

const syncBase = 'http://api.test/sync/v1';
const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const FAR = Date.now() + 30 * 24 * 3600 * 1000;
const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

/** `GET /api/modules-manifest`, as `Module::toManifestArray` builds it. */
const invoices: ModuleDefinition = {
  id: 3,
  slug: 'invoices',
  label: 'Invoices',
  labelSingular: 'Invoice',
  description: null,
  icon: 'receipt',
  color: '#4f46e5',
  dataSource: 'managed',
  resource: null,
  fields: [
    { key: 'reference', label: 'Reference', type: 'text', required: true, unique: true, showInTable: true, order: 0 },
    { key: 'status', label: 'Status', type: 'select', required: false, showInTable: true, order: 1, options: [{ value: 'draft', label: 'Draft' }, { value: 'paid', label: 'Paid' }] },
    { key: 'amount', label: 'Amount', type: 'number', required: false, showInTable: true, order: 2, min: 0, max: 10000 },
    { key: 'tags', label: 'Tags', type: 'multiselect', required: false, showInTable: true, order: 3, options: [{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }] }
  ],
  actions: { create: true, edit: true, delete: true, deleteAll: false, show: true, search: true, export: false },
  roles: [],
  categoryId: null,
  menuOrder: 1,
  pageSize: 10,
  isEnabled: true,
  route: '/index/m/invoices',
  endpoint: '/modules/invoices/records',
  createdAt: '2026-11-18T09:00:00.000000Z',
  updatedAt: '2026-11-18T09:00:00.000000Z'
} as unknown as ModuleDefinition;

/** A row of `GET /sync/v1/pull?tables=module_records`, as `ModuleRecordsSource::render` builds it (flat). */
const flat = (id: number, data: Record<string, unknown>, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
  id,
  module_id: 3,
  created_by: 7,
  created_at: `2026-11-1${id % 9}T10:00:00.000000Z`,
  updated_at: '2026-11-18T10:00:00.000000Z',
  ...Object.fromEntries(Object.entries(data).map(([key, value]) => [`data__${key}`, value])),
  ...extra
});

describe('module records read from the local copy', () => {
  const rows = [
    flat(1, { reference: 'INV-1', status: 'draft', amount: 5, tags: ['a'] }),
    flat(2, { reference: 'INV-2', status: 'paid', amount: 20, tags: ['a', 'b'] }),
    flat(3, { reference: 'inv-3', status: 'paid', tags: [] }),
    flat(4, { reference: 'OTHER', amount: 1 }, { module_id: 9 })
  ];
  const query = (extra: Partial<Parameters<typeof queryLocalRecords>[2]> = {}) =>
    queryLocalRecords(rows, invoices, { page: 1, perPage: 10, ...extra });

  it('keeps only the records of the module and gives the flat rows the shared list reads', () => {
    const { data, total } = query();

    expect(total).toBe(3);
    expect(data.map((row) => row.id)).toEqual([3, 2, 1].sort((a, b) => b - a), 'newest first, then the highest id');
    expect(data.find((row) => row.id === 1)).toEqual(jasmine.objectContaining({ reference: 'INV-1', amount: 5, tags: ['a'] }));
  });

  it('filters on declared keys, whatever the spelling of the value, and ignores any other key', () => {
    expect(query({ filters: { status: 'paid' } }).data.map((row) => row.id).sort()).toEqual([2, 3]);
    expect(query({ filters: { amount: '5' } }).data.map((row) => row.id)).toEqual([1]);
    expect(query({ filters: { tags: 'b' } }).data.map((row) => row.id)).toEqual([2]);
    expect(query({ filters: { created_by: 7, module_id: 9, nope: 'x' } }).total).toBe(3);
  });

  it('searches the declared text fields only', () => {
    expect(query({ term: 'inv-' }).total).toBe(3);
    expect(query({ term: 'paid' }).data.map((row) => row.id).sort()).toEqual([2, 3]);
    expect(query({ term: '7' }).total).toBe(0);
  });

  it('sorts a declared key like PostgreSQL does: numbers as numbers, a missing value last when ascending, first when descending', () => {
    expect(query({ sort: 'amount', direction: 'asc' }).data.map((row) => row.id)).toEqual([1, 2, 3]);
    expect(query({ sort: 'amount', direction: 'desc' }).data.map((row) => row.id)).toEqual([3, 2, 1]);
    expect(query({ sort: 'created_at', direction: 'asc' }).data.length).toBe(3, 'an undeclared key is not a sort key');
  });

  it('pages', () => {
    const second = query({ page: 2, perPage: 2 });

    expect(second.total).toBe(3);
    expect(second.data.length).toBe(1);
  });

  it('builds the columns of a form model from the declared keys only', () => {
    expect(toColumns({ reference: 'R', amount: 3, stray: 'x' }, invoices.fields)).toEqual({
      data__reference: 'R',
      data__status: null,
      data__amount: 3,
      data__tags: null
    });
    expect(rowOf(rows[0], invoices)).toEqual(jasmine.objectContaining({ id: 1, reference: 'INV-1' }));
  });
});

describe('module records without a network', () => {
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let outbox: OutboxService;
  let service: ModuleRecordsOffline;
  let user: ReturnType<typeof signal<{ id: string | number } | null>>;
  let reload: jasmine.Spy;
  let manifest: ReturnType<typeof signal<ModuleDefinition[]>>;
  let confirmed: ReturnType<typeof signal<number>>;
  let status: ReturnType<typeof signal<{ table: string; rows: number; lastPullAt: number | null; cursor: string; ready: boolean }[]>>;

  const configure = () => {
    user = signal<{ id: string | number } | null>({ id: 'user-a' });
    reload = jasmine.createSpy('reload').and.callFake(() => of([invoices]));
    manifest = signal<ModuleDefinition[]>([]);
    confirmed = signal(0);
    status = signal([{ table: 'module_records', rows: 2, lastPullAt: 1, cursor: 'current', ready: true }]);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: 'http://api.test/rest/v1' },
        { provide: SYNC_API_URL, useValue: syncBase },
        {
          provide: AuthClient,
          useValue: {
            user,
            isAuthenticated: signal(true),
            offlineSession: signal(false),
            signOutPending: signal(false),
            notifySignedOut: jasmine.createSpy('notifySignedOut'),
            refreshSession: jasmine.createSpy('refreshSession').and.resolveTo({})
          }
        },
        { provide: SyncService, useValue: { syncAll: jasmine.createSpy('syncAll').and.resolveTo(), status } },
        { provide: ModuleRegistryService, useValue: { reload, modules: manifest, confirmed, snapshot: () => manifest() } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `modules-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    outbox = TestBed.inject(OutboxService);
    service = TestBed.inject(ModuleRecordsOffline);
  };

  const seed = async (userId = 'user-a', pool: number[] = [501, 502, 503], ready = true) => {
    await cache.bindUser(userId);
    await cache.commit(cache.captureOwner(), async () => {
      await store.applyPage('module_records', {
        upserts: [
          { table: 'module_records', key: '1', row: flat(1, { reference: 'INV-1', status: 'draft', amount: 5, tags: ['a'] }) },
          { table: 'module_records', key: '2', row: flat(2, { reference: 'INV-2', status: 'paid', amount: 20 }) }
        ],
        remove: [],
        state: ready ? READY : JSON.stringify({ epoch: 'e1', cursor: 'c', ready: false, primaryKey: 'id', lastPullAt: 1, sweepPending: false })
      });
      await store.poolAdd(userId, 'module_records', pool, FAR);
    });
  };

  const offline = () => window.dispatchEvent(new Event('offline'));
  const networkDown = () => throwError(() => ({ status: 0, error: null }));
  const never = () => throwError(() => new Error('the network must not be used'));
  const rowsOf = async () => Object.fromEntries((await store.listRows('module_records')).map((entry) => [entry.key, entry.row]));
  const queued = (answer: unknown): QueuedChange => answer as QueuedChange;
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

  beforeEach(configure);

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    http.verify();
    await store.destroy();
  });

  describe('reading', () => {
    it('reads the list from the copy offline, with the pagination the shared list expects', async () => {
      await seed();
      offline();

      const answer = await firstValueFrom(service.list(invoices, { page: 1, perPage: 10 }, never));

      expect((answer?.data as { id: number }[]).map((row) => row.id)).toEqual([2, 1]);
      expect(answer?.pagination?.total).toBe(2);
    });

    it('falls back on the copy when the network fails, and never on any other error', async () => {
      await seed();

      const fell = await firstValueFrom(service.list(invoices, { page: 1, perPage: 10 }, networkDown));
      expect((fell?.data as unknown[]).length).toBe(2);

      const refused = { status: 403, error: { message: 'You are not allowed to access this module.' } };
      await expectAsync(firstValueFrom(service.list(invoices, { page: 1, perPage: 10 }, () => throwError(() => refused)))).toBeRejectedWith(refused);
    });

    it('gives the error back when the copy is not complete: nothing is invented', async () => {
      await seed('user-a', [], false);
      offline();

      await expectAsync(firstValueFrom(service.list(invoices, { page: 1, perPage: 10 }, never))).toBeRejected();
    });

    it('never reads the copy of another user', async () => {
      user.set({ id: 'user-b' });
      await seed('user-b');
      user.set({ id: 'user-a' });
      await cache.bindUser('user-a');
      offline();

      await expectAsync(firstValueFrom(service.list(invoices, { page: 1, perPage: 10 }, never))).toBeRejected();
    });
  });

  describe('writing', () => {
    it('creates a record offline: the optimistic row is in the copy, the creation (with its module) is in the outbox', async () => {
      await seed();
      offline();

      const answer = await firstValueFrom(service.create(invoices, { reference: 'NEW', amount: 3, tags: ['b'] }, never));

      expect(queued(answer).queued).toBeTrue();
      const row = (await rowsOf())['501'];
      expect(row).toEqual(jasmine.objectContaining({ id: 501, module_id: 3, data__reference: 'NEW', data__amount: 3, data__tags: ['b'] }));
      const [entry] = await store.listOutbox('user-a');
      expect(entry).toEqual(jasmine.objectContaining({ kind: 'insert', table: 'module_records', key: '501', scope: 'invoices', state: 'pending' }));
      expect(entry.changes).toEqual({ data__reference: 'NEW', data__amount: 3, data__tags: ['b'] }, 'only the values that are there: no null for every field of the module');
      expect((await store.poolLevels('user-a', Date.now()))['module_records']).toBe(2);
    });

    it('says why when no reserved id is left, and creates nothing', async () => {
      await seed('user-a', []);
      offline();

      await expectAsync(firstValueFrom(service.create(invoices, { reference: 'NEW' }, never))).toBeRejected();
      expect(Object.keys(await rowsOf()).length).toBe(2);
      expect((await store.listOutbox('user-a')).length).toBe(0);
    });

    it('edits a record: only the keys that changed are queued, each with the value the device had', async () => {
      await seed();
      offline();

      await firstValueFrom(service.update(invoices, rowOf(flat(1, {}), invoices), { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));

      const [entry] = await store.listOutbox('user-a');
      expect(entry.kind ?? 'update').toBe('update');
      expect(entry.changes).toEqual({ data__amount: 6 });
      expect(entry.base).toEqual({ data__amount: 5 });
      expect((await rowsOf())['1']['data__amount']).toBe(6);
    });

    it('a second edit of the record joins the first one and keeps its original base', async () => {
      await seed();
      offline();
      const row = rowOf(flat(1, {}), invoices);

      await firstValueFrom(service.update(invoices, row, { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));
      await firstValueFrom(service.update(invoices, row, { reference: 'INV-1', status: 'paid', amount: 7, tags: ['a'] }, never));

      const entries = await store.listOutbox('user-a');
      expect(entries.length).toBe(1);
      expect(entries[0].changes).toEqual({ data__amount: 7, data__status: 'paid' });
      expect(entries[0].base).toEqual({ data__amount: 5, data__status: 'draft' });
    });

    it('a record created and deleted before anything is sent leaves no trace', async () => {
      await seed();
      offline();

      await firstValueFrom(service.create(invoices, { reference: 'GONE' }, never));
      await firstValueFrom(service.remove(['501'], never));

      expect((await store.listOutbox('user-a')).length).toBe(0);
      expect((await rowsOf())['501']).toBeUndefined();
    });

    it('deletes a record: it leaves the copy and a deletion carrying what the device knew waits', async () => {
      await seed();
      offline();

      await firstValueFrom(service.remove(['2'], never));

      expect((await rowsOf())['2']).toBeUndefined();
      const [entry] = await store.listOutbox('user-a');
      expect(entry).toEqual(jasmine.objectContaining({ kind: 'delete', table: 'module_records', key: '2' }));
      expect(entry.base).toEqual(jasmine.objectContaining({ data__reference: 'INV-2', data__amount: 20 }));
    });

    it('online, goes to the network; a network failure queues it; any other answer is the server\'s and is not queued', async () => {
      await seed();
      const sentOnline = await firstValueFrom(service.create(invoices, { reference: 'A' }, () => of({ message: 'created' })));
      expect(sentOnline).toEqual({ message: 'created' });
      expect((await store.listOutbox('user-a')).length).toBe(0);

      const fell = await firstValueFrom(service.create(invoices, { reference: 'B' }, networkDown));
      expect(queued(fell).queued).toBeTrue();
      expect((await store.listOutbox('user-a')).length).toBe(1);

      const refused = { status: 422, error: { message: 'invalid' } };
      await expectAsync(firstValueFrom(service.create(invoices, { reference: 'C' }, () => throwError(() => refused)))).toBeRejectedWith(refused);
      expect((await store.listOutbox('user-a')).length).toBe(1);
    });

    it('online, an edit of a record that already waits goes behind it instead of overtaking it', async () => {
      await seed();
      offline();
      const row = rowOf(flat(1, {}), invoices);
      await firstValueFrom(service.update(invoices, row, { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));
      window.dispatchEvent(new Event('online'));

      const answer = await firstValueFrom(service.update(invoices, row, { reference: 'INV-1', status: 'draft', amount: 8, tags: ['a'] }, never));

      expect(queued(answer).queued).toBeTrue();
      expect((await store.listOutbox('user-a'))[0].changes).toEqual({ data__amount: 8 });
    });
  });

  describe('sending', () => {
    let push: PushService;

    const sendBatch = async (answer: (wire: Record<string, unknown>[]) => unknown) => {
      push = TestBed.inject(PushService);
      const run = push.sendNow();
      const request = await leaving(`${syncBase}/push`);
      const body = request.request.body as { user: string; mutations: Record<string, unknown>[] };
      request.flush({ results: answer(body.mutations), server_time: new Date().toISOString() });
      await run;
      return body;
    };

    it('sends a creation with its module and the columns of the document, lists included, as one mutation', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW', amount: 3, tags: ['a', 'b'] }, never));
      window.dispatchEvent(new Event('online'));

      const body = await sendBatch((wire) => wire.map((mutation) => ({ id: mutation['id'], status: 'applied', row: flat(501, { reference: 'NEW', amount: 3, tags: ['a', 'b'] }) })));

      expect(body.user).toBe('user-a');
      expect(body.mutations.length).toBe(1);
      expect(body.mutations[0]).toEqual(
        jasmine.objectContaining({ kind: 'insert', table: 'module_records', key: '501', scope: 'invoices', values: { data__reference: 'NEW', data__amount: 3, data__tags: ['a', 'b'] } })
      );
      expect(reload).toHaveBeenCalled();
      expect((await store.listOutbox('user-a')).length).toBe(0);
      expect((await rowsOf())['501']['data__tags']).toEqual(['a', 'b']);
    });

    it('refreshes the manifest first, and refuses here, with the reason, a creation for a module that is gone', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW' }, never));
      window.dispatchEvent(new Event('online'));
      // The module was deleted (and another one exists): the server lists only the other.
      reload.and.callFake(() => of([{ ...invoices, id: 4, slug: 'other' }]));

      push = TestBed.inject(PushService);
      await push.sendNow();

      http.expectNone(`${syncBase}/push`);
      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('rejected');
      expect(entry.lastError?.code).toBe('module_unavailable');
      expect((await rowsOf())['501']).toBeUndefined('the optimistic record is rolled back');
    });

    it('a merged answer keeps what the server wrote and leaves the conflicting KEY for the person', async () => {
      await seed();
      offline();
      await firstValueFrom(service.update(invoices, rowOf(flat(1, {}), invoices), { reference: 'INV-1-edited', status: 'draft', amount: 6, tags: ['a'] }, never));
      window.dispatchEvent(new Event('online'));

      await sendBatch((wire) =>
        wire.map((mutation) => ({
          id: mutation['id'],
          status: 'merged',
          applied: ['data__reference'],
          unchanged: [],
          conflicts: { data__amount: { mine: 6, server: 9, exposed: true } },
          row: flat(1, { reference: 'INV-1-edited', status: 'draft', amount: 9, tags: ['a'] })
        }))
      );

      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('conflict');
      expect(Object.keys(entry.changes)).toEqual(['data__amount']);
      expect(entry.server).toEqual(jasmine.objectContaining({ data__amount: 9 }));
    });
  });

  describe('what tells an open list to reload', () => {
    const settle = async () => {
      const [entry] = await store.listOutbox('user-a');
      await cache.commit(cache.captureOwner(), async () => {
        await store.settle('user-a', entry.id, { kind: 'applied', row: flat(Number(entry.key), { reference: 'SERVER' }) });
      });
      await outbox.refresh();
      TestBed.tick();
    };

    it('moves when the outbox settles an entry of the records (applied, merged, conflict or rejected alike)', async () => {
      await seed();
      offline();
      await firstValueFrom(service.update(invoices, rowOf(flat(1, {}), invoices), { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));
      await outbox.refresh();
      TestBed.tick();
      const before = service.changes();

      await settle();

      expect(service.changes()).toBeGreaterThan(before);
    });

    it('moves when a pull changes the local copy of the records', async () => {
      await seed();
      TestBed.tick();
      const before = service.changes();

      status.set([{ table: 'module_records', rows: 3, lastPullAt: 2, cursor: 'current', ready: true }]);
      TestBed.tick();

      expect(service.changes()).toBe(before + 1);
    });

    it('does not move for another table, nor for the first reading of a signal', async () => {
      await seed();
      TestBed.tick();
      const before = service.changes();

      status.set([{ table: 'module_records', rows: 2, lastPullAt: 1, cursor: 'current', ready: true }]);
      TestBed.tick();

      expect(service.changes()).toBe(before);
    });

    it('moves when the device goes from offline to online, and only then', async () => {
      await seed();
      TestBed.tick();
      const before = service.changes();

      offline();
      TestBed.tick();
      expect(service.changes()).toBe(before);

      window.dispatchEvent(new Event('online'));
      TestBed.tick();
      expect(service.changes()).toBe(before + 1);
    });
  });

  describe('the reserved ids', () => {
    it('are asked for the records of the modules only by an account that has a module it may create records in', () => {
      const pool = TestBed.inject(IdPoolService);

      expect(pool.tables()).not.toContain('module_records');

      manifest.set([invoices]);
      expect(pool.tables()).toContain('module_records');

      manifest.set([{ ...invoices, actions: { ...invoices.actions, create: false } }]);
      expect(pool.tables()).not.toContain('module_records');

      manifest.set([{ ...invoices, isEnabled: false }]);
      expect(pool.tables()).not.toContain('module_records');
    });
  });

  describe('a module with many fields', () => {
    const wide = (count: number): ModuleDefinition => ({
      ...invoices,
      fields: Array.from({ length: count }, (_, index) => ({
        key: `f${index + 1}`,
        label: `F${index + 1}`,
        type: 'text',
        required: false,
        showInTable: true,
        order: index
      }))
    }) as unknown as ModuleDefinition;

    it('creates a record of 31 fields offline: every value that is there is one column of the creation, and nothing more', async () => {
      await seed();
      offline();
      const module = wide(100);
      const model: Record<string, unknown> = {};
      for (let i = 1; i <= 31; i++) {
        model[`f${i}`] = `v${i}`;
      }

      await firstValueFrom(service.create(module, model, never));

      const [entry] = await store.listOutbox('user-a');
      expect(Object.keys(entry.changes).length).toBe(31);
      expect(entry.changes['data__f31']).toBe('v31');
      expect(Object.keys(entry.changes).includes('data__f32')).toBeFalse();
    });
  });

  describe('a deletion', () => {
    it('carries the document columns only, a multi-select as the list it is (a record changed on the server is a conflict, not deleted blindly)', async () => {
      await seed();
      offline();

      await firstValueFrom(service.remove(['1'], never));

      const [entry] = await store.listOutbox('user-a');
      expect(entry.base).toEqual({ data__reference: 'INV-1', data__status: 'draft', data__amount: 5, data__tags: ['a'] });
    });
  });

  describe('the list online with changes still queued', () => {
    const serverPage = (rows: Record<string, unknown>[], total = rows.length) => ({
      data: rows,
      pagination: { current_page: 1, per_page: 10, total },
      meta: { current_page: 1, per_page: 10, total }
    });
    const listOf = (rows: Record<string, unknown>[], extra: Partial<Parameters<ModuleRecordsOffline['list']>[1]> = {}) =>
      firstValueFrom(service.list(invoices, { page: 1, perPage: 10, ...extra }, () => of(serverPage(rows) as never)));
    const server = [
      { id: 2, reference: 'INV-2', status: 'paid', amount: 20 },
      { id: 1, reference: 'INV-1', status: 'draft', amount: 5, tags: ['a'] }
    ];

    it('shows a record created offline, first, and counts it, until it is sent', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW', amount: 3 }, never));
      window.dispatchEvent(new Event('online'));

      const answer = await listOf(server);

      expect((answer?.data as { id: number }[]).map((row) => row.id)).toEqual([501, 2, 1]);
      expect(answer?.pagination?.total).toBe(3);
      expect(((answer?.data as unknown) as { reference: string }[])[0].reference).toBe('NEW');
    });

    it('does not show it on a search it does not match, nor on another page', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW' }, never));
      window.dispatchEvent(new Event('online'));

      expect(((await listOf(server, { term: 'INV' }))?.data as unknown[]).length).toBe(2);
      expect(((await listOf(server, { page: 2 }))?.data as unknown[]).length).toBe(2);
    });

    it('shows the edited values and takes a deleted record out', async () => {
      await seed();
      offline();
      await firstValueFrom(service.update(invoices, rowOf(flat(1, {}), invoices), { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));
      await firstValueFrom(service.remove(['2'], never));
      window.dispatchEvent(new Event('online'));

      const answer = await listOf(server);

      const rows = answer?.data as { id: number; amount: number }[];
      expect(rows.map((row) => row.id)).toEqual([1]);
      expect(rows[0].amount).toBe(6);
      expect(answer?.pagination?.total).toBe(1);
    });

    it('leaves the server\'s page alone when nothing waits', async () => {
      await seed();

      const answer = await listOf(server);

      expect((answer?.data as unknown[]).length).toBe(2);
      expect(answer?.pagination?.total).toBe(2);
    });
  });

  describe('a module that is no longer open to the account', () => {
    const otherModule = { ...invoices, id: 9, slug: 'closed' } as ModuleDefinition;

    const seedTwoModules = async () => {
      await seed();
      await cache.commit(cache.captureOwner(), async () => {
        await store.applyPage('module_records', {
          upserts: [{ table: 'module_records', key: '9', row: flat(9, { reference: 'SECRET' }, { module_id: 9 }) }],
          remove: [],
          state: READY
        });
      });
    };

    it('loses its records at once when the manifest no longer lists it, with what was queued on them refused, and a check owed', async () => {
      await seedTwoModules();
      offline();
      await firstValueFrom(service.update(otherModule, rowOf(flat(9, {}), otherModule), { reference: 'CHANGED' }, never));
      const access = TestBed.inject(ModuleAccessService);

      const removed = await access.apply([invoices]);

      expect(removed).toBe(1);
      const rows = await rowsOf();
      expect(rows['9']).toBeUndefined();
      expect(rows['1']).toBeDefined('the modules still open keep their records');
      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('rejected');
      expect(entry.lastError?.code).toBe('module_unavailable');
      const state = JSON.parse((await store.getMeta('sync:module_records')) as string);
      expect(state.sweepPending).toBeTrue();
    });

    it('does the same for a module that is disabled', async () => {
      await seedTwoModules();

      expect(await TestBed.inject(ModuleAccessService).apply([invoices, { ...otherModule, isEnabled: false }])).toBe(1);
      expect((await rowsOf())['9']).toBeUndefined();
    });

    it('does nothing for a manifest the server did not answer: a failed load closes nothing', async () => {
      await seedTwoModules();
      TestBed.inject(ModuleAccessService);
      manifest.set([]);

      TestBed.tick();
      await tick();

      expect((await rowsOf())['9']).toBeDefined();
    });

    it('follows the manifest the server answers', async () => {
      await seedTwoModules();
      TestBed.inject(ModuleAccessService);
      manifest.set([invoices]);
      confirmed.set(1);

      TestBed.tick();
      for (let i = 0; i < 50 && (await rowsOf())['9'] !== undefined; i++) {
        await tick();
      }

      expect((await rowsOf())['9']).toBeUndefined();
      expect((await rowsOf())['1']).toBeDefined();
    });

    it('never touches the copy of another user', async () => {
      await seedTwoModules();
      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');

      expect(await TestBed.inject(ModuleAccessService).apply([invoices])).toBe(0);
    });
  });

  describe('a batch the server refuses whole', () => {
    it('is split and sent one change at a time: the offender is refused alone, the valid changes (of any table) stay and go', async () => {
      await seed();
      offline();
      const row1 = rowOf(flat(1, {}), invoices);
      const row2 = rowOf(flat(2, {}), invoices);
      await firstValueFrom(service.update(invoices, row1, { reference: 'INV-1', status: 'draft', amount: 6, tags: ['a'] }, never));
      await firstValueFrom(service.update(invoices, row2, { reference: 'INV-2', status: 'paid', amount: 21 }, never));
      await firstValueFrom(service.create(invoices, { reference: 'NEW' }, never));
      window.dispatchEvent(new Event('online'));

      const sizes: number[] = [];
      const push = TestBed.inject(PushService);
      const run = push.sendNow();
      let done = false;
      void run.then(() => (done = true));
      while (!done) {
        for (const request of http.match(`${syncBase}/push`)) {
          const mutations = (request.request.body as { mutations: { id: string; key: string }[] }).mutations;
          sizes.push(mutations.length);
          if (mutations.length > 1 || mutations[0].key === '2') {
            request.flush({ code: 'SYNC033', message: 'Too many columns.', details: null, hint: null }, { status: 413, statusText: 'Too Large' });
          } else {
            request.flush({ results: mutations.map((mutation) => ({ id: mutation.id, status: 'applied', row: flat(Number(mutation.key), { reference: 'ok' }) })), server_time: new Date().toISOString() });
          }
        }
        await tick();
      }

      expect(sizes[0]).toBe(3);
      expect(sizes.slice(1).every((size) => size === 1)).toBeTrue();
      const entries = await store.listOutbox('user-a');
      expect(entries.map((entry) => [entry.key, entry.state])).toEqual([['2', 'rejected']]);
      expect(entries[0].lastError?.code).toBe('SYNC033');
    });
  });

  describe('what is left on the device', () => {
    it('a sign-out takes the records and the reserved ids away and keeps only the queue, bound to its user', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW' }, never));

      await cache.onSignedOut();

      expect((await store.listRows('module_records')).length).toBe(0);
      expect((await store.poolAll()).length).toBe(0);
      const kept = await store.listOutbox('user-a');
      expect(kept.length).toBe(1);
      expect(kept[0].userId).toBe('user-a');
      expect(await store.listOutbox('user-b')).toEqual([]);
    });

    it('a suspended account leaves nothing at all', async () => {
      await seed();
      offline();
      await firstValueFrom(service.create(invoices, { reference: 'NEW' }, never));

      await TestBed.inject(AccountStateService).suspend('banned', '2030-01-01T00:00:00Z');

      expect((await store.listRows('module_records')).length).toBe(0);
      expect(await store.listOutbox('user-a')).toEqual([]);
      expect(await outbox.entries()).toEqual([]);
    });
  });
});
