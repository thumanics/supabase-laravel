import assert from 'node:assert/strict';
import { afterEach, describe, it, mock } from 'node:test';
import { createClient, MemoryStorage, AuthClient } from '../dist/esm/index.js';
import { fakeJwt, flush, json, mockFetch, tokenBody } from './helpers.mjs';

const URL = 'https://api.test';
const nowSeconds = () => Math.floor(Date.now() / 1000);

function setup(handler, options = {}) {
  const fetch = mockFetch(handler);
  const storage = options.storage ?? new MemoryStorage();
  const supabase = createClient(URL, { fetch, auth: { storage, ...options.auth }, apiKey: options.apiKey });
  return { supabase, auth: supabase.auth, fetch, storage };
}

afterEach(() => mock.timers.reset());

describe('password sign-in and session', () => {
  it('posts the password grant, stores the session and announces SIGNED_IN', async () => {
    const { auth, fetch, storage } = setup((req) => (req.url.includes('/token') ? tokenBody() : {}));
    const events = [];
    auth.onAuthStateChange((event, session) => events.push([event, session?.user?.email ?? null]));
    await flush();

    const { data, error } = await auth.signInWithPassword({ email: 'a@b.c', password: 'secret', deviceName: 'cli' });
    assert.equal(error, null);
    assert.equal(data.session.access_token.length > 10, true);
    assert.equal(data.user.email, 'a@b.c');
    assert.equal(fetch.calls[0].url, `${URL}/auth/v1/token?grant_type=password`);
    assert.deepEqual(fetch.calls[0].json, { email: 'a@b.c', password: 'secret', device_name: 'cli' });
    assert.equal(fetch.calls[0].headers.authorization, undefined);
    assert.deepEqual(events, [['INITIAL_SESSION', null], ['SIGNED_IN', 'a@b.c']]);
    assert.ok(await storage.getItem([...storage.items.keys()][0]));
  });

  it('maps API errors to typed { data, error } without throwing', async () => {
    const cases = [
      [{ status: 400, body: { message: 'Invalid login', code: 'invalid_grant' } }, 'invalid_grant', 400],
      [{ status: 403, body: { message: 'Need aal2', aal_required: true } }, 'aal2_required', 403],
      [{ status: 403, body: { message: 'Recent login', reauthentication_required: true } }, 'reauthentication_required', 403],
      [{ status: 422, body: { message: 'Invalid', errors: { email: ['bad'] } } }, 'validation_failed', 422],
      [{ status: 401, body: { message: 'nope' } }, 'session_expired', 401]
    ];
    for (const [{ status, body }, code, expectedStatus] of cases) {
      const { auth } = setup(() => json(body, { status }));
      const { data, error } = await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
      assert.equal(data, null);
      assert.equal(error.name, 'AuthError');
      assert.equal(error.code, code);
      assert.equal(error.status, expectedStatus);
    }
    const validation = await setup(() => json({ message: 'Invalid', errors: { email: ['bad'] } }, { status: 422 })).auth.signInWithPassword({ email: 'x', password: 'y' });
    assert.deepEqual(validation.error.details, { email: ['bad'] });
  });

  it('maps an unreachable server to network_error', async () => {
    const { auth } = setup(() => new TypeError('fetch failed'));
    const { error } = await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    assert.equal(error.code, 'network_error');
    assert.equal(error.status, 0);
  });

  it('restores a stored session on a new client', async () => {
    const storage = new MemoryStorage();
    const first = setup(() => tokenBody({ refresh_token: 'r-stored' }), { storage });
    await first.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });

    const second = setup(() => ({}), { storage });
    const { data } = await second.auth.getSession();
    assert.equal(data.session.refresh_token, 'r-stored');
  });

  it('signs requests of the other services with the access token and apikey', async () => {
    const { supabase, fetch } = setup((req) => (req.url.includes('/token') ? tokenBody({ access_token: fakeJwt({ x: 1 }) }) : []), { apiKey: 'anon-key' });
    await supabase.from('t').select();
    assert.equal(fetch.calls[0].headers.authorization, undefined);
    assert.equal(fetch.calls[0].headers.apikey, 'anon-key');

    const signedIn = await supabase.auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    await supabase.from('t').select();
    assert.equal(fetch.calls.at(-1).headers.authorization, `Bearer ${signedIn.data.session.access_token}`);
  });
});

describe('automatic refresh', () => {
  it('refreshes lazily when getSession finds an expiring token', async () => {
    let issued = 0;
    const { auth, fetch } = setup((req) => {
      issued++;
      if (req.json?.refresh_token) {
        return tokenBody({ access_token: fakeJwt({ n: issued }), refresh_token: 'refresh-2', expires_at: nowSeconds() + 3600 });
      }
      return tokenBody({ expires_in: 30, expires_at: nowSeconds() + 30 }); // inside the 60 s margin
    }, { auth: { autoRefreshToken: true } });
    const events = [];
    auth.onAuthStateChange((event) => events.push(event));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });

    const { data } = await auth.getSession();
    assert.equal(data.session.refresh_token, 'refresh-2');
    assert.equal(fetch.calls.at(-1).url, `${URL}/auth/v1/token?grant_type=refresh_token`);
    assert.deepEqual(fetch.calls.at(-1).json, { refresh_token: 'refresh-1' });
    assert.ok(events.includes('TOKEN_REFRESHED'));
  });

  it('shares one refresh between concurrent callers', async () => {
    const { auth, fetch } = setup((req) => (req.json?.refresh_token ? tokenBody({ refresh_token: 'refresh-2' }) : tokenBody({ expires_in: 10, expires_at: nowSeconds() + 10 })));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    await Promise.all([auth.getSession(), auth.getSession(), auth.refreshSession()]);
    assert.equal(fetch.calls.filter((call) => call.url.includes('grant_type=refresh_token')).length, 1);
  });

  it('refreshes by itself, one margin before the expiry', async () => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { auth, fetch } = setup((req) => (req.json?.refresh_token ? tokenBody({ refresh_token: 'refresh-2', expires_at: nowSeconds() + 3600 }) : tokenBody({ expires_in: 300, expires_at: nowSeconds() + 300 })));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    const refreshes = () => fetch.calls.filter((call) => call.url.includes('refresh_token')).length;

    mock.timers.tick(230_000); // 300 s - 60 s margin = 240 s
    await flush();
    assert.equal(refreshes(), 0);
    mock.timers.tick(15_000);
    await flush();
    assert.equal(refreshes(), 1);
    assert.equal((await auth.getSession()).data.session.refresh_token, 'refresh-2');
  });

  it('does not refresh when autoRefreshToken is off', async () => {
    const { auth, fetch } = setup(() => tokenBody({ expires_in: 5, expires_at: nowSeconds() + 5 }), { auth: { autoRefreshToken: false } });
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    await auth.getSession();
    assert.equal(fetch.calls.length, 1);
  });

  it('drops the session and emits SIGNED_OUT when the refresh token is rejected', async () => {
    const { auth, storage } = setup((req) => (req.json?.refresh_token ? json({ message: 'reused', code: 'invalid_grant' }, { status: 401 }) : tokenBody({ expires_in: 10, expires_at: nowSeconds() + 10 })));
    const events = [];
    auth.onAuthStateChange((event) => events.push(event));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    const result = await auth.refreshSession();
    assert.equal(result.error.code, 'invalid_grant');
    assert.equal((await auth.getSession()).data.session, null);
    assert.equal(events.at(-1), 'SIGNED_OUT');
    assert.equal(storage.items.size, 0);
  });

  it('keeps the session and retries later when the server is unreachable', async () => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    let down = false;
    const { auth } = setup((req) => {
      if (req.json?.refresh_token) {
        return down ? new TypeError('offline') : tokenBody({ refresh_token: 'refresh-2', expires_at: nowSeconds() + 3600 });
      }
      return tokenBody({ expires_in: 400, expires_at: nowSeconds() + 400 });
    }, { auth: { refreshRetryDelay: 5000 } });
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });

    down = true;
    const failed = await auth.refreshSession();
    assert.equal(failed.error.code, 'network_error');
    assert.equal(auth.peek().refresh_token, 'refresh-1'); // kept

    down = false;
    mock.timers.tick(5000);
    await flush();
    assert.equal(auth.peek().refresh_token, 'refresh-2');
  });

  it('refreshes at start-up when the stored session is already expired', async () => {
    const storage = new MemoryStorage();
    storage.setItem('k', JSON.stringify({ access_token: fakeJwt(), refresh_token: 'old', expires_at: nowSeconds() - 5, expires_in: 3600, token_type: 'bearer', aal: 'aal1', mfa_required: false, user: { id: 1 } }));
    const { auth, fetch } = setup(() => tokenBody({ refresh_token: 'new', user: undefined }), { storage, auth: { storageKey: 'k' } });
    const { data } = await auth.getSession();
    assert.equal(data.session.refresh_token, 'new');
    assert.deepEqual(fetch.calls[0].json, { refresh_token: 'old' });
    assert.deepEqual(data.session.user, { id: 1 }); // the refresh answer carries no user: the stored one is kept
  });
});

describe('other flows', () => {
  it('signs out with a scope, always clearing a local session', async () => {
    const { auth, fetch } = setup((req) => (req.url.includes('/logout') ? json({ message: 'revoked' }, { status: 401 }) : tokenBody()));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    const { error } = await auth.signOut({ scope: 'global' });
    assert.equal(error, null); // 401 = already revoked
    assert.equal(fetch.calls.at(-1).url, `${URL}/auth/v1/logout?scope=global`);
    assert.equal(fetch.calls.at(-1).headers.authorization?.startsWith('Bearer '), true);
    assert.equal((await auth.getSession()).data.session, null);
  });

  it('keeps the session when signing out the others', async () => {
    const { auth } = setup((req) => (req.url.includes('/logout') ? { revoked: 2 } : tokenBody()));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    await auth.signOut({ scope: 'others' });
    assert.ok((await auth.getSession()).data.session);
  });

  it('sends magic links and text messages, and verifies codes', async () => {
    const { auth, fetch } = setup((req) => (req.url.includes('verify') ? tokenBody() : { message: 'sent' }));
    await auth.signInWithOtp({ email: 'a@b.c' });
    await auth.signInWithOtp({ phone: '+33600000000' });
    assert.equal(fetch.calls[0].url, `${URL}/auth/v1/magiclink`);
    assert.equal(fetch.calls[1].url, `${URL}/auth/v1/otp`);

    const sms = await auth.verifyOtp({ type: 'sms', phone: '+33600000000', token: '123456' });
    assert.equal(fetch.calls[2].url, `${URL}/auth/v1/otp/verify`);
    assert.deepEqual(fetch.calls[2].json, { phone: '+33600000000', token: '123456' });
    assert.ok(sms.data.session);

    await auth.verifyOtp({ type: 'invite', email: 'a@b.c', token: 't', password: 'Passw0rd!' });
    assert.equal(fetch.calls[3].url, `${URL}/auth/v1/verify`);
    assert.deepEqual(fetch.calls[3].json, { type: 'invite', email: 'a@b.c', token: 't', password: 'Passw0rd!' });
  });

  it('returns the SSO url without navigating when asked', async () => {
    const { auth, fetch } = setup(() => ({ url: 'https://idp.test/auth', provider: { id: 'p', type: 'oidc', name: 'Corp' } }));
    const { data } = await auth.signInWithSSO({ domain: 'corp.test', redirectTo: 'https://app.test/auth/sso', skipBrowserRedirect: true });
    assert.equal(data.url, 'https://idp.test/auth');
    assert.deepEqual(fetch.calls[0].json, { domain: 'corp.test', redirect_to: 'https://app.test/auth/sso' });
  });

  it('exchanges the SSO code for a session', async () => {
    const { auth, fetch } = setup(() => tokenBody());
    const { data } = await auth.exchangeSsoCode('abc');
    assert.equal(fetch.calls[0].url, `${URL}/auth/v1/sso/exchange`);
    assert.ok(data.session);
  });

  it('MFA: enroll, challenge, and verify adopts the aal2 tokens', async () => {
    const { auth, fetch } = setup((req) => {
      if (req.url.includes('/token')) return tokenBody({ mfa_required: true });
      if (req.url.endsWith('/factors/f1/challenge')) return { id: 'c1', type: 'totp', expires_at: 1 };
      if (req.url.endsWith('/factors/f1/verify')) return { factor_id: 'f1', aal: 'aal2', session_id: 's', ...tokenBody({ access_token: fakeJwt({ aal: 'aal2' }), refresh_token: 'r-aal2', aal: 'aal2' }) };
      return {};
    });
    const events = [];
    auth.onAuthStateChange((event) => events.push(event));
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    assert.deepEqual((await auth.mfa.getAuthenticatorAssuranceLevel()).data, { currentLevel: 'aal1', nextLevel: 'aal2' });

    const result = await auth.mfa.challengeAndVerify({ factorId: 'f1', code: '123456' });
    assert.equal(result.data.aal, 'aal2');
    assert.deepEqual(fetch.calls.at(-1).json, { code: '123456', challenge_id: 'c1' });
    assert.equal(auth.peek().refresh_token, 'r-aal2');
    assert.equal(events.at(-1), 'MFA_CHALLENGE_VERIFIED');
    assert.deepEqual((await auth.mfa.getAuthenticatorAssuranceLevel()).data, { currentLevel: 'aal2', nextLevel: 'aal2' });
  });

  it('MFA: a wrong code is a typed error', async () => {
    const { auth } = setup((req) => (req.url.endsWith('/challenge') ? { id: 'c1', type: 'totp', expires_at: 1 } : json({ message: 'Wrong code', code: 'invalid_code' }, { status: 422 })));
    const { error } = await auth.mfa.challengeAndVerify({ factorId: 'f1', code: '000000' });
    assert.equal(error.code, 'invalid_code');
  });

  it('lists factors by type', async () => {
    const { auth } = setup(() => ({
      factors: [
        { id: '1', type: 'totp', status: 'verified' },
        { id: '2', type: 'totp', status: 'unverified' },
        { id: 'email', type: 'email', status: 'verified' }
      ],
      aal: 'aal1',
      recovery_codes_remaining: 8
    }));
    const { data } = await auth.mfa.listFactors();
    assert.equal(data.totp.length, 1);
    assert.equal(data.email.length, 1);
    assert.equal(data.recoveryCodesRemaining, 8);
  });

  it('passkeys: the sign-in options are public and the result opens a session', async () => {
    const { auth, fetch } = setup((req) => (req.url.endsWith('/sign-in/options') ? { handle: 'h', options: { challenge: 'x' } } : tokenBody()));
    const options = await auth.passkeys.signInOptions('a@b.c');
    assert.equal(options.data.handle, 'h');
    const { data } = await auth.passkeys.signInWithCredential('h', { id: 'i', rawId: 'i', type: 'public-key', clientExtensionResults: {}, response: {} });
    assert.ok(data.session);
    assert.equal(fetch.calls[1].url, `${URL}/auth/v1/passkeys/sign-in`);
    assert.equal((await auth.passkeys.signIn()).error.code, 'webauthn_unsupported'); // Node: no navigator.credentials
  });

  it('admin: invite and ban use the admin routes', async () => {
    const { auth, fetch } = setup(() => ({ message: 'ok' }));
    await auth.admin.inviteUserByEmail('n@b.c', { role: 'user', firstName: 'N' });
    await auth.admin.banUser(5, '24h');
    assert.equal(fetch.calls[0].url, `${URL}/auth/v1/admin/invite`);
    assert.deepEqual(fetch.calls[0].json, { email: 'n@b.c', role: 'user', first_name: 'N' });
    assert.equal(fetch.calls[1].url, `${URL}/auth/v1/admin/users/5/ban`);
    assert.deepEqual(fetch.calls[1].json, { duration: '24h' });
  });

  it('a failing listener does not break the others', async () => {
    const { auth } = setup(() => tokenBody());
    let seen = 0;
    auth.onAuthStateChange(() => {
      throw new Error('boom');
    });
    auth.onAuthStateChange(() => seen++);
    await auth.signInWithPassword({ email: 'a@b.c', password: 'x' });
    assert.ok(seen >= 2);
  });

  it('exports AuthClient for standalone use', () => {
    assert.equal(typeof AuthClient, 'function');
  });
});
