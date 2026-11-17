import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { environment } from 'src/environments/environment';
import { OFFLINE_DB_NAME, OfflineStore } from '../offline/offline-store';
import { PENDING_SIGNOUT_KEY, PendingSignOutService } from '../offline/pending-signout.service';
import { SessionSnapshotService } from '../offline/session-snapshot.service';
import { AUTH_BROADCAST_CHANNEL, AUTH_STATUS_URL, AUTH_URL } from './auth-client.config';
import { AuthClient } from './auth-client.service';
import { AuthStatusPayload } from './auth-client.types';

const OPEN: AuthStatusPayload = {
  status: true,
  user: { id: 7, email: 'ada@example.com', first_name: 'Ada', last_name: 'L', roles: [{ name: 'admin' }] },
  otp_pending: false,
  aal: 'aal1',
  mfa_required: false
};

describe('Sign-out owed to the server (pending flag)', () => {
  const statusUrl = 'http://api.test/api/authenticate';
  const authUrl = 'http://api.test/auth/v1';
  const logoutUrl = `${environment.apiUrl.replace(/\/+$/, '')}/logout`;
  const dbName = `pending-signout-spec-${Math.random().toString(36).slice(2)}`;
  let http: HttpTestingController;
  let store: OfflineStore;
  let snapshots: SessionSnapshotService;
  let pending: PendingSignOutService;

  const start = (): AuthClient => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: authUrl },
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: 'pending-' + Math.random().toString(36).slice(2) },
        { provide: OFFLINE_DB_NAME, useValue: dbName }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    store = TestBed.inject(OfflineStore);
    snapshots = TestBed.inject(SessionSnapshotService);
    pending = TestBed.inject(PendingSignOutService);
    return TestBed.inject(AuthClient);
  };

  const seedSnapshot = async () => {
    const first = start();
    const session = first.getSession();
    http.expectOne(statusUrl).flush(OPEN);
    await session;
    await snapshots.idle();
  };

  const down = (url: string) =>
    http.expectOne(url).error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

  beforeEach(() => localStorage.removeItem(PENDING_SIGNOUT_KEY));

  afterEach(async () => {
    localStorage.removeItem(PENDING_SIGNOUT_KEY);
    await snapshots.idle();
    await store.destroy();
  });

  describe('the flag', () => {
    it('is set when the sign-out call failed on the network, and the person is signed out here', async () => {
      await seedSnapshot();
      const auth = TestBed.inject(AuthClient);

      const out = auth.signOut();
      down(`${authUrl}/logout?scope=local`);
      expect((await out).error).toBeNull();

      expect(auth.user()).toBeNull();
      expect(pending.isPending()).toBeTrue();
      expect(localStorage.getItem(PENDING_SIGNOUT_KEY)).not.toBeNull();
      await snapshots.idle();
      expect(await store.getMeta('session')).toBeUndefined();
    });

    it('is not set when the server confirmed the sign-out (2xx) or said the session was already gone (401)', async () => {
      await seedSnapshot();
      let auth = TestBed.inject(AuthClient);
      let out = auth.signOut();
      http.expectOne(`${authUrl}/logout?scope=local`).flush({});
      await out;
      expect(pending.isPending()).toBeFalse();

      await seedSnapshot();
      auth = TestBed.inject(AuthClient);
      out = auth.signOut();
      http.expectOne(`${authUrl}/logout?scope=local`).flush({ message: 'x' }, { status: 401, statusText: 'Unauthorized' });
      await out;
      expect(pending.isPending()).toBeFalse();
    });

    it('is kept by a replay refused for its CSRF token (419), which fetches the cookie again and retries once', async () => {
      start();
      const csrfUrl = logoutUrl.replace(/logout$/, 'csrf-cookie');
      const settle = (): Promise<void> => new Promise((resolve) => setTimeout(resolve));

      // Refused twice: nothing was ended on the server, the sign-out is still owed.
      pending.mark();
      const refused = pending.replay();
      http.expectOne(logoutUrl).flush({}, { status: 419, statusText: 'x' });
      await settle();
      http.expectOne(csrfUrl).flush({});
      await settle();
      http.expectOne(logoutUrl).flush({}, { status: 419, statusText: 'x' });
      expect(await refused).toBe('offline');
      expect(pending.isPending()).toBeTrue();

      // Refused, then accepted with the fresh cookie.
      const retried = pending.replay();
      http.expectOne(logoutUrl).flush({}, { status: 419, statusText: 'x' });
      await settle();
      http.expectOne(csrfUrl).flush({});
      await settle();
      http.expectOne(logoutUrl).flush({});
      expect(await retried).toBe('done');
      expect(pending.isPending()).toBeFalse();
    });

    it('is cleared by a replay the server answered (2xx, 401) and kept when it could not be reached', async () => {
      start();
      for (const status of [200, 401]) {
        pending.mark();
        const replay = pending.replay();
        http.expectOne(logoutUrl).flush({}, { status, statusText: 'x' });
        expect(await replay).toBe('done');
        expect(pending.isPending()).toBeFalse();
      }

      pending.mark();
      const offline = pending.replay();
      down(logoutUrl);
      expect(await offline).toBe('offline');
      expect(pending.isPending()).toBeTrue();

      const failing = pending.replay();
      http.expectOne(logoutUrl).flush({}, { status: 500, statusText: 'x' });
      expect(await failing).toBe('offline');
      expect(pending.isPending()).toBeTrue();
    });

    it('shares one request between concurrent replays and does nothing when nothing is owed', async () => {
      start();
      expect(await pending.replay()).toBe('done');
      http.expectNone(logoutUrl);

      pending.mark();
      const first = pending.replay();
      const second = pending.replay();
      http.expectOne(logoutUrl).flush({});
      expect(await first).toBe('done');
      expect(await second).toBe('done');
    });
  });

  describe('boot with the flag set', () => {
    it('replays the sign-out, clears the flag and opens no session, whatever /authenticate would answer', async () => {
      await seedSnapshot();
      localStorage.setItem(PENDING_SIGNOUT_KEY, String(Date.now()));
      const auth = start();

      const result = auth.getSession();
      http.expectOne(logoutUrl).flush({});
      const { data, error } = await result;

      expect(error).toBeNull();
      expect(data?.session).toBeNull();
      expect(auth.isAuthenticated()).toBeFalse();
      expect(pending.isPending()).toBeFalse();
      // /authenticate was never asked, although it would have answered 200.
      http.expectNone(statusUrl);

      // The flag is gone: the next check asks the server as usual.
      auth.invalidate();
      const next = auth.getSession();
      http.expectOne(statusUrl).flush({ status: false, user: null });
      expect((await next).data?.session).toBeNull();
    });

    it('offline: never restores the snapshot, stays signed out and keeps the flag', async () => {
      await seedSnapshot();
      localStorage.setItem(PENDING_SIGNOUT_KEY, String(Date.now()));
      const auth = start();

      const result = auth.getSession();
      down(logoutUrl);
      const { data } = await result;

      expect(data?.session).toBeNull();
      expect(auth.offlineSession()).toBeFalse();
      expect(auth.isAuthenticated()).toBeFalse();
      expect(auth.signOutPending()).toBeTrue();
      http.expectNone(statusUrl);
      // The snapshot is still not used by the next check either.
      const again = auth.getSession();
      down(logoutUrl);
      expect((await again).data?.session).toBeNull();
    });

    it('the periodic retry replays the sign-out when the network is back', async () => {
      const auth = start();
      pending.mark();

      const retry = auth.retryPendingSignOut();
      http.expectOne(logoutUrl).flush({});
      expect(await retry).toBe('done');
      expect(auth.signOutPending()).toBeFalse();
      expect(await auth.retryPendingSignOut()).toBe('none');
    });
  });
});
