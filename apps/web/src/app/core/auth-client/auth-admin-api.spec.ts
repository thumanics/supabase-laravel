import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { AUTH_BROADCAST_CHANNEL, AUTH_STATUS_URL, AUTH_URL } from './auth-client.config';
import { AuthClient } from './auth-client.service';

describe('AuthClient.admin', () => {
  const authUrl = 'http://api.test/auth/v1';
  const statusUrl = 'http://api.test/api/authenticate';
  let auth: AuthClient;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: authUrl },
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: 'auth-admin-test-' + Math.random().toString(36).slice(2) }
      ]
    });
    auth = TestBed.inject(AuthClient);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('invites by e-mail and reports a re-invitation', async () => {
    const pending = auth.admin.inviteUserByEmail('ada@example.com', { role: 'admin', firstName: 'Ada' });
    const request = http.expectOne(`${authUrl}/admin/invite`);
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ email: 'ada@example.com', role: 'admin', first_name: 'Ada', last_name: null });
    request.flush({ reinvited: true, user: { id: 9, email: 'ada@example.com', invited_by: 1 } });

    const { data, error } = await pending;
    expect(error).toBeNull();
    expect(data?.reinvited).toBeTrue();
    expect(data?.user.id).toBe(9);
  });

  it('returns the machine code of a refused invitation as a value', async () => {
    const pending = auth.admin.inviteUserByEmail('member@example.com');
    http
      .expectOne(`${authUrl}/admin/invite`)
      .flush({ message: 'This address already belongs to an account.', code: 'already_registered' }, { status: 422, statusText: 'Unprocessable' });

    const { data, error } = await pending;
    expect(data).toBeNull();
    expect(error?.code).toBe('already_registered');
    expect(error?.status).toBe(422);
  });

  it('lists and revokes the sessions of a user', async () => {
    const list = auth.admin.listUserSessions(7);
    http.expectOne(`${authUrl}/admin/users/7/sessions`).flush({ sessions: [{ id: 's-1', kind: 'browser' }] });
    expect((await list).data?.map((session) => session.id)).toEqual(['s-1']);

    const one = auth.admin.revokeUserSession(7, 's-1');
    const single = http.expectOne(`${authUrl}/admin/users/7/sessions/s-1`);
    expect(single.request.method).toBe('DELETE');
    single.flush({ message: 'Session revoked.', id: 's-1' });
    expect((await one).data).toEqual({ id: 's-1' });

    const all = auth.admin.revokeAllUserSessions(7);
    const every = http.expectOne(`${authUrl}/admin/users/7/sessions`);
    expect(every.request.method).toBe('DELETE');
    every.flush({ revoked: 3 });
    expect((await all).data).toEqual({ revoked: 3 });
  });

  it('maps the reauthentication gate of a write to its code', async () => {
    const pending = auth.admin.resetUserFactors(7);
    const request = http.expectOne(`${authUrl}/admin/users/7/factors`);
    expect(request.request.method).toBe('DELETE');
    request.flush({ message: 'Reauthenticate.', reauthentication_required: true }, { status: 403, statusText: 'Forbidden' });

    expect((await pending).error?.code).toBe('reauthentication_required');
  });

  it('bans for a duration and lifts the ban', async () => {
    const ban = auth.admin.banUser(7, '24h');
    const request = http.expectOne(`${authUrl}/admin/users/7/ban`);
    expect(request.request.body).toEqual({ duration: '24h' });
    request.flush({ message: 'User banned.', banned_until: '2026-11-11T10:00:00+00:00' });
    expect((await ban).data).toEqual({ banned_until: '2026-11-11T10:00:00+00:00' });

    const unban = auth.admin.unbanUser(7);
    http.expectOne(`${authUrl}/admin/users/7/unban`).flush({ banned_until: null });
    expect((await unban).data).toEqual({ banned_until: null });
  });

  it('reauthenticates with the password', async () => {
    const pending = auth.reauthenticate({ password: 'secret' });
    const request = http.expectOne(`${authUrl}/reauthenticate`);
    expect(request.request.body).toEqual({ password: 'secret' });
    request.flush({ reauthenticated_at: '2026-11-10T10:00:00+00:00' });
    expect((await pending).data?.reauthenticated_at).toBe('2026-11-10T10:00:00+00:00');
  });

  it('accepts an invitation and opens the session', async () => {
    const pending = auth.verifyOtp({ type: 'invite', token: 'tok', email: 'guest@example.com', password: 'Ch0sen-Passw0rd!' });
    const request = http.expectOne(`${authUrl}/verify`);
    expect(request.request.body).toEqual({ type: 'invite', token: 'tok', email: 'guest@example.com', password: 'Ch0sen-Passw0rd!' });
    request.flush({ user: { id: 12, email: 'guest@example.com' } });

    await new Promise((resolve) => setTimeout(resolve));
    http.expectOne(statusUrl).flush({ status: true, user: { id: 12, email: 'guest@example.com' }, aal: 'aal1', mfa_required: false });

    expect((await pending).data?.user?.id).toBe(12);
    expect(auth.status()).toBe('signed_in');
  });

  it('does not open a session when the invitation link is spent', async () => {
    const pending = auth.verifyOtp({ type: 'invite', token: 'tok', email: 'guest@example.com' });
    http.expectOne(`${authUrl}/verify`).flush({ message: 'Expired.', code: 'invalid_token' }, { status: 401, statusText: 'Unauthorized' });

    expect((await pending).error?.code).toBe('invalid_token');
  });
});
