import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { HISTORY_CAP, OUTBOX_GROUPS, OutboxEntry, parseTyped } from './outbox-model';
import { OutboxService } from './outbox.service';
import { PushResponse, PushService } from './push.service';
import { isTransientRejection, reasonKey } from './rejection-messages';
import { SyncService } from './sync.service';
import en from '../../../assets/i18n/en.json';
import fr from '../../../assets/i18n/fr.json';
import pt from '../../../assets/i18n/pt.json';

const setGroups = (groups: string[][]): void => {
  (OUTBOX_GROUPS as Record<string, readonly (readonly string[])[]>)['categories'] = groups;
};

const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

/** A `categories` row exactly as `GET /sync/v1/pull` returns it: computed Resource attributes included. */
const pulled = (id: number, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
  id,
  slug: `cat-${id}`,
  name: `Name ${id}`,
  display_name: `categories.name ${id}`,
  order: id,
  icon: 'icon-base',
  navigation_type: null,
  position_reference_id: null,
  position_type: null,
  created_at: '2026-01-02T03:04:05.000000Z',
  updated_at: '2026-01-02T03:04:05.000000Z',
  ...extra
});

type Wire = { id: string; table: string; key: string; changes: Record<string, unknown>; base: Record<string, unknown> };

describe('Step 5: merge, resolution, history', () => {
  let service: PushService;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let outbox: OutboxService;
  let user: ReturnType<typeof signal<{ id: string | number } | null>>;

  const seed = async (userId = 'user-a') => {
    await cache.bindUser(userId);
    await cache.commit(cache.captureOwner(), () =>
      store.applyPage('categories', {
        upserts: [1, 2, 3].map((id) => ({ table: 'categories', key: String(id), row: pulled(id) })),
        remove: [],
        state: READY
      })
    );
  };

  const stage = async (key: string, changes: Record<string, unknown>, userId = 'user-a') => {
    await store.stageUpdate({ userId, table: 'categories', key, changes, newId: crypto.randomUUID(), now: Date.now() });
    await outbox.refresh();
    return (await store.listOutbox(userId)).find((entry) => entry.key === key && entry.state === 'pending') as OutboxEntry;
  };

  const rowOf = async (key: string) => (await store.listRows('categories')).find((entry) => entry.key === key)?.row;
  const only = async (userId = 'user-a') => (await store.listOutbox(userId))[0];

  /** The server answers the first request with `answer`, built from what was sent. */
  const run = async (answer: (mutations: Wire[]) => PushResponse): Promise<Wire[]> => {
    let done = false;
    const running = service.sendNow().then(() => (done = true));
    let mutations: Wire[] = [];
    while (!done) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/push'))) {
        mutations = (request.request.body as { mutations: Wire[] }).mutations;
        request.flush(answer(mutations));
      }
      await tick();
    }
    await running;
    return mutations;
  };

  beforeEach(() => {
    user = signal<{ id: string | number } | null>({ id: 'user-a' });
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: AuthClient, useValue: { user, isAuthenticated: signal(true), offlineSession: signal(false), signOutPending: signal(false), refreshSession: () => Promise.resolve({}) } },
        { provide: SyncService, useValue: { syncAll: jasmine.createSpy('syncAll').and.resolveTo() } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `merge-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    service = TestBed.inject(PushService);
    // Only the pushes a test asks for: a queued edit must not start one by itself.
    spyOn(service, 'kick');
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    outbox = TestBed.inject(OutboxService);
    localStorage.removeItem('pending_signout_at');
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    localStorage.removeItem('pending_signout_at');
    setGroups([]);
    await store.destroy();
  });

  describe('the merged outcome', () => {
    const merged = (mutation: Wire): PushResponse => ({
      results: [
        {
          id: mutation.id,
          status: 'merged',
          applied: ['icon'],
          unchanged: [],
          conflicts: { name: { mine: 'Mine', server: 'Theirs', exposed: true } },
          row: pulled(1, { name: 'Theirs', icon: 'icon-mine', updated_at: '2026-02-02T00:00:00.000000Z' })
        }
      ]
    });

    it('lets the applied columns leave the outbox and keeps the conflicting ones, with both values', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });

      const sent = await run((mutations) => merged(mutations[0]));

      expect(sent[0].changes).toEqual({ name: 'Mine', icon: 'icon-mine' });
      expect(sent[0].base).toEqual({ name: 'Name 1', icon: 'icon-base' });
      const entry = await only();
      expect(entry.state).toBe('conflict');
      expect(entry.changes).toEqual({ name: 'Mine' });
      expect(entry.base).toEqual({ name: 'Name 1' });
      expect(entry.server).toEqual({ name: 'Theirs' });
      expect(entry.merged).toEqual(['icon']);
      expect(outbox.merged().length).toBe(1);
      expect(outbox.wholeConflicts().length).toBe(0);
      expect(outbox.attention()).toBe(1);
      // The copy: the server's row, with what is still wanted laid over it.
      const row = await rowOf('1');
      expect(row?.['icon']).toBe('icon-mine');
      expect(row?.['name']).toBe('Mine');
      expect(row?.['display_name']).toBe('categories.name 1');
      expect(row?.['updated_at']).toBe('2026-02-02T00:00:00.000000Z');
    });

    it('records what went through in the history, and nothing for what is left', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });
      await run((mutations) => merged(mutations[0]));

      const [item] = outbox.history();
      expect(item.merged).toBeTrue();
      expect(item.values).toEqual({ icon: 'icon-mine' });
      expect(item.key).toBe('1');
    });

    it('handles the same outcome when it comes back as a duplicate', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });

      await run((mutations) => ({ results: [{ id: mutations[0].id, status: 'duplicate', outcome: merged(mutations[0]).results[0] }] }));

      expect((await only()).changes).toEqual({ name: 'Mine' });
      expect((await only()).state).toBe('conflict');
    });

    it('a conflict that carries the detail (nothing could be written) keeps only the conflicting columns', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-base' });

      await run((mutations) => ({
        results: [
          {
            id: mutations[0].id,
            status: 'conflict',
            columns: ['name'],
            server: { name: 'Theirs', icon: 'icon-base' },
            conflicts: { name: { mine: 'Mine', server: 'Theirs', exposed: true } }
          }
        ]
      }));

      const entry = await only();
      expect(entry.changes).toEqual({ name: 'Mine' });
      expect(entry.server).toEqual({ name: 'Theirs' });
      expect(entry.merged).toEqual([]);
      expect(outbox.wholeConflicts().length).toBe(1);
      expect(outbox.history().length).toBe(0);
    });

    it('a merged outcome without a row (access lost) keeps the entry as droppable only', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });

      await run((mutations) => ({
        results: [
          {
            id: mutations[0].id,
            status: 'merged',
            applied: ['icon'],
            conflicts: { name: { mine: 'Mine', server: null, exposed: false } }
          }
        ]
      }));

      expect((await only()).server).toBeNull();
    });

    it('never treats a column the answer does not account for as done: it stays wanted', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine', order: 9 });

      // The server speaks of icon (applied) and name (conflict) only: `order` is in none of the lists.
      await run((mutations) => ({
        results: [
          {
            id: mutations[0].id,
            status: 'merged',
            applied: ['icon'],
            unchanged: [],
            conflicts: { name: { mine: 'Mine', server: 'Theirs', exposed: true } },
            row: pulled(1, { name: 'Theirs', icon: 'icon-mine' })
          }
        ]
      }));

      const entry = await only();
      expect(entry.changes).toEqual({ name: 'Mine', order: 9 });
      expect(entry.base).toEqual({ name: 'Name 1', order: 1 });
      expect(entry.server).toEqual({ name: 'Theirs' });
      expect(entry.merged).toEqual(['icon']);
      expect((await rowOf('1'))?.['order']).toBe(9);
    });

    it('a conflict answer that leaves a column out keeps it unless the server shows it already holds the wanted value', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine', order: 9 });

      await run((mutations) => ({
        results: [
          {
            id: mutations[0].id,
            status: 'conflict',
            columns: ['name'],
            server: { name: 'Theirs', icon: 'icon-mine', order: 4 },
            conflicts: { name: { mine: 'Mine', server: 'Theirs', exposed: true } }
          }
        ]
      }));

      const entry = await only();
      // icon: the server holds the wanted value, so it is done; order: held differently and not reported, so it stays.
      expect(Object.keys(entry.changes)).toEqual(['name', 'order']);
      expect(entry.server).toEqual({ name: 'Theirs', order: 4 });
    });

    it('a merged answer that accounts for every column and reports no conflict finishes the entry', async () => {
      await seed();
      await stage('1', { icon: 'icon-mine', order: 9 });

      await run((mutations) => ({
        results: [{ id: mutations[0].id, status: 'merged', applied: ['icon'], unchanged: ['order'], conflicts: {}, row: pulled(1, { icon: 'icon-mine', order: 9 }) }]
      }));

      expect(await store.listOutbox('user-a')).toEqual([]);
      expect(outbox.history().length).toBe(1);
    });

    it('a plain strict conflict is unchanged: the whole edit stays', async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });

      await run((mutations) => ({ results: [{ id: mutations[0].id, status: 'conflict', columns: ['name'], server: { name: 'Theirs', icon: 'icon-base' } }] }));

      const entry = await only();
      expect(entry.changes).toEqual({ name: 'Mine', icon: 'icon-mine' });
      expect(entry.merged).toBeUndefined();
    });
  });

  describe('resolving per column', () => {
    /** An edit of name and icon, both in conflict, as the server reported them. */
    const conflicted = async () => {
      await seed();
      await stage('1', { name: 'Mine', icon: 'icon-mine' });
      await run((mutations) => ({
        results: [
          {
            id: mutations[0].id,
            status: 'merged',
            applied: [],
            unchanged: [],
            conflicts: {
              name: { mine: 'Mine', server: 'Theirs', exposed: true },
              icon: { mine: 'icon-mine', server: 'icon-theirs', exposed: true }
            },
            row: pulled(1, { name: 'Theirs', icon: 'icon-theirs' })
          }
        ]
      }));
      return only();
    };

    it('builds ONE new mutation (new id) whose base is the server value that was shown', async () => {
      const entry = await conflicted();

      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'custom', value: 'icon-typed' } })).toBeTrue();

      const next = await only();
      expect(next.id).not.toBe(entry.id);
      expect(next.state).toBe('pending');
      expect(next.changes).toEqual({ name: 'Mine', icon: 'icon-typed' });
      expect(next.base).toEqual({ name: 'Theirs', icon: 'icon-theirs' });
      expect(next.server).toBeNull();
      expect(next.merged).toBeUndefined();
      expect((await rowOf('1'))?.['icon']).toBe('icon-typed');
    });

    it('takes the server value for a column: it leaves the mutation and the copy shows it', async () => {
      const entry = await conflicted();

      expect(await outbox.resolve(entry.id, { name: { mode: 'server' }, icon: { mode: 'mine' } })).toBeTrue();

      const next = await only();
      expect(next.changes).toEqual({ icon: 'icon-mine' });
      expect(next.base).toEqual({ icon: 'icon-theirs' });
      expect((await rowOf('1'))?.['name']).toBe('Theirs');
      expect((await rowOf('1'))?.['icon']).toBe('icon-mine');
    });

    it('all from the server: nothing is sent, the entry is gone', async () => {
      const entry = await conflicted();

      expect(await outbox.resolve(entry.id, { name: { mode: 'server' }, icon: { mode: 'server' } })).toBeTrue();

      expect(await store.listOutbox('user-a')).toEqual([]);
      expect((await rowOf('1'))?.['name']).toBe('Theirs');
      expect((await rowOf('1'))?.['icon']).toBe('icon-theirs');
    });

    it('sends the resolution with the server value as the base, so a further change conflicts again', async () => {
      const entry = await conflicted();
      await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'mine' } });

      const sent = await run((mutations) => ({ results: [{ id: mutations[0].id, status: 'conflict', columns: ['name'], server: { name: 'Again' } }] }));

      expect(sent[0].id).not.toBe(entry.id);
      expect(sent[0].base).toEqual({ name: 'Theirs', icon: 'icon-theirs' });
      expect((await only()).state).toBe('conflict');
    });

    it('refuses an incomplete choice, a typed value for a column that is not typable, an invalid one, and a column the server hides', async () => {
      const entry = await conflicted();

      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' } })).toBeFalse();
      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'custom', value: '' } })).toBeFalse();
      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'custom', value: 'x'.repeat(300) } })).toBeFalse();
      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'custom', value: 5 } })).toBeFalse();
      expect((await only()).id).toBe(entry.id);
      expect(parseTyped('categories', 'order', '12')).toBe(12);
      expect(parseTyped('categories', 'order', '1.5')).toBeNull();
      expect(parseTyped('categories', 'slug', 'x')).toBeNull();
      expect(parseTyped('categories', 'name', '')).toBeNull();

      // A column the API does not show has no server value to keep or compare with: only "the server's".
      const stored = await only();
      await store.settle('user-a', stored.id, {
        kind: 'merged',
        row: pulled(1),
        applied: [],
        unchanged: [],
        conflicts: { name: { mine: 'Mine', server: null, exposed: false }, icon: { mine: 'icon-mine', server: 'icon-theirs', exposed: true } }
      });
      const hidden = await only();
      expect(await outbox.resolve(hidden.id, { name: { mode: 'mine' }, icon: { mode: 'mine' } })).toBeFalse();
      expect(await outbox.resolve(hidden.id, { name: { mode: 'server' }, icon: { mode: 'mine' } })).toBeTrue();
    });

    it('settles the columns of a group together: one side for all, never a typed value', async () => {
      setGroups([['name', 'icon']]);
      const entry = await conflicted();

      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'server' } })).toBeFalse();
      expect(await outbox.resolve(entry.id, { name: { mode: 'custom', value: 'a' }, icon: { mode: 'custom', value: 'b' } })).toBeFalse();
      expect((await only()).id).toBe(entry.id);
      expect(await outbox.resolve(entry.id, { name: { mode: 'mine' }, icon: { mode: 'mine' } })).toBeTrue();
      expect((await only()).changes).toEqual({ name: 'Mine', icon: 'icon-mine' });
    });

    it('does not resolve an entry of another user, nor one that is not a conflict', async () => {
      const entry = await conflicted();
      expect(await store.resolve('user-b', entry.id, crypto.randomUUID(), { name: { mode: 'server' }, icon: { mode: 'server' } })).toBeFalse();
      expect((await only()).state).toBe('conflict');

      const pending = await stage('2', { name: 'Two' });
      expect(await outbox.resolve(pending.id, { name: { mode: 'server' } })).toBeFalse();
    });
  });

  describe('history', () => {
    it('keeps the last applied changes, capped, newest first', async () => {
      await seed();
      for (let i = 0; i < HISTORY_CAP + 5; i++) {
        const entry = await stage('1', { name: `N${i}` });
        await store.settle('user-a', entry.id, { kind: 'applied', row: pulled(1, { name: `N${i}` }) }, 1000 + i);
      }
      await outbox.refresh();

      const history = outbox.history();
      expect(history.length).toBe(HISTORY_CAP);
      expect(history[0].values).toEqual({ name: `N${HISTORY_CAP + 4}` });
      expect(history[HISTORY_CAP - 1].values).toEqual({ name: 'N5' });
    });

    it('is the user\'s own, and goes with the copy', async () => {
      await seed();
      const entry = await stage('1', { name: 'Mine' });
      await store.settle('user-a', entry.id, { kind: 'applied', row: pulled(1, { name: 'Mine' }) });

      expect((await store.listHistory('user-a')).length).toBe(1);
      expect(await store.listHistory('user-b')).toEqual([]);

      await store.clearCopy();
      expect(await store.listHistory('user-a')).toEqual([]);
    });

    it('keeps short plain values only', async () => {
      await seed();
      const entry = await stage('1', { name: 'y'.repeat(500) });
      await store.settle('user-a', entry.id, { kind: 'applied', row: pulled(1) });

      expect(String((await store.listHistory('user-a'))[0].values['name']).length).toBeLessThan(200);
    });
  });

  describe('reasons, retry and abandon', () => {
    it('maps the server codes to a sentence, and falls back to the server message', () => {
      expect(reasonKey('SYNC020')).toBe('outbox.reason.read_only_table');
      expect(reasonKey('42501')).toBe('outbox.reason.forbidden');
      expect(reasonKey('PT422')).toBe('outbox.reason.validation');
      expect(reasonKey('SYNC070')).toBe('outbox.reason.dependency');
      expect(reasonKey('HTTP 413')).toBe('outbox.reason.too_big');
      expect(reasonKey('SOMETHING_NEW')).toBeNull();
      expect(reasonKey(undefined)).toBeNull();
    });

    it('every mapped reason has a sentence in the three languages', () => {
      const codes = ['SYNC004', 'SYNC010', 'SYNC020', 'SYNC021', 'SYNC022', 'SYNC040', 'SYNC041', 'SYNC050', 'SYNC051', 'SYNC053', 'SYNC070', 'SYNC090', '42501', 'PT422', '23505', '23503', '23502', '40001', 'PGRST205', 'gone', 'conflict', 'HTTP 400', 'HTTP 413', 'HTTP 422'];
      const languages: Record<string, unknown> = { fr, en, pt };
      for (const [language, translations] of Object.entries(languages)) {
        for (const code of codes) {
          const key = reasonKey(code) as string;
          const value = key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], translations);
          expect(typeof value).withContext(`${language}:${key}`).toBe('string');
        }
      }
    });

    it('tells a transient refusal (a lock, a timeout) from a final one', () => {
      const rejected = (code: string, kind?: 'insert'): OutboxEntry => ({
        id: 'x', userId: 'u', table: 'categories', key: '1', kind, changes: {}, base: {}, createdAt: Date.now(), attempts: 1, state: 'rejected', server: null,
        lastError: { code, message: 'm', details: null }
      });
      expect(isTransientRejection(rejected('SYNC090'))).toBeTrue();
      expect(isTransientRejection(rejected('40P01'))).toBeTrue();
      expect(isTransientRejection(rejected('42501'))).toBeFalse();
      expect(isTransientRejection(rejected('SYNC090', 'insert'))).toBeFalse();
    });

    it('retries a refused edit under a new id and shows the change again', async () => {
      await seed();
      const entry = await stage('1', { name: 'Mine' });
      await run((mutations) => ({
        results: [{ id: mutations[0].id, status: 'rejected', error: { code: 'SYNC090', message: 'busy', details: null } }]
      }));
      expect((await only()).state).toBe('rejected');
      expect((await rowOf('1'))?.['name']).toBe('Name 1');
      expect(outbox.retryable().length).toBe(1);

      expect(await outbox.retry(entry.id)).toBeTrue();

      const next = await only();
      expect(next.state).toBe('pending');
      expect(next.id).not.toBe(entry.id);
      expect(next.lastError).toBeNull();
      expect((await rowOf('1'))?.['name']).toBe('Mine');
    });

    it('does not retry the entry of another user, a creation, or one that is not refused', async () => {
      await seed();
      const entry = await stage('1', { name: 'Mine' });
      expect(await store.retry('user-a', entry.id, crypto.randomUUID())).toBeFalse();
      await run((mutations) => ({ results: [{ id: mutations[0].id, status: 'rejected', error: { code: 'SYNC090', message: 'busy', details: null } }] }));
      expect(await store.retry('user-b', entry.id, crypto.randomUUID())).toBeFalse();
    });

    it('abandons a change: it disappears and the copy goes back', async () => {
      await seed();
      const entry = await stage('1', { name: 'Mine' });
      expect((await rowOf('1'))?.['name']).toBe('Mine');

      expect(await outbox.discard(entry.id)).toBeTrue();

      expect(await store.listOutbox('user-a')).toEqual([]);
      expect((await rowOf('1'))?.['name']).toBe('Name 1');
    });
  });
});
