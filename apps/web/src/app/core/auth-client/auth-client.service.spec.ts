import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import {
  AUTH_BROADCAST_CHANNEL,
  AUTH_STATUS_URL,
  AUTH_URL
} from './auth-client.config';
import { AuthClient, deriveEvent, toSession } from './auth-client.service';
import {
  AuthChangeEvent,
  AuthSession,
  AuthStatusPayload
} from './auth-client.types';

const SIGNED_OUT: AuthStatusPayload = {
  status: false,
  user: null,
  otp_pending: false,
  aal: null,
  mfa_required: false
};
const PENDING: AuthStatusPayload = {
  status: true,
  user: { first_name: 'Ada', last_name: 'L', roles: [{ name: 'user' }] },
  otp_required: true,
  otp_pending: true,
  otp_id: 'otp-1',
  aal: 'aal1',
  mfa_required: true
};
const OPEN: AuthStatusPayload = {
  status: true,
  user: {
    id: 7,
    email: 'ada@example.com',
    first_name: 'Ada',
    last_name: 'L',
    roles: [{ name: 'user' }]
  },
  otp_pending: false,
  aal: 'aal2',
  mfa_required: true
};

describe('AuthClient', () => {
  const statusUrl = 'http://api.test/api/authenticate';
  const authUrl = 'http://api.test/auth/v1';
  let auth: AuthClient;
  let http: HttpTestingController;
  let channelName: string;

  beforeEach(() => {
    channelName = 'auth-test-' + Math.random().toString(36).slice(2);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: authUrl },
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: channelName }
      ]
    });
    auth = TestBed.inject(AuthClient);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  async function flushStatus(payload: AuthStatusPayload): Promise<void> {
    await Promise.resolve();
    http.expectOne(statusUrl).flush(payload);
    await new Promise((resolve) => setTimeout(resolve));
  }

  it('loads the session once, shares concurrent calls and serves the cache afterwards', async () => {
    const events: AuthChangeEvent[] = [];
    auth.changes$.subscribe((change) => events.push(change.event));

    const first = auth.getSession();
    const second = auth.getSession();
    await flushStatus(OPEN);

    expect((await first).data?.session?.user.id).toBe(7);
    expect((await second).data?.session?.user.id).toBe(7);
    expect(auth.status()).toBe('signed_in');
    expect(auth.aal()).toBe('aal2');
    expect(events).toEqual(['INITIAL_SESSION']);

    // Cached: no request.
    expect((await auth.getSession()).data?.session?.user.email).toBe(
      'ada@example.com'
    );
  });

  it('asks the server again after invalidate() and emits the transition', async () => {
    auth.getSession();
    await flushStatus(PENDING);
    expect(auth.status()).toBe('mfa_pending');
    expect(auth.session()?.otpId).toBe('otp-1');

    const events: AuthChangeEvent[] = [];
    auth.changes$.subscribe((change) => events.push(change.event));

    auth.invalidate();
    const result = auth.getSession();
    await flushStatus(OPEN);

    expect((await result).data?.session?.mfaPending).toBeFalse();
    expect(events).toEqual(['MFA_CHALLENGE_VERIFIED']);
  });

  it('asks again instead of handing a guard an answer that invalidate() made stale', async () => {
    const result = auth.getSession();
    await Promise.resolve();
    const stale = http.expectOne(statusUrl);

    // A login / OTP code / other tab changed the state while the request ran.
    auth.invalidate();
    stale.flush(PENDING);
    await new Promise((resolve) => setTimeout(resolve));
    expect(auth.status()).toBe('loading');

    http.expectOne(statusUrl).flush(OPEN);
    expect((await result).data?.session?.mfaPending).toBeFalse();
    expect(auth.status()).toBe('signed_in');
  });

  it('reads a 401 of the status endpoint (revoked or idle session) as signed out', async () => {
    auth.getSession();
    await flushStatus(OPEN);

    const result = auth.refreshSession();
    await Promise.resolve();
    http
      .expectOne(statusUrl)
      .flush(
        { message: 'Unauthenticated.', session_expired: true },
        { status: 401, statusText: 'Unauthorized' }
      );

    const { data, error } = await result;
    expect(error).toBeNull();
    expect(data?.session).toBeNull();
    expect(auth.status()).toBe('signed_out');
  });

  it('signs out locally and gives INITIAL_SESSION to late subscribers', async () => {
    auth.getSession();
    await flushStatus(OPEN);

    auth.notifySignedOut();
    expect(auth.status()).toBe('signed_out');
    expect(auth.user()).toBeNull();

    const seen: Array<[AuthChangeEvent, AuthSession | null]> = [];
    auth.onAuthStateChange((event, session) => seen.push([event, session]));
    await Promise.resolve();
    expect(seen).toEqual([['INITIAL_SESSION', null]]);
  });

  it('follows a sign-out announced by another tab', async () => {
    auth.getSession();
    await flushStatus(OPEN);
    const changes: Array<{ event: AuthChangeEvent; fromOtherTab: boolean }> =
      [];
    auth.changes$.subscribe((change) =>
      changes.push({ event: change.event, fromOtherTab: change.fromOtherTab })
    );

    const otherTab = new BroadcastChannel(channelName);
    otherTab.postMessage({
      type: 'auth',
      event: 'SIGNED_OUT',
      sender: 'other-tab'
    });
    // BroadcastChannel delivers asynchronously, with no bound on a busy CI
    // runner: wait for the message itself rather than a fixed delay.
    for (let waited = 0; changes.length === 0 && waited < 3000; waited += 20) {
      await new Promise((resolve) => setTimeout(resolve, 20));
    }
    otherTab.close();

    expect(changes).toEqual([{ event: 'SIGNED_OUT', fromOtherTab: true }]);
    expect(auth.status()).toBe('signed_out');
  });

  it('verifies a TOTP factor through challenge + verify and refreshes the session', async () => {
    auth.getSession();
    await flushStatus(PENDING);

    const result = auth.mfa.challengeAndVerify({
      factorId: 'f-1',
      code: '123456'
    });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-1/challenge`)
      .flush({ id: 'c-1', type: 'totp', expires_at: 0 });
    await new Promise((resolve) => setTimeout(resolve));

    const verify = http.expectOne(`${authUrl}/factors/f-1/verify`);
    expect(verify.request.body).toEqual({
      code: '123456',
      challenge_id: 'c-1'
    });
    verify.flush({ factor_id: 'f-1', aal: 'aal2', session_id: 's-1' });
    await new Promise((resolve) => setTimeout(resolve));
    await flushStatus(OPEN);

    expect((await result).data?.aal).toBe('aal2');
    expect(auth.status()).toBe('signed_in');
  });

  it('returns API errors as values with their machine code', async () => {
    const result = auth.mfa.verify({ factorId: 'f-1', code: '000000' });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-1/verify`)
      .flush(
        { message: 'Invalid code.', code: 'invalid_code' },
        { status: 401, statusText: 'Unauthorized' }
      );

    const { data, error } = await result;
    expect(data).toBeNull();
    expect(error?.code).toBe('invalid_code');
    expect(error?.status).toBe(401);

    const removal = auth.mfa.unenroll({ factorId: 'f-1' });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-1`)
      .flush(
        { message: 'OTP required', otp_required: true, aal_required: 'aal2' },
        { status: 403, statusText: 'Forbidden' }
      );
    expect((await removal).error?.code).toBe('aal2_required');
  });

  it('keeps its machine codes when the API adds the GoTrue error fields', async () => {
    const gotrue = (code: string, message: string) => ({ error_code: code, msg: message, error_description: message });

    const verify = auth.mfa.verify({ factorId: 'f-1', code: '000000' });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-1/verify`)
      .flush(
        { message: 'Invalid code.', code: 'invalid_code', error: 'invalid_code', ...gotrue('mfa_verification_failed', 'Invalid code.') },
        { status: 401, statusText: 'Unauthorized' }
      );
    expect((await verify).error?.code).toBe('invalid_code');

    const removal = auth.mfa.unenroll({ factorId: 'f-1' });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-1`)
      .flush(
        { message: 'OTP required', otp_required: true, aal_required: 'aal2', error: 'insufficient_aal', ...gotrue('insufficient_aal', 'OTP required') },
        { status: 403, statusText: 'Forbidden' }
      );
    expect((await removal).error?.code).toBe('aal2_required');

    const reauth = auth.mfa.unenroll({ factorId: 'f-2' });
    await Promise.resolve();
    http
      .expectOne(`${authUrl}/factors/f-2`)
      .flush(
        { message: 'Unauthorized', reauthentication_required: true, error: 'reauthentication_needed', ...gotrue('reauthentication_needed', 'Unauthorized') },
        { status: 403, statusText: 'Forbidden' }
      );
    expect((await reauth).error?.code).toBe('reauthentication_required');
  });

  it('reads the GoTrue user GET /auth/v1/user answers at the top level', async () => {
    const pending = auth.getUser();
    await Promise.resolve();
    http.expectOne(`${authUrl}/user`).flush({
      id: 7,
      aud: 'authenticated',
      role: 'authenticated',
      email: 'ada@example.com',
      email_confirmed_at: '2026-01-01T00:00:00+00:00',
      phone: '',
      phone_confirmed_at: null,
      confirmed_at: '2026-01-01T00:00:00+00:00',
      last_sign_in_at: null,
      app_metadata: { provider: 'email', providers: ['email'], roles: ['user'] },
      user_metadata: { plan: 'free' },
      identities: [],
      is_anonymous: false,
      created_at: null,
      updated_at: null,
      first_name: 'Ada',
      roles: ['user'],
      factors: [{ id: 'f-1', type: 'totp', status: 'verified', friendly_name: null, last_used_at: null, created_at: null }],
      session_id: 's-1',
      aal: 'aal2',
      mfa_required: true
    });

    const { data, error } = await pending;
    expect(error).toBeNull();
    expect(data?.user.id).toBe(7);
    expect(data?.user.email).toBe('ada@example.com');
    expect(data?.user.app_metadata.roles).toEqual(['user']);
    expect(data?.user.user_metadata).toEqual({ plan: 'free' });
    expect(data?.user['session_id']).toBeUndefined();
    expect(data?.session_id).toBe('s-1');
    expect(data?.aal).toBe('aal2');
    expect(data?.mfa_required).toBeTrue();
    expect(data?.factors.map((factor) => factor.id)).toEqual(['f-1']);
  });

  it('maps /api/authenticate and the state transitions to supabase-js events', () => {
    expect(toSession(SIGNED_OUT)).toBeNull();
    const pending = toSession(PENDING) as AuthSession;
    const open = toSession(OPEN) as AuthSession;
    expect(pending.nextLevel).toBe('aal2');
    expect(pending.mfaPending).toBeTrue();

    expect(deriveEvent(null, pending)).toBe('SIGNED_IN');
    expect(deriveEvent(pending, open)).toBe('MFA_CHALLENGE_VERIFIED');
    expect(deriveEvent(open, { ...open, checkedAt: 0 })).toBe(
      'TOKEN_REFRESHED'
    );
    expect(
      deriveEvent(open, {
        ...open,
        user: { ...open.user, first_name: 'Grace' }
      })
    ).toBe('USER_UPDATED');
    expect(deriveEvent(open, null)).toBe('SIGNED_OUT');
    expect(deriveEvent(null, null)).toBeNull();
  });
});
