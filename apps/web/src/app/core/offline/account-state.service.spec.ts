import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client/auth-client.service';
import { refusalOf } from './account-state';
import { AccountStateService } from './account-state.service';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';

const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const far = () => Date.now() + 1e10;

/** The shapes a refusal really has on the wire (read from the API, see SyncAccountStateTest). */
const wire = {
  // Sync endpoints (RefusalReason middleware): the Data API error plus `reason`.
  blocked: { code: '42501', details: '{"is_blocked":true}', hint: null, message: 'Your account has been suspended.', reason: 'blocked' },
  banned: { code: '42501', details: '{"code":"user_banned","banned_until":"2026-12-01T10:00:00+00:00"}', hint: null, message: 'banned', reason: 'banned', banned_until: '2026-12-01T10:00:00+00:00' },
  signedOut: { code: 'PGRST302', details: null, hint: 'Sign in', message: 'Anonymous access is disabled', reason: 'signed_out' },
  forbidden: { code: '42501', details: null, hint: null, message: 'permission denied', reason: 'forbidden' },
  // Data API (no `reason`): the same facts inside `details`, or at the top level of /api.
  restBlocked: { code: '42501', details: '{"is_blocked":true}', hint: null, message: 'x' },
  restBanned: { code: '42501', details: '{"code":"user_banned"}', hint: null, message: 'x' },
  apiBlocked: { message: 'x', is_blocked: true },
  apiBanned: { message: 'x', code: 'user_banned', banned_until: '2026-12-01T10:00:00+00:00' }
};
const fail = (status: number, error: unknown) => new HttpErrorResponse({ status, error });

describe('refusalOf', () => {
  it('reads the reason the sync endpoints give', () => {
    expect(refusalOf(fail(403, wire.blocked))?.reason).toBe('blocked');
    expect(refusalOf(fail(403, wire.banned))).toEqual({ reason: 'banned', bannedUntil: '2026-12-01T10:00:00+00:00' });
    expect(refusalOf(fail(401, wire.signedOut))?.reason).toBe('signed_out');
    expect(refusalOf(fail(403, wire.forbidden))?.reason).toBe('forbidden');
  });

  it('reads the same facts from the other shapes of the Data API and /api', () => {
    expect(refusalOf(fail(403, wire.restBlocked))?.reason).toBe('blocked');
    expect(refusalOf(fail(403, wire.restBanned))?.reason).toBe('banned');
    expect(refusalOf(fail(403, wire.apiBlocked))?.reason).toBe('blocked');
    expect(refusalOf(fail(403, wire.apiBanned))).toEqual({ reason: 'banned', bannedUntil: '2026-12-01T10:00:00+00:00' });
    expect(refusalOf(fail(401, { message: 'Unauthenticated.' }))?.reason).toBe('signed_out');
    expect(refusalOf(fail(403, { code: '42501', details: null, hint: null, message: 'permission denied' }))?.reason).toBe('forbidden');
  });

  it('says nothing about a second-factor step, a server error, a network failure or something else', () => {
    expect(refusalOf(fail(403, { code: '42501', details: '{"otp_required":true}', hint: null, message: 'x' }))).toBeNull();
    expect(refusalOf(fail(403, { otp_required: true, aal_required: true }))).toBeNull();
    expect(refusalOf(fail(500, wire.blocked))).toBeNull();
    expect(refusalOf(fail(0, null))).toBeNull();
    expect(refusalOf(new Error('x'))).toBeNull();
    expect(refusalOf(fail(403, 'text'))).toBeNull();
  });
});

describe('AccountStateService', () => {
  let service: AccountStateService;
  let store: OfflineStore;
  let cache: OfflineCache;
  let notifySignedOut: jasmine.Spy;
  let navigate: jasmine.Spy;
  let snack: jasmine.Spy;

  const user = signal<{ id: string } | null>({ id: 'user-a' });
  const row = (table: string, id: number, extra: Record<string, unknown> = {}) => ({ table, key: String(id), row: { id, name: `n${id}`, ...extra } });

  /** Everything the device may hold for user A, in every store. */
  const fill = async (): Promise<void> => {
    await cache.bindUser('user-a');
    for (const table of ['categories', 'countries']) {
      await cache.commit(cache.captureOwner(), () => store.applyPage(table, { upserts: [row(table, 1), row(table, 2)], remove: [], state: READY }));
    }
    await store.setMeta('session', JSON.stringify({ version: 1, userId: 'user-a', savedAt: Date.now(), user: { id: 'user-a' } }));
    await store.putQuery({ key: 'k', table: 'categories', query: 'select=*', fetchedAt: Date.now(), rows: 1, bytes: 10, count: null, data: [] });
    await store.putResponse({ key: 'GET x', group: 'roles', fetchedAt: Date.now(), rows: 1, bytes: 10, body: [] });
    await store.poolAdd('user-a', 'categories', [100, 101], far());
    await store.poolAdd('user-a', 'countries', [200], far());
    // An applied change leaves a line of history; two waiting changes, one per table.
    const sent = await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '2', changes: { name: 'sent' }, newId: 'h1', now: Date.now() });
    expect(sent.kind).toBe('queued');
    await store.settle('user-a', 'h1', { kind: 'applied', row: { id: 2, name: 'sent' } });
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { name: 'wait-cat' }, newId: 'w1', now: Date.now() });
    await store.stageUpdate({ userId: 'user-a', table: 'countries', key: '1', changes: { name: 'wait-cou' }, newId: 'w2', now: Date.now() });
  };

  /** How many records each store of the database holds. */
  const counts = async (): Promise<Record<string, number>> => {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
      const request = indexedDB.open(TestBed.inject(OFFLINE_DB_NAME));
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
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

  beforeEach(() => {
    user.set({ id: 'user-a' });
    notifySignedOut = jasmine.createSpy('notifySignedOut');
    navigate = jasmine.createSpy('navigate').and.resolveTo(true);
    snack = jasmine.createSpy('open');
    TestBed.configureTestingModule({
      providers: [
        { provide: OFFLINE_DB_NAME, useValue: `account-spec-${Math.random().toString(36).slice(2)}` },
        { provide: AuthClient, useValue: { user, notifySignedOut } },
        { provide: Router, useValue: { url: '/index', navigate } },
        { provide: MatSnackBar, useValue: { open: snack } },
        { provide: TranslateService, useValue: { instant: (key: string, params?: Record<string, unknown>) => `${key} ${JSON.stringify(params ?? {})}` } }
      ]
    });
    service = TestBed.inject(AccountStateService);
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
  });

  afterEach(async () => {
    await cache.idle();
    await store.destroy();
  });

  for (const reason of ['blocked', 'banned'] as const) {
    describe(`a ${reason} account`, () => {
      const error = () => fail(403, reason === 'blocked' ? wire.blocked : wire.banned);

      it('erases the copy, the snapshot, the id pool, the history AND the queue, and ends the session here', async () => {
        await fill();
        const before = await counts();
        expect(before['rows']).toBe(4);
        expect(before['outbox']).toBe(2);
        expect(before['idpool']).toBe(3);
        expect(before['history']).toBe(1);

        const refusal = await service.onRefusal(error());

        expect(refusal?.reason).toBe(reason);
        const after = await counts();
        for (const [name, count] of Object.entries(after)) {
          expect(count).withContext(name).toBe(0);
        }
        expect(notifySignedOut).toHaveBeenCalledTimes(1);
        expect(service.suspended()).toBeTrue();
        expect(service.notice()).toEqual({ reason, table: null, changes: 2 });
      });

      it('says one clear thing: the account is suspended and how many unsent changes went', async () => {
        await fill();

        await service.onRefusal(error());

        if (reason === 'banned') {
          expect(navigate).toHaveBeenCalledWith(['/login']);
          expect(snack).toHaveBeenCalledTimes(1);
          const said = snack.calls.mostRecent().args[0] as string;
          expect(said).toContain('offline.account.banned');
          expect(said).toContain('offline.account.discarded');
          expect(said).toContain('"count":2');
        } else {
          expect(navigate).toHaveBeenCalledWith(['/user-blocked']);
          expect(snack.calls.mostRecent().args[0]).toContain('offline.account.discarded');
        }
      });

      it('is done once for several refusals that arrive together, and never retried: nothing is signed in any more', async () => {
        await fill();

        await Promise.all([service.onRefusal(error()), service.onRefusal(error()), service.onRefusal(error())]);

        expect(notifySignedOut).toHaveBeenCalledTimes(1);
        expect(snack.calls.count()).toBeLessThanOrEqual(1);
      });

      it('leaves the queue of ANOTHER user alone (it is theirs)', async () => {
        await fill();
        await store.stageUpdate({ userId: 'user-b', table: 'categories', key: '1', changes: { name: 'b' }, newId: 'b1', now: Date.now() });

        await service.onRefusal(error());

        expect((await store.listOutbox('user-b')).length).toBe(1);
        expect(await store.listOutbox('user-a')).toEqual([]);
      });

      it('lets the next sign-in start clean', async () => {
        await fill();
        await service.onRefusal(error());
        service.reset();

        expect(service.suspended()).toBeFalse();
        expect(service.notice()).toBeNull();
      });
    });
  }

  describe('a session that ended (401)', () => {
    it('wipes nothing here: the interceptor ends the session, the queue stays for the same user', async () => {
      await fill();

      const refusal = await service.onRefusal(fail(401, wire.signedOut));

      expect(refusal?.reason).toBe('signed_out');
      expect(notifySignedOut).not.toHaveBeenCalled();
      expect((await counts())['outbox']).toBe(2);
      expect(service.suspended()).toBeFalse();
    });
  });

  describe('a table the account may no longer use (permission reduced)', () => {
    it('removes that table, drops its ids, rejects its queued changes with a reason, and leaves the other tables alone', async () => {
      await fill();

      const refusal = await service.onRefusal(fail(403, wire.forbidden), { table: 'countries' });

      expect(refusal?.reason).toBe('forbidden');
      expect(await store.countRows('countries')).toBe(0);
      expect(await store.getMeta('sync:countries')).toBeUndefined();
      expect((await store.poolAll()).filter((item) => item.table === 'countries')).toEqual([]);
      const entries = await store.listOutbox('user-a');
      const countries = entries.find((entry) => entry.table === 'countries');
      expect(countries?.state).toBe('rejected');
      expect(countries?.lastError?.code).toBe('table_forbidden');
      // The other table: rows, state, ids and its waiting change are untouched, and the session goes on.
      expect(await store.countRows('categories')).toBe(2);
      expect(await store.getMeta('sync:categories')).toBe(READY);
      expect((await store.poolAll()).filter((item) => item.table === 'categories').length).toBe(2);
      expect(entries.find((entry) => entry.table === 'categories')?.state).toBe('pending');
      expect(notifySignedOut).not.toHaveBeenCalled();
      expect(service.suspended()).toBeFalse();
      expect(service.notice()).toEqual({ reason: 'table_forbidden', table: 'countries', changes: 1 });
    });

    it('says it once per table, however many pulls meet the refusal', async () => {
      await fill();

      await service.onRefusal(fail(403, wire.forbidden), { table: 'countries' });
      await service.onRefusal(fail(403, wire.forbidden), { table: 'countries' });

      expect(snack).toHaveBeenCalledTimes(1);
    });

    it('does nothing for a forbidden answer that is not about a table (a push, a reservation)', async () => {
      await fill();

      await service.onRefusal(fail(403, wire.forbidden));

      expect(await store.countRows('countries')).toBe(2);
    });
  });

  describe('a refusal that arrives after somebody else signed in', () => {
    const blockedError = () => fail(403, wire.blocked);

    /** A request leaves under user A; A signs out, B signs in and has a copy and a queue of their own. */
    const switchToB = async () => {
      await fill();
      const owner = cache.captureOwner();
      await cache.clear();
      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');
      await cache.commit(cache.captureOwner(), () =>
        store.applyPage('categories', { upserts: [row('categories', 7)], remove: [], state: READY })
      );
      await store.stageUpdate({ userId: 'user-b', table: 'categories', key: '7', changes: { name: 'b-wait' }, newId: 'bw', now: Date.now() });
      return owner;
    };

    it('erases nothing of B and does not sign B out (blocked and banned)', async () => {
      const owner = await switchToB();

      await service.onRefusal(blockedError(), { owner });
      await service.onRefusal(fail(403, wire.banned), { owner });

      expect(await store.countRows('categories')).toBe(1);
      expect((await store.listOutbox('user-b')).length).toBe(1);
      expect(notifySignedOut).not.toHaveBeenCalled();
      expect(service.suspended()).toBeFalse();
      expect(snack).not.toHaveBeenCalled();
    });

    it('removes no table of B for a forbidden answer meant for A', async () => {
      const owner = await switchToB();

      await service.onRefusal(fail(403, wire.forbidden), { table: 'categories', owner });

      expect(await store.countRows('categories')).toBe(1);
      expect((await store.listOutbox('user-b'))[0].state).toBe('pending');
    });

    it('does nothing either when the copy was cleared meanwhile for the same user (the clear-count moved)', async () => {
      await fill();
      const owner = cache.captureOwner();
      await cache.clear();

      await service.onRefusal(blockedError(), { owner });

      expect(notifySignedOut).not.toHaveBeenCalled();
    });

    it('still erases for the user the request was sent for', async () => {
      await fill();
      const owner = cache.captureOwner();

      await service.onRefusal(blockedError(), { owner });

      expect(notifySignedOut).toHaveBeenCalledTimes(1);
      expect((await counts())['outbox']).toBe(0);
    });
  });

  it('ignores an error that says nothing about the account', async () => {
    await fill();

    expect(await service.onRefusal(fail(500, { message: 'boom' }))).toBeNull();
    expect(await service.onRefusal(fail(0, null))).toBeNull();
    expect((await counts())['rows']).toBe(4);
  });
});
