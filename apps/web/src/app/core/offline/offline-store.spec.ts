import { TestBed } from '@angular/core/testing';
import { openDB } from 'idb';
import {
  CachedQuery,
  OFFLINE_DB_NAME,
  OFFLINE_DB_VERSION,
  OfflineStore,
  queryKey
} from './offline-store';

// Runs against the real IndexedDB of the browser (ChromeHeadless).
describe('OfflineStore', () => {
  let name: string;
  let store: OfflineStore;

  const entry = (table: string, query: string, extra: Partial<CachedQuery> = {}): CachedQuery => ({
    key: queryKey(table, query, {}),
    table,
    query,
    fetchedAt: 1000,
    rows: 2,
    bytes: 40,
    count: null,
    data: [{ id: 1 }, { id: 2 }],
    ...extra
  });

  beforeEach(() => {
    name = `offline-spec-${Math.random().toString(36).slice(2)}`;
    TestBed.configureTestingModule({ providers: [{ provide: OFFLINE_DB_NAME, useValue: name }] });
    store = TestBed.inject(OfflineStore);
  });

  afterEach(async () => {
    await store.destroy();
  });

  it('creates the versioned schema on first use', async () => {
    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
  });

  it('stores and reads back a query, and replaces it on a new put', async () => {
    await store.putQuery(entry('countries', 'select=*'));
    await store.putQuery(entry('countries', 'select=*', { fetchedAt: 5000 }));

    const read = await store.getQuery(queryKey('countries', 'select=*', {}));
    expect(read?.fetchedAt).toBe(5000);
    expect(read?.data).toEqual([{ id: 1 }, { id: 2 }]);
    expect((await store.listQueries()).length).toBe(1);
  });

  it('lists the queries of one table through the index', async () => {
    await store.putQuery(entry('countries', 'a=1'));
    await store.putQuery(entry('countries', 'a=2'));
    await store.putQuery(entry('menus', 'a=1'));

    expect((await store.listQueries('countries')).length).toBe(2);
    expect((await store.listQueries('menus')).length).toBe(1);
    expect((await store.listQueries()).length).toBe(3);
  });

  it('keeps the metadata when only the copy is cleared, drops both with clearAll', async () => {
    await store.putQuery(entry('countries', 'a=1'));
    await store.setMeta('owner', 'user-a');

    await store.clearCopy();
    expect(await store.listQueries()).toEqual([]);
    expect(await store.getMeta('owner')).toBe('user-a');

    await store.putQuery(entry('countries', 'a=1'));
    await store.clearAll();
    expect(await store.listQueries()).toEqual([]);
    expect(await store.getMeta('owner')).toBeUndefined();
  });

  it('stores HTTP answers, and clears them with the copy but keeps the metadata', async () => {
    await store.putResponse({ key: 'GET a', group: 'a', fetchedAt: 1, rows: 1, bytes: 2, body: { x: 1 } });
    await store.setMeta('owner', 'user-a');
    expect((await store.getResponse('GET a'))?.body).toEqual({ x: 1 });
    expect((await store.listResponses()).length).toBe(1);

    await store.clearCopy();
    expect(await store.listResponses()).toEqual([]);
    expect(await store.getMeta('owner')).toBe('user-a');
  });

  it('clearForNewOwner drops the copy and the owner but keeps the session snapshot', async () => {
    await store.putResponse({ key: 'GET a', group: 'a', fetchedAt: 1, rows: 1, bytes: 2, body: 1 });
    await store.putQuery(entry('countries', 'a=1'));
    await store.setMeta('owner', 'user-a');
    await store.setMeta('session', '{}');

    await store.clearForNewOwner();
    expect(await store.listResponses()).toEqual([]);
    expect(await store.listQueries()).toEqual([]);
    expect(await store.getMeta('owner')).toBeUndefined();
    expect(await store.getMeta('session')).toBe('{}');

    await store.clearAll();
    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('migrates a version 1 database without losing its queries', async () => {
    const old = await openDB(name, 1, {
      upgrade: (db) => {
        db.createObjectStore('meta');
        db.createObjectStore('queries', { keyPath: 'key' }).createIndex('by-table', 'table');
      }
    });
    await old.put('queries', entry('countries', 'a=1'));
    await old.put('meta', 'user-a', 'owner');
    old.close();

    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
    expect((await store.listQueries()).length).toBe(1);
    expect(await store.getMeta('owner')).toBe('user-a');
    expect(await store.listResponses()).toEqual([]);
  });

  describe('per-table copy', () => {
    const row = (table: string, id: number, title = 'a') => ({ table, key: String(id), row: { id, title } });

    it('applies a page atomically: upserts, removals and the state together', async () => {
      await store.applyPage('categories', { upserts: [row('categories', 1), row('categories', 2)], remove: [], state: '{"n":1}' });
      await store.applyPage('categories', { upserts: [row('categories', 2, 'b')], remove: ['1', '9'], state: '{"n":2}' });

      expect((await store.listRows('categories')).map((r) => r.row)).toEqual([{ id: 2, title: 'b' }]);
      expect(await store.getMeta('sync:categories')).toBe('{"n":2}');
      expect(await store.countRows('categories')).toBe(1);
    });

    it('keeps the rows of one table apart from another', async () => {
      await store.applyPage('categories', { upserts: [row('categories', 1)], remove: [], state: '{}' });
      await store.applyPage('menus', { upserts: [row('menus', 1)], remove: [], state: '{}' });

      expect(await store.countRows('categories')).toBe(1);
      await store.resetTable('categories', null);
      expect(await store.countRows('categories')).toBe(0);
      expect(await store.countRows('menus')).toBe(1);
      expect(await store.getMeta('sync:categories')).toBeUndefined();
      expect(await store.getMeta('sync:menus')).toBe('{}');
    });

    it('rolls a page back entirely when it fails', async () => {
      const bad = { table: 'categories', key: undefined as unknown as string, row: {} };
      await expectAsync(store.applyPage('categories', { upserts: [row('categories', 1), bad], remove: [], state: '{"x":1}' })).toBeRejected();

      expect(await store.countRows('categories')).toBe(0);
      expect(await store.getMeta('sync:categories')).toBeUndefined();
    });

    it('lists the pull state of every table', async () => {
      await store.applyPage('categories', { upserts: [], remove: [], state: '{"a":1}' });
      await store.setMeta('owner', 'user-a');

      expect(await store.listSyncState()).toEqual({ categories: '{"a":1}' });
    });

    it('is dropped by clearCopy, clearForNewOwner and clearAll, state included', async () => {
      for (const clear of ['clearCopy', 'clearForNewOwner', 'clearAll'] as const) {
        await store.applyPage('categories', { upserts: [row('categories', 1)], remove: [], state: '{}' });
        await store.setMeta('session', '{}');
        await store[clear]();
        expect(await store.countRows('categories')).toBe(0);
        expect(await store.getMeta('sync:categories')).toBeUndefined();
      }
    });

    it('migrates a version 2 database keeping its meta and adding the rows store', async () => {
      const old = await openDB(name, 2, {
        upgrade: (db) => {
          db.createObjectStore('meta');
          db.createObjectStore('queries', { keyPath: 'key' }).createIndex('by-table', 'table');
          db.createObjectStore('responses', { keyPath: 'key' }).createIndex('by-group', 'group');
        }
      });
      await old.put('meta', 'user-a', 'owner');
      old.close();

      expect(await store.version()).toBe(OFFLINE_DB_VERSION);
      expect(await store.getMeta('owner')).toBe('user-a');
      expect(await store.listRows('categories')).toEqual([]);
    });
  });

  it('keeps its data when reopened', async () => {
    await store.putQuery(entry('countries', 'a=1'));
    await store.setMeta('owner', 'user-a');
    await store.close();

    expect((await store.listQueries()).length).toBe(1);
    expect(await store.getMeta('owner')).toBe('user-a');
  });

  it('creates the meta, queries, responses, rows and outbox stores through the numbered migrations (and the pool of reserved ids)', async () => {
    await store.version();
    const raw = await openDB(name);
    expect(Array.from(raw.objectStoreNames).sort()).toEqual(['chat_channels', 'chat_messages', 'chat_queue', 'files', 'history', 'idpool', 'meta', 'outbox', 'queries', 'responses', 'rows', 'uploads']);
    raw.close();
  });

  it('migrates a version 6 database adding the file stores and keeping the outbox, the copy and the owner', async () => {
    const old = await openDB(name, 6, {
      upgrade: (db) => {
        db.createObjectStore('meta');
        db.createObjectStore('queries', { keyPath: 'key' }).createIndex('by-table', 'table');
        db.createObjectStore('responses', { keyPath: 'key' }).createIndex('by-group', 'group');
        db.createObjectStore('rows', { keyPath: ['table', 'key'] }).createIndex('by-table', 'table');
        const outbox = db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
        outbox.createIndex('by-id', 'id', { unique: true });
        outbox.createIndex('by-user', 'userId');
        db.createObjectStore('idpool', { keyPath: ['userId', 'table', 'id'] }).createIndex('by-user', 'userId');
        db.createObjectStore('history', { keyPath: 'seq', autoIncrement: true }).createIndex('by-user', 'userId');
      }
    });
    await old.put('meta', 'user-a', 'owner');
    await old.put('rows', { table: 'categories', key: '1', row: { id: 1 } });
    await old.add('outbox', { id: 'm1', userId: 'user-a', table: 'categories', key: '1', changes: { name: 'x' }, base: {}, createdAt: 1, attempts: 0, lastError: null, state: 'pending', server: null });
    old.close();

    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
    expect(await store.getMeta('owner')).toBe('user-a');
    expect((await store.listRows('categories')).length).toBe(1);
    expect((await store.listOutbox('user-a')).map((entry) => entry.id)).toEqual(['m1']);
    expect(await store.listUploads('user-a')).toEqual([]);
    expect(await store.listFiles('user-a')).toEqual([]);
  });

  it('migrates a version 7 database adding the chat stores and keeping the outbox, the files and the owner', async () => {
    const old = await openDB(name, 7, {
      upgrade: (db) => {
        db.createObjectStore('meta');
        db.createObjectStore('queries', { keyPath: 'key' }).createIndex('by-table', 'table');
        db.createObjectStore('responses', { keyPath: 'key' }).createIndex('by-group', 'group');
        db.createObjectStore('rows', { keyPath: ['table', 'key'] }).createIndex('by-table', 'table');
        const outbox = db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
        outbox.createIndex('by-id', 'id', { unique: true });
        outbox.createIndex('by-user', 'userId');
        db.createObjectStore('idpool', { keyPath: ['userId', 'table', 'id'] }).createIndex('by-user', 'userId');
        db.createObjectStore('history', { keyPath: 'seq', autoIncrement: true }).createIndex('by-user', 'userId');
        db.createObjectStore('uploads', { keyPath: 'id' }).createIndex('by-user', 'userId');
        db.createObjectStore('files', { keyPath: ['bucket', 'path'] }).createIndex('by-user', 'userId');
      }
    });
    await old.put('meta', 'user-a', 'owner');
    await old.add('outbox', { id: 'm1', userId: 'user-a', table: 'categories', key: '1', changes: { name: 'x' }, base: {}, createdAt: 1, attempts: 0, lastError: null, state: 'pending', server: null });
    old.close();

    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
    expect(await store.getMeta('owner')).toBe('user-a');
    expect((await store.listOutbox('user-a')).map((entry) => entry.id)).toEqual(['m1']);
    expect(await store.listChatChannels('user-a')).toEqual([]);
    expect(await store.listChatQueue('user-a')).toEqual([]);
  });

  it('migrates a version 3 database adding the outbox and keeping its rows', async () => {
    const old = await openDB(name, 3, {
      upgrade: (db) => {
        db.createObjectStore('meta');
        db.createObjectStore('queries', { keyPath: 'key' }).createIndex('by-table', 'table');
        db.createObjectStore('responses', { keyPath: 'key' }).createIndex('by-group', 'group');
        db.createObjectStore('rows', { keyPath: ['table', 'key'] }).createIndex('by-table', 'table');
      }
    });
    await old.put('rows', { table: 'categories', key: '1', row: { id: 1 } });
    old.close();

    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
    expect((await store.listRows('categories')).length).toBe(1);
    expect(await store.listOutbox('user-a')).toEqual([]);
  });

  it('keeps the outbox through every clear of the copy', async () => {
    await store.applyPage('categories', { upserts: [{ table: 'categories', key: '1', row: { id: 1, name: 'A' } }], remove: [], state: '{}' });
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { name: 'B' }, newId: 'a'.repeat(8) + '-0000-4000-8000-000000000000', now: Date.now() });

    for (const clear of ['clearCopy', 'clearForNewOwner', 'clearAll'] as const) {
      await store[clear]();
    }

    expect((await store.listOutbox('user-a')).length).toBe(1);
  });

  it('lays the waiting edits over the rows of a pulled page, in the same transaction', async () => {
    await store.applyPage('categories', { upserts: [{ table: 'categories', key: '1', row: { id: 1, name: 'A', icon: 'x' } }], remove: [], state: '{}' });
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { name: 'mine' }, newId: 'b'.repeat(8) + '-0000-4000-8000-000000000000', now: Date.now() });

    const page = { upserts: [{ table: 'categories', key: '1', row: { id: 1, name: 'server', icon: 'new' } }], remove: [], state: '{}' };
    await store.applyPage('categories', page, 'user-a');
    expect((await store.listRows('categories'))[0].row).toEqual({ id: 1, name: 'mine', icon: 'new' });

    // Another account's waiting edits are not laid over anybody else's pull.
    await store.applyPage('categories', page, 'user-b');
    expect((await store.listRows('categories'))[0].row).toEqual({ id: 1, name: 'server', icon: 'new' });
  });

  it('refuses to open (and deletes nothing) when a newer application left changes in its outbox', async () => {
    const future = await openDB(name, OFFLINE_DB_VERSION + 5, {
      upgrade: (db) => {
        db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
      }
    });
    await future.add('outbox', { id: 'x' });
    future.close();

    await expectAsync(store.version()).toBeRejected();

    const again = await openDB(name);
    expect(await again.count('outbox')).toBe(1);
    again.close();
  });

  it('starts again when the copy on the device was made by a newer application', async () => {
    const future = await openDB(name, OFFLINE_DB_VERSION + 5, {
      upgrade: (db) => {
        db.createObjectStore('queries', { keyPath: 'key' });
        db.createObjectStore('something-new');
      }
    });
    future.close();

    expect(await store.version()).toBe(OFFLINE_DB_VERSION);
    await store.putQuery(entry('countries', 'a=1'));
    expect((await store.listQueries()).length).toBe(1);
  });

  describe('queryKey', () => {
    it('distinguishes tables, queries and the headers that change the answer', () => {
      expect(queryKey('a', 'x=1', {})).not.toBe(queryKey('b', 'x=1', {}));
      expect(queryKey('a', 'x=1', {})).not.toBe(queryKey('a', 'x=2', {}));
      expect(queryKey('a', '', { Accept: 'application/vnd.pgrst.object+json' })).not.toBe(queryKey('a', '', {}));
    });

    it('ignores headers that do not change the answer and the case of header names', () => {
      expect(queryKey('a', '', { 'X-Other': '1' })).toBe(queryKey('a', '', {}));
      expect(queryKey('a', '', { Prefer: 'count=exact' })).toBe(queryKey('a', '', { prefer: 'count=exact' }));
    });
  });
});
