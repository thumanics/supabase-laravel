import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { DATA_API_URL, DataClient } from '../data-client/data-client.service';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { OutboxService } from './outbox.service';

const base = 'http://api.test/rest/v1';
const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });

// The queue of the edits made without a network, as the pages reach it: through DataClient.
describe('OutboxService', () => {
  let db: DataClient;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let outbox: OutboxService;
  let user: ReturnType<typeof signal<{ id: string | number } | null>>;

  const seed = async (userId = 'user-a') => {
    await cache.bindUser(userId);
    await cache.commit(cache.captureOwner(), () =>
      store.applyPage('categories', {
        upserts: [
          { table: 'categories', key: '1', row: { id: 1, name: 'A', icon: 'x', order: 1 } },
          { table: 'categories', key: '2', row: { id: 2, name: 'B', icon: 'y', order: 2 } }
        ],
        remove: [],
        state: READY
      })
    );
  };

  /** The request that left for `url`: it leaves after a read of the store, so wait for it. */
  const leaving = async (url: string) => {
    for (let i = 0; i < 100; i++) {
      const [request] = http.match(url);
      if (request !== undefined) {
        return request;
      }
      await new Promise<void>((resolve) => setTimeout(resolve));
    }
    throw new Error(`nothing was sent to ${url}`);
  };

  const rowsOf = async () => Object.fromEntries((await store.listRows('categories')).map((entry) => [entry.key, entry.row]));
  const edit = (id: number, values: Record<string, unknown>) => firstValueFrom(db.from('categories').update(values as never).eq('id', id).select());

  beforeEach(() => {
    user = signal<{ id: string | number } | null>({ id: 'user-a' });
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: base },
        { provide: AuthClient, useValue: { user } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `outbox-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    db = TestBed.inject(DataClient);
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    outbox = TestBed.inject(OutboxService);
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    http.verify();
    await store.destroy();
  });

  it('queues the update of a row offline: success-shaped answer flagged queued, copy updated, nothing sent', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));

    const answer = await edit(1, { name: 'A2' });

    http.expectNone((request) => request.url.startsWith(base));
    expect(answer.error).toBeNull();
    expect(answer.queued).toBeTrue();
    expect(answer.data).toEqual([{ id: 1, name: 'A2', icon: 'x', order: 1 } as never]);
    expect((await rowsOf())['1']['name']).toBe('A2');
    const entries = await store.listOutbox('user-a');
    expect(entries.length).toBe(1);
    expect(entries[0]).toEqual(
      jasmine.objectContaining({ table: 'categories', key: '1', changes: { name: 'A2' }, base: { name: 'A' }, state: 'pending', userId: 'user-a' })
    );
    expect(entries[0].id).toMatch(/^[0-9a-f-]{36}$/);
    expect(outbox.pending().length).toBe(1);
  });

  it('queues the update when the request fails on the network, and not when the server answers', async () => {
    await seed();

    const lost = edit(1, { name: 'A2' });
    (await leaving(`${base}/categories?id=eq.1&select=*`)).error(new ProgressEvent('error'), { status: 0 });
    expect((await lost).queued).toBeTrue();

    const refused = edit(2, { name: '' });
    (await leaving(`${base}/categories?id=eq.2&select=*`)).flush({ code: 'PT422', message: 'no', details: null, hint: null }, { status: 422, statusText: 'x' });
    const answer = await refused;
    expect(answer.error?.code).toBe('PT422');
    expect(answer.queued).toBeUndefined();
    expect((await store.listOutbox('user-a')).map((entry) => entry.key)).toEqual(['1']);
  });

  it('goes straight to the network when online and nothing waits for the row', async () => {
    await seed();

    const sent = edit(1, { name: 'A2' });
    (await leaving(`${base}/categories?id=eq.1&select=*`)).flush([{ id: 1, name: 'A2' }]);

    expect((await sent).queued).toBeUndefined();
    expect(await store.listOutbox('user-a')).toEqual([]);
  });

  it('puts an edit behind the one that waits for the same row, even online (order)', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));
    await edit(1, { name: 'A2' });
    window.dispatchEvent(new Event('online'));

    const second = await edit(1, { icon: 'z' });

    http.expectNone((request) => request.url.startsWith(base));
    expect(second.queued).toBeTrue();
    expect((await store.listOutbox('user-a')).length).toBe(1);
  });

  it('coalesces several edits of a row into one mutation and keeps the ORIGINAL base', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));

    await edit(1, { name: 'A2' });
    await edit(1, { name: 'A3', icon: 'z' });
    await edit(1, { order: 9 });

    const [entry, ...rest] = await store.listOutbox('user-a');
    expect(rest).toEqual([]);
    expect(entry.changes).toEqual({ name: 'A3', icon: 'z', order: 9 });
    expect(entry.base).toEqual({ name: 'A', icon: 'x', order: 1 });
    expect((await rowsOf())['1']).toEqual({ id: 1, name: 'A3', icon: 'z', order: 9 });
  });

  it('drops the mutation when the edits put the row back where it started', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));

    await edit(1, { name: 'A2' });
    const back = await edit(1, { name: 'A' });

    expect(back.error).toBeNull();
    expect(await store.listOutbox('user-a')).toEqual([]);
  });

  it('starts a new mutation for an edit made while the first one is being sent', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));
    await edit(1, { name: 'A2' });
    await store.takeBatch('user-a', 10);

    await edit(1, { icon: 'z' });

    const entries = await store.listOutbox('user-a');
    expect(entries.map((entry) => entry.state)).toEqual(['sending', 'pending']);
    expect(entries[1].base).toEqual({ icon: 'x' });
  });

  it('still fails fast for every other write, and for a row or a table it cannot compare with', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));

    const upsert = await firstValueFrom(db.from('categories').upsert({ name: 'x' } as never));
    const remove = await firstValueFrom(db.from('categories').delete().eq('id', 99));
    const removeMany = await firstValueFrom(db.from('categories').delete().gt('id', 0));
    const many = await firstValueFrom(db.from('categories').update({ name: 'x' } as never).gt('id', 0));
    const otherTable = await firstValueFrom(db.from('countries').update({ name: 'x' } as never).eq('id', 1));
    const unknownRow = await edit(99, { name: 'x' });

    for (const answer of [upsert, remove, removeMany, many, otherTable, unknownRow]) {
      expect(answer.status).toBe(0);
      expect(answer.error?.message).toBe('offline.online_only');
    }
    expect(await store.listOutbox('user-a')).toEqual([]);
  });

  it('keeps the queue through a sign-out the person did not ask for, and shows it to nobody else', async () => {
    await seed();
    window.dispatchEvent(new Event('offline'));
    await edit(1, { name: 'A2' });

    await cache.onSignedOut();
    user.set({ id: 'user-b' });
    await cache.bindUser('user-b');
    await outbox.refresh();

    expect(outbox.entries()).toEqual([]);
    expect(await store.listOutbox('user-b')).toEqual([]);
    expect((await store.listOutbox('user-a')).length).toBe(1);
    // Nobody but user A can take it to be sent.
    expect(await store.takeBatch('user-b', 10)).toEqual([]);
  });

  it('compares the user as text: the API sends a number', async () => {
    user.set({ id: 7 });
    await seed('7');
    window.dispatchEvent(new Event('offline'));

    await edit(1, { name: 'A2' });

    expect((await store.listOutbox('7')).length).toBe(1);
    await outbox.refresh();
    expect(outbox.entries().length).toBe(1);
  });

  describe('sign-out', () => {
    it('asks first when changes are not synchronised, and discards them only when the person agrees', async () => {
      await seed();
      window.dispatchEvent(new Event('offline'));
      await edit(1, { name: 'A2' });
      const ask = spyOn(window, 'confirm').and.returnValue(false);

      expect(await outbox.confirmSignOut()).toBeFalse();
      expect(ask).toHaveBeenCalledWith('outbox.confirm_signout');
      expect((await store.listOutbox('user-a')).length).toBe(1);

      ask.and.returnValue(true);
      expect(await outbox.confirmSignOut()).toBeTrue();
      expect(await store.listOutbox('user-a')).toEqual([]);
    });

    it('does not ask when nothing is waiting', async () => {
      await seed();
      const ask = spyOn(window, 'confirm');

      expect(await outbox.confirmSignOut()).toBeTrue();
      expect(ask).not.toHaveBeenCalled();
    });
  });
});
