import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, TestRequest, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { OutboxService } from './outbox.service';
import { PUSH_BATCH_SIZE, PushResponse, PushResult, PushService } from './push.service';
import { SyncService } from './sync.service';
import { PendingSignOutService } from './pending-signout.service';

const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });
const tick = () => new Promise<void>((resolve) => setTimeout(resolve));

type Wire = { id: string; table: string; key: string; changes: Record<string, unknown>; base: Record<string, unknown> };
type Answer = (mutations: Wire[], call: number) => PushResponse | { status: number; body?: unknown; headers?: Record<string, string> };

describe('PushService', () => {
  let service: PushService;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;
  let outbox: OutboxService;
  let user: ReturnType<typeof signal<{ id: string | number } | null>>;
  let offlineSession: ReturnType<typeof signal<boolean>>;
  let signOutPending: ReturnType<typeof signal<boolean>>;
  let pulls: jasmine.Spy;
  let refreshSession: jasmine.Spy;
  let owners: unknown[];
  let sent: Wire[][];

  const rows = [
    { table: 'categories', key: '1', row: { id: 1, name: 'A', icon: 'x' } },
    { table: 'categories', key: '2', row: { id: 2, name: 'B', icon: 'y' } },
    { table: 'categories', key: '3', row: { id: 3, name: 'C', icon: 'z' } }
  ];

  const seed = async (userId = 'user-a') => {
    await cache.bindUser(userId);
    await cache.commit(cache.captureOwner(), () => store.applyPage('categories', { upserts: rows, remove: [], state: READY }));
  };

  /** Stages an edit as the DataClient would (offline). */
  const stage = async (key: string, changes: Record<string, unknown>, userId = 'user-a') => {
    const staged = await store.stageUpdate({ userId, table: 'categories', key, changes, newId: crypto.randomUUID(), now: Date.now() });
    await outbox.refresh();
    return staged;
  };

  const rowOf = async (key: string) => (await store.listRows('categories')).find((entry) => entry.key === key)?.row;

  /** Runs the loop, answering every push it sends until it ends. */
  const run = async (answer: Answer): Promise<void> => {
    let done = false;
    const running = service.sendNow().then(() => (done = true));
    let call = 0;
    while (!done) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/push'))) {
        const mutations = (request.request.body as { mutations: Wire[] }).mutations;
        owners.push((request.request.body as { user: unknown }).user);
        sent.push(mutations);
        reply(request, answer(mutations, ++call));
      }
      await tick();
    }
    await running;
  };

  const reply = (request: TestRequest, answer: ReturnType<Answer>) => {
    if ('status' in answer) {
      if (answer.status === 0) {
        request.error(new ProgressEvent('error'), { status: 0 });
      } else {
        request.flush(answer.body ?? { message: 'x' }, { status: answer.status, statusText: 'x', headers: answer.headers });
      }
    } else {
      request.flush(answer);
    }
  };

  const applied = (mutation: Wire, row: Record<string, unknown>): PushResult => ({ id: mutation.id, status: 'applied', row });

  beforeEach(() => {
    user = signal<{ id: string | number } | null>({ id: 'user-a' });
    offlineSession = signal(false);
    signOutPending = signal(false);
    pulls = jasmine.createSpy('syncAll').and.resolveTo();
    refreshSession = jasmine.createSpy('refreshSession').and.resolveTo({});
    owners = [];
    sent = [];
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        {
          provide: AuthClient,
          useValue: { user, isAuthenticated: signal(true), offlineSession, signOutPending, refreshSession, notifySignedOut: jasmine.createSpy('notifySignedOut') }
        },
        { provide: SyncService, useValue: { syncAll: pulls } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `push-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    service = TestBed.inject(PushService);
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
    outbox = TestBed.inject(OutboxService);
    localStorage.removeItem('pending_signout_at');
  });

  afterEach(async () => {
    // A push the queue started by itself and nobody answered holds the tab lock for good:
    // stop further sending, then answer it, so that the next test can send.
    offlineSession.set(true);
    for (let i = 0; i < 5; i++) {
      for (const request of http.match((candidate) => candidate.url.endsWith('/sync/v1/push'))) {
        request.flush({ results: [] });
      }
      await tick();
    }
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    localStorage.removeItem('pending_signout_at');
    await store.destroy();
  });

  it('sends the queue in order and takes the server row of what was applied, then pulls', async () => {
    await seed();
    await stage('1', { name: 'A2' });
    await stage('2', { icon: 'y2' });

    await run((mutations) => ({
      results: mutations.map((mutation) => applied(mutation, { id: Number(mutation.key), ...mutation.changes, server: 'now' }))
    }));

    expect(sent.length).toBe(1);
    expect(sent[0].map((mutation) => mutation.key)).toEqual(['1', '2']);
    expect(sent[0][0]).toEqual({
      id: jasmine.any(String),
      table: 'categories',
      key: '1',
      changes: { name: 'A2' },
      base: { name: 'A' }
    });
    expect(await store.listOutbox('user-a')).toEqual([]);
    expect(await rowOf('1')).toEqual({ id: 1, name: 'A2', server: 'now' });
    expect(pulls).toHaveBeenCalled();
    expect(outbox.entries()).toEqual([]);
  });

  it('says whose outbox the batch is, as text', async () => {
    user.set({ id: 7 });
    await seed('7');
    await stage('1', { name: 'A2' }, '7');

    await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2' })) }));

    expect(owners).toEqual(['7']);
  });

  it('stops on a 409 (the session is another account\'s): keeps the entries pending, applies nothing, checks the session', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    await run(() => ({ status: 409, body: { code: 'SYNC040', message: 'other account', details: null, hint: null } }));

    expect(sent.length).toBe(1);
    const [entry] = await store.listOutbox('user-a');
    expect(entry.state).toBe('pending');
    expect(entry.lastError).toBeNull();
    expect(refreshSession).toHaveBeenCalled();
    expect(service.paused()).toBeNull();
    // No retry timer storm: nothing else leaves by itself.
    await tick();
    http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
  });

  it('sends in batches', async () => {
    await seed();
    // Nothing may leave while the queue is being built.
    offlineSession.set(true);
    for (let i = 0; i < PUSH_BATCH_SIZE + 5; i++) {
      await stage('1', { name: `N${i}` });
      // A new mutation each time: the previous one is being sent.
      await store.takeBatch('user-a', 1);
    }
    await store.resetSending('user-a');
    offlineSession.set(false);

    await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'ok' })) }));

    expect(sent.map((batch) => batch.length)).toEqual([PUSH_BATCH_SIZE, 5]);
  });

  it('sends the SAME ids again after a network failure mid-batch, and the duplicate answer settles it once', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    // The answer is lost: the server may or may not have applied it.
    await run(() => ({ status: 0 }));
    const first = sent[0][0].id;
    const waiting = await store.listOutbox('user-a');
    expect(waiting.length).toBe(1);
    expect(waiting[0].state).toBe('pending');
    expect(waiting[0].id).toBe(first);
    expect(waiting[0].lastError).not.toBeNull();
    expect(await rowOf('1')).toEqual({ id: 1, name: 'A2', icon: 'x' }, 'the optimistic change is still shown');

    // Later: same batch, the server recognises it.
    await run((mutations) => ({
      results: mutations.map((mutation) => ({
        id: mutation.id,
        status: 'duplicate' as const,
        outcome: { status: 'applied' as const, row: { id: 1, name: 'A2', icon: 'x' } }
      }))
    }));

    expect(sent[1][0].id).toBe(first);
    expect(await store.listOutbox('user-a')).toEqual([]);
    expect(await rowOf('1')).toEqual({ id: 1, name: 'A2', icon: 'x' });
  });

  it('puts the batch back to pending on a 5xx and on a 429, keeping the ids', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    await run(() => ({ status: 503 }));
    await run(() => ({ status: 429 }));

    expect(sent[0][0].id).toBe(sent[1][0].id);
    expect((await store.listOutbox('user-a'))[0].state).toBe('pending');
  });

  describe('during a maintenance of the platform (503 {maintenance: true})', () => {
    const maintenance = { maintenance: true, message: 'Back soon', until: null };

    it('keeps every pending change, the same ids, and does not pause the queue', async () => {
      await seed();
      await stage('1', { name: 'A2' });

      await run(() => ({ status: 503, body: maintenance }));
      await run(() => ({ status: 503, body: maintenance }));

      expect(sent[0][0].id).toBe(sent[1][0].id);
      const entries = await store.listOutbox('user-a');
      expect(entries.length).toBe(1);
      expect(entries[0].state).toBe('pending');
      expect(service.paused()).toBeNull();
      expect(await rowOf('1')).toEqual({ id: 1, name: 'A2', icon: 'x' }, 'the optimistic change is still shown');

      // The maintenance is over: the same change goes through and settles.
      await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2', icon: 'x' })) }));
      expect(await store.listOutbox('user-a')).toEqual([]);
    });

    it('waits at least the Retry-After of the answer before trying again', async () => {
      await seed();
      await stage('1', { name: 'A2' });
      const delays: number[] = [];
      const real = window.setTimeout.bind(window);
      spyOn(window, 'setTimeout').and.callFake(((handler: TimerHandler, delay?: number, ...args: unknown[]) => {
        delays.push(delay ?? 0);
        return real(handler, delay, ...args);
      }) as typeof window.setTimeout);

      await run(() => ({ status: 503, body: maintenance, headers: { 'Retry-After': '120' } }));

      expect(Math.max(...delays)).toBeGreaterThanOrEqual(120_000);
      expect((await store.listOutbox('user-a'))[0].state).toBe('pending');
    });
  });

  it('rolls the optimistic change back and keeps the message when the server rejects it', async () => {
    await seed();
    await stage('1', { name: 'A2' });
    await stage('2', { name: 'B2' });

    await run((mutations) => ({
      results: [
        { id: mutations[0].id, status: 'rejected', error: { code: 'PT422', message: 'The name is too long.', details: null } },
        applied(mutations[1], { id: 2, name: 'B2', icon: 'y' })
      ]
    }));

    const entries = await store.listOutbox('user-a');
    expect(entries.length).toBe(1);
    expect(entries[0].state).toBe('rejected');
    expect(entries[0].lastError?.message).toBe('The name is too long.');
    expect(await rowOf('1')).toEqual({ id: 1, name: 'A', icon: 'x' });
    expect(await rowOf('2')).toEqual(jasmine.objectContaining({ name: 'B2' }));
    expect(outbox.rejected().length).toBe(1);
    // A rejected entry is not sent again.
    await run(() => ({ results: [] }));
    expect(sent.length).toBe(1);
  });

  it('treats a row that is gone like a rejection', async () => {
    await seed();
    await stage('3', { name: 'C2' });

    await run((mutations) => ({ results: [{ id: mutations[0].id, status: 'gone' }] }));

    const [entry] = await store.listOutbox('user-a');
    expect(entry.state).toBe('rejected');
    expect(entry.lastError?.code).toBe('gone');
    expect((await rowOf('3'))?.['name']).toBe('C');
  });

  it('refuses a malformed batch whole: every entry is rejected, none is sent again', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    await run(() => ({ status: 400, body: { code: 'PGRST102', message: 'bad body', details: null, hint: null } }));

    const [entry] = await store.listOutbox('user-a');
    expect(entry.state).toBe('rejected');
    expect(entry.lastError?.code).toBe('PGRST102');
  });

  describe('conflicts', () => {
    const conflict = async () => {
      await seed();
      await stage('1', { name: 'mine' });
      await run((mutations) => ({
        results: [{ id: mutations[0].id, status: 'conflict', columns: ['name'], server: { name: 'theirs' } }]
      }));
    };

    it('keeps the mutation with the server values and the user value still on screen', async () => {
      await conflict();

      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('conflict');
      expect(entry.server).toEqual({ name: 'theirs' });
      expect(entry.changes).toEqual({ name: 'mine' });
      expect((await rowOf('1'))?.['name']).toBe('mine');
      expect(outbox.conflicts().length).toBe(1);
      // Nothing more is sent while it waits for the user.
      await run(() => ({ results: [] }));
      expect(sent.length).toBe(1);
    });

    it('"keep mine": goes again with a NEW id and the server value as its base', async () => {
      await conflict();
      const [before] = await store.listOutbox('user-a');

      await outbox.keepMine(before.id);
      await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'mine', icon: 'x' })) }));

      expect(sent[1][0].id).not.toBe(before.id);
      expect(sent[1][0].base).toEqual({ name: 'theirs' });
      expect(sent[1][0].changes).toEqual({ name: 'mine' });
      expect(await store.listOutbox('user-a')).toEqual([]);
      expect((await rowOf('1'))?.['name']).toBe('mine');
    });

    it('"take theirs": the entry goes and the copy shows the server value, nothing is sent', async () => {
      await conflict();
      const [entry] = await store.listOutbox('user-a');

      await outbox.takeTheirs(entry.id);
      await run(() => ({ results: [] }));

      expect(await store.listOutbox('user-a')).toEqual([]);
      expect((await rowOf('1'))?.['name']).toBe('theirs');
      expect(sent.length).toBe(1);
    });
  });

  describe('when it must not send', () => {
    it('never sends during a session restored from the local snapshot', async () => {
      await seed();
      await stage('1', { name: 'A2' });
      offlineSession.set(true);

      await service.sendNow();

      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
      expect((await store.listOutbox('user-a'))[0].state).toBe('pending');

      // Confirmed by the server: it goes.
      offlineSession.set(false);
      await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2', icon: 'x' })) }));
      expect(sent.length).toBe(1);
    });

    it('never sends while a sign-out is owed to the server', async () => {
      await seed();
      await stage('1', { name: 'A2' });
      TestBed.inject(PendingSignOutService).mark();
      signOutPending.set(true);

      await service.sendNow();

      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
      expect((await store.listOutbox('user-a')).length).toBe(1);
    });

    it('never sends while the browser is offline', async () => {
      await seed();
      await stage('1', { name: 'A2' });
      window.dispatchEvent(new Event('offline'));

      await service.sendNow();

      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
      expect((await store.listOutbox('user-a'))[0].state).toBe('pending');
    });

    it('never sends the queue of one account under another', async () => {
      await seed();
      await stage('1', { name: 'A2' });
      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');

      await service.sendNow();

      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
      expect(await store.listOutbox('user-b')).toEqual([]);
      expect((await store.listOutbox('user-a')).length).toBe(1);

      // The first account signs in again: its changes go, as itself.
      user.set({ id: 'user-a' });
      await cache.bindUser('user-a');
      await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2', icon: 'x' })) }));
      expect(sent.length).toBe(1);
    });

    it('keeps the queue through an expired offline period and sends it when the SAME user signs in again', async () => {
      await seed('7');
      user.set({ id: 7 });
      await stage('1', { name: 'A2' }, '7');
      // The offline period ran out: no session, the local copy is cleared, the queue is not.
      user.set(null);
      await cache.onSignedOut();
      await service.sendNow();
      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
      expect((await store.listOutbox('7')).length).toBe(1);

      // Another person signs in: nothing goes.
      user.set({ id: 8 });
      await cache.bindUser('8');
      await service.sendNow();
      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));

      // The same one, as the API sends the id (a number): it goes.
      user.set({ id: 7 });
      await cache.bindUser('7');
      await run((mutations) => ({ results: mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2' })) }));
      expect(sent.length).toBe(1);
      expect(await store.listOutbox('7')).toEqual([]);
    });

    it('drops what comes back when the person changed while the request was out', async () => {
      await seed();
      await stage('1', { name: 'A2' });

      const running = service.sendNow();
      let request: TestRequest | undefined;
      for (let i = 0; i < 100 && request === undefined; i++) {
        request = http.match((candidate) => candidate.url.endsWith('/sync/v1/push'))[0];
        await tick();
      }
      if (request === undefined) {
        throw new Error('no push was sent');
      }
      user.set({ id: 'user-b' });
      await cache.bindUser('user-b');
      request.flush({ results: (request.request.body as { mutations: Wire[] }).mutations.map((mutation) => applied(mutation, { id: 1, name: 'A2' })) });
      await running;

      // user A's entry is neither settled nor shown to B.
      expect((await store.listOutbox('user-a')).length).toBe(1);
      expect(await store.listOutbox('user-b')).toEqual([]);
    });
  });

  it('pauses with a reason on a 401 and keeps the queue', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    await run(() => ({ status: 401 }));

    expect(service.paused()).toBe('session');
    expect((await store.listOutbox('user-a'))[0].state).toBe('pending');
  });

  for (const reason of ['blocked', 'banned'] as const) {
    it(`a ${reason} account: the queue is erased with the copy, nothing is retried and nothing is ever sent again`, async () => {
      await seed();
      await stage('1', { name: 'A2' });
      const details = reason === 'blocked' ? '{"is_blocked":true}' : '{"code":"user_banned"}';

      await run(() => ({ status: 403, body: { code: '42501', details, hint: null, message: 'x', reason } }));
      await tick();
      service.kick();
      await tick();

      expect(service.paused()).toBe('account');
      expect(sent.length).toBe(1);
      expect(await store.listOutbox('user-a')).toEqual([]);
      expect(await store.listRows('categories')).toEqual([]);
      expect(service.canPush()).toBeFalse();
      http.expectNone((request) => request.url.endsWith('/sync/v1/push'));
    });
  }

  it('pauses on a refused account (403) without applying anything', async () => {
    await seed();
    await stage('1', { name: 'A2' });

    await run(() => ({ status: 403, body: { message: 'blocked' } }));

    expect(service.paused()).toBe('account');
    expect((await store.listOutbox('user-a')).length).toBe(1);
    expect((await rowOf('1'))?.['name']).toBe('A2');
  });
});
