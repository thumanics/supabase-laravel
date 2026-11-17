import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { OFFLINE_MAX_AGE_MS } from '../offline/offline-cache.constants';
import { OFFLINE_DB_NAME, OfflineStore } from '../offline/offline-store';
import { SessionSnapshotService } from '../offline/session-snapshot.service';
import { AUTH_BROADCAST_CHANNEL, AUTH_STATUS_URL, AUTH_URL } from './auth-client.config';
import { AuthClient } from './auth-client.service';
import { AuthStatusPayload } from './auth-client.types';

const OPEN: AuthStatusPayload = {
  status: true,
  user: {
    id: 7,
    email: 'ada@example.com',
    first_name: 'Ada',
    last_name: 'L',
    roles: [{ name: 'admin' }]
  },
  otp_pending: false,
  aal: 'aal1',
  mfa_required: false
};

const SIGNED_OUT: AuthStatusPayload = { status: false, user: null };

describe('AuthClient offline session (cold start)', () => {
  const statusUrl = 'http://api.test/api/authenticate';
  const dbName = `auth-offline-spec-${Math.random().toString(36).slice(2)}`;
  let auth: AuthClient;
  let http: HttpTestingController;
  let snapshots: SessionSnapshotService;
  let store: OfflineStore;
  let now: number;

  const networkDown = () => {
    http.expectOne(statusUrl).error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });
  };

  /** One application start: a new client on the same device (same IndexedDB). */
  const start = (): AuthClient => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: 'http://api.test/auth/v1' },
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: 'auth-offline-' + Math.random().toString(36).slice(2) },
        { provide: OFFLINE_DB_NAME, useValue: dbName }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    snapshots = TestBed.inject(SessionSnapshotService);
    spyOn(snapshots as unknown as { now(): number }, 'now').and.callFake(() => now);
    store = TestBed.inject(OfflineStore);
    return TestBed.inject(AuthClient);
  };

  /** A page load that saw the server answer, so a snapshot exists. */
  const seedSnapshot = async () => {
    const first = start();
    const pending = first.getSession();
    http.expectOne(statusUrl).flush(OPEN);
    await pending;
    await snapshots.idle();
  };

  beforeEach(() => {
    localStorage.removeItem('pending_signout_at');
    now = 1_760_000_000_000;
    auth = start();
  });

  afterEach(async () => {
    // A sign-out that failed on the network leaves the "owed to the server" flag.
    localStorage.removeItem('pending_signout_at');
    await snapshots.idle();
    await store.destroy();
  });

  it('saves a snapshot each time the server confirms a session', async () => {
    const pending = auth.getSession();
    http.expectOne(statusUrl).flush(OPEN);
    await pending;
    await snapshots.idle();

    expect(auth.offlineSession()).toBeFalse();
    expect(await store.getMeta('session')).toContain('"userId":"7"');
  });

  it('restores the snapshot when the boot call fails on the network, and marks the session offline', async () => {
    await seedSnapshot();
    const before = now;
    now += 3600_000;
    auth = start();

    const pending = auth.getSession();
    networkDown();
    const result = await pending;

    expect(result.error).toBeNull();
    expect(result.data?.session?.user.id).toBe(7);
    expect(auth.offlineSession()).toBeTrue();
    expect(auth.isAuthenticated()).toBeTrue();
    expect(auth.user()?.roles?.[0].name).toBe('admin');
    // A restored session never renews its own snapshot.
    await snapshots.idle();
    const raw = JSON.parse((await store.getMeta('session')) ?? '{}') as { savedAt: number };
    expect(raw.savedAt).toBe(before);
  });

  it('also restores on a gateway answer (502)', async () => {
    await seedSnapshot();
    auth = start();

    const pending = auth.getSession();
    http.expectOne(statusUrl).flush('bad gateway', { status: 502, statusText: 'Bad Gateway' });
    expect((await pending).data?.session?.user.id).toBe(7);
    expect(auth.offlineSession()).toBeTrue();
  });

  it('reports the failure when there is no snapshot', async () => {
    const pending = auth.getSession();
    networkDown();
    const result = await pending;

    expect(result.data).toBeNull();
    expect(result.error?.status).toBe(0);
    expect(auth.offlineSession()).toBeFalse();
    expect(auth.isAuthenticated()).toBeFalse();
  });

  it('reports the failure when the snapshot is older than 7 days, and deletes it', async () => {
    await seedSnapshot();
    now += OFFLINE_MAX_AGE_MS + 1000;
    auth = start();

    const pending = auth.getSession();
    networkDown();

    expect((await pending).data).toBeNull();
    expect(auth.offlineSession()).toBeFalse();
    await snapshots.idle();
    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('does not restore on a server verdict: a 401 signs out and clears, a 500 is an error', async () => {
    await seedSnapshot();
    auth = start();
    const unauthorized = auth.getSession();
    http.expectOne(statusUrl).flush({ message: 'expired' }, { status: 401, statusText: 'Unauthorized' });
    expect((await unauthorized).data?.session).toBeNull();
    expect(auth.offlineSession()).toBeFalse();
    await snapshots.idle();
    expect(await store.getMeta('session')).toBeUndefined();

    await seedSnapshot();
    auth = start();
    const failing = auth.getSession();
    http.expectOne(statusUrl).flush({ message: 'boom' }, { status: 500, statusText: 'Server Error' });
    expect((await failing).error?.status).toBe(500);
    expect(auth.offlineSession()).toBeFalse();
  });

  describe('when the network returns', () => {
    beforeEach(async () => {
      await seedSnapshot();
      auth = start();
      const pending = auth.getSession();
      networkDown();
      await pending;
    });

    it('stays offline while the server is still unreachable', async () => {
      const check = auth.confirmOfflineSession();
      networkDown();
      expect(await check).toBe('offline');
      expect(auth.offlineSession()).toBeTrue();
      expect(auth.isAuthenticated()).toBeTrue();
    });

    it('confirms the session: the snapshot is replaced and the offline mark dropped', async () => {
      now += 60_000;
      const check = auth.confirmOfflineSession();
      http.expectOne(statusUrl).flush({ ...OPEN, user: { ...OPEN.user, first_name: 'Ada2' } });

      expect(await check).toBe('confirmed');
      expect(auth.offlineSession()).toBeFalse();
      expect(auth.user()?.first_name).toBe('Ada2');
      await snapshots.idle();
      const raw = JSON.parse((await store.getMeta('session')) ?? '{}') as {
        savedAt: number;
        user: { first_name: string };
      };
      expect(raw.savedAt).toBe(now);
      expect(raw.user.first_name).toBe('Ada2');
    });

    it('on a 401 signs out and clears the snapshot', async () => {
      const check = auth.confirmOfflineSession();
      http.expectOne(statusUrl).flush({ message: 'expired' }, { status: 401, statusText: 'Unauthorized' });

      expect(await check).toBe('ended');
      expect(auth.offlineSession()).toBeFalse();
      expect(auth.user()).toBeNull();
      expect(auth.status()).toBe('signed_out');
      await snapshots.idle();
      expect(await store.getMeta('session')).toBeUndefined();
    });

    it('on an answer saying there is no session signs out too', async () => {
      const check = auth.confirmOfflineSession();
      http.expectOne(statusUrl).flush(SIGNED_OUT);

      expect(await check).toBe('ended');
      expect(auth.user()).toBeNull();
      await snapshots.idle();
      expect(await store.getMeta('session')).toBeUndefined();
    });

    it('on a blocked answer (403) ends the session, the redirect belongs to the error interceptor', async () => {
      const check = auth.confirmOfflineSession();
      http.expectOne(statusUrl).flush({ is_blocked: true }, { status: 403, statusText: 'Forbidden' });

      expect(await check).toBe('ended');
      expect(auth.user()).toBeNull();
    });
  });

  it('sign-out clears the snapshot', async () => {
    await seedSnapshot();
    expect(await store.getMeta('session')).toBeDefined();

    TestBed.inject(AuthClient).notifySignedOut();
    await snapshots.idle();

    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('verifyWithServer tells an unreachable server from a refusal (the idle timeout needs it)', async () => {
    const first = auth.getSession();
    http.expectOne(statusUrl).flush(OPEN);
    await first;

    const down = auth.verifyWithServer();
    networkDown();
    expect(await down).toBe('unreachable');
    expect(auth.isAuthenticated()).toBeTrue();

    const refused = auth.verifyWithServer();
    http.expectOne(statusUrl).flush({ message: 'x' }, { status: 401, statusText: 'Unauthorized' });
    expect(await refused).toBe('ended');
    expect(auth.user()).toBeNull();
  });

  it('signing out of this browser clears the snapshot even when the server cannot be reached', async () => {
    await seedSnapshot();
    const current = TestBed.inject(AuthClient);

    const out = current.signOut();
    http.expectOne('http://api.test/auth/v1/logout?scope=local').error(new ProgressEvent('error'), { status: 0, statusText: 'x' });
    expect((await out).error).toBeNull();
    await snapshots.idle();

    expect(current.user()).toBeNull();
    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('keeps the known session when a later refresh fails on the network', async () => {
    const first = auth.getSession();
    http.expectOne(statusUrl).flush(OPEN);
    await first;

    const refresh = auth.refreshSession();
    networkDown();
    const result = await refresh;

    expect(result.error).toBeNull();
    expect(result.data?.session?.user.id).toBe(7);
    expect(auth.offlineSession()).toBeFalse();
  });
});
