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

  it('keeps its data when reopened', async () => {
    await store.putQuery(entry('countries', 'a=1'));
    await store.setMeta('owner', 'user-a');
    await store.close();

    expect((await store.listQueries()).length).toBe(1);
    expect(await store.getMeta('owner')).toBe('user-a');
  });

  it('creates the meta, queries and responses stores through the numbered migrations', async () => {
    await store.version();
    const raw = await openDB(name);
    expect(Array.from(raw.objectStoreNames).sort()).toEqual(['meta', 'queries', 'responses']);
    raw.close();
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
