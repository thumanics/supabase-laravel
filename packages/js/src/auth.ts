import { AuthError } from './errors.js';
import { ClientContext, Transport, attempt, buildQuery, joinUrl, readBody } from './http.js';
import { decodeJwt } from './jwt.js';
import { AuthMfaApi, AuthPasskeyApi } from './auth-mfa.js';
import { bufferToBase64Url } from './webauthn.js';
import {
  AdminFactor,
  AdminUserAttributes,
  AuthChangeEvent,
  AuthClientOptions,
  AuthFlowType,
  AuthResult,
  AuthStateChangeCallback,
  BanDuration,
  DeviceSession,
  GenerateLinkParams,
  GenerateLinkProperties,
  InviteUserOptions,
  PageParams,
  Session,
  SignOutScope,
  SignUpCredentials,
  SsoSignInParams,
  SsoStart,
  Subscription,
  SupportedStorage,
  TokenResponse,
  User,
  UserAttributes,
  UserIdentity,
  UserList
} from './auth-types.js';

/** In-memory storage: the default outside browsers, and with `persistSession: false`. */
export class MemoryStorage implements SupportedStorage {
  private readonly items = new Map<string, string>();

  getItem(key: string): string | null {
    return this.items.get(key) ?? null;
  }

  setItem(key: string, value: string): void {
    this.items.set(key, value);
  }

  removeItem(key: string): void {
    this.items.delete(key);
  }
}

function browserStorage(): SupportedStorage | null {
  try {
    const storage = (globalThis as { localStorage?: SupportedStorage }).localStorage;
    if (!storage) {
      return null;
    }
    const probe = '__supabase_laravel_probe__';
    storage.setItem(probe, '1');
    storage.removeItem(probe);
    return storage;
  } catch {
    return null;
  }
}

const nowSeconds = (): number => Math.floor(Date.now() / 1000);

/** Suffix of the stored verifier of a recovery: its exchange announces PASSWORD_RECOVERY. */
const RECOVERY_SUFFIX = '/PASSWORD_RECOVERY';

type PkceParams = { code_challenge?: string; code_challenge_method?: string };

/** RFC 7636 verifier: 48 random bytes, 64 base64url characters. */
function generateVerifier(): string {
  return bufferToBase64Url(globalThis.crypto.getRandomValues(new Uint8Array(48)));
}

/** S256 challenge of the verifier; null where Web Crypto has no `subtle` (insecure context). */
async function s256Challenge(verifier: string): Promise<string | null> {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle) {
    return null;
  }
  return bufferToBase64Url(await subtle.digest('SHA-256', new TextEncoder().encode(verifier)));
}

/**
 * `supabase.auth` for /auth/v1: password, magic link, phone OTP, SSO,
 * passkeys, MFA, devices. Sessions are Bearer tokens (access JWT + rotating
 * refresh token), kept in `storage` and refreshed before they expire.
 */
export class AuthClient {
  readonly mfa: AuthMfaApi;
  readonly passkeys: AuthPasskeyApi;
  readonly admin: AuthAdminApi;

  private session: Session | null = null;
  private ready: Promise<void> | null = null;
  private refreshing: Promise<AuthResult<Session>> | null = null;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private readonly listeners = new Map<symbol, AuthStateChangeCallback>();
  private readonly storage: SupportedStorage;
  private readonly storageKey: string;
  private readonly autoRefresh: boolean;
  private readonly margin: number;
  private readonly retryDelay: number;
  private readonly flowType: AuthFlowType;
  /** @internal */
  readonly transport: Transport<AuthError>;
  /** @internal */
  readonly url: string;
  private readonly baseHeaders: Record<string, string>;

  constructor(options: AuthClientOptions) {
    this.url = options.url.replace(/\/+$/, '');
    this.autoRefresh = options.autoRefreshToken ?? true;
    this.margin = options.refreshMargin ?? 60;
    this.retryDelay = options.refreshRetryDelay ?? 10_000;
    this.flowType = options.flowType ?? 'implicit';
    this.storageKey = options.storageKey ?? `sl-${hostOf(this.url)}-auth-token`;
    this.storage = options.storage ?? ((options.persistSession ?? true) ? browserStorage() : null) ?? new MemoryStorage();
    this.baseHeaders = { ...(options.apiKey ? { apikey: options.apiKey } : {}), ...options.headers };

    const context: ClientContext = {
      fetch: options.fetch,
      headers: async () => {
        const { data } = await this.getSession();
        return { ...this.baseHeaders, ...(data.session ? { Authorization: `Bearer ${data.session.access_token}` } : {}) };
      }
    };
    this.transport = new Transport(context, AuthError);
    this.mfa = new AuthMfaApi(this);
    this.passkeys = new AuthPasskeyApi(this);
    this.admin = new AuthAdminApi(this);

    void this.initialize();
  }

  // ---- Session ---------------------------------------------------------------

  /** The current session, refreshed first when it is about to expire. */
  async getSession(): Promise<{ data: { session: Session | null } }> {
    await this.initialize();
    if (this.session && this.autoRefresh && this.expiresSoon(this.session)) {
      const result = await this.refreshSession();
      if (result.error && this.session && this.session.expires_at <= nowSeconds()) {
        // The server could not be reached and the token is dead: callers see no session.
        return { data: { session: null } };
      }
    }
    return { data: { session: this.session } };
  }

  /** Access token of the session (refreshed if needed), or null. Used by the other services. */
  async getAccessToken(): Promise<string | null> {
    const { data } = await this.getSession();
    return data.session?.access_token ?? null;
  }

  /** Reads the user from the server (GET /user) and updates the stored one. */
  getUser(): Promise<AuthResult<User>> {
    return this.call(async () => this.keepUser(userOf(await this.transport.json<User | { user: User }>(joinUrl(this.url, 'user')))));
  }

  /**
   * PUT /user (`updateUser` of supabase-js): `data` is merged into
   * `user_metadata`, a new `email` waits for the link mailed to it, a new
   * `phone` must be verified again. `password`, `email` and a new `phone`
   * need a recent authentication (`reauthenticate()` first, else
   * `reauthentication_required`). Updates the stored user and announces
   * USER_UPDATED.
   */
  async updateUser(attributes: UserAttributes): Promise<AuthResult<{ user: User }>> {
    await this.initialize();
    return this.call(async () => {
      const body = await this.transport.json<User | { user: User }>(joinUrl(this.url, 'user'), { method: 'PUT', json: attributes });
      const user = await this.keepUser(userOf(body));
      await this.emit('USER_UPDATED');
      return { user };
    });
  }

  /** The identities linked to the account (`user.identities`, read from GET /user). */
  async getUserIdentities(): Promise<AuthResult<{ identities: UserIdentity[] }>> {
    const { data, error } = await this.getUser();
    if (error) {
      return { data: null, error };
    }
    const identities = Array.isArray(data.identities) ? (data.identities as UserIdentity[]) : [];
    return { data: { identities }, error: null };
  }

  /** Adopts tokens obtained elsewhere (a refresh token is enough: it is exchanged). */
  async setSession(tokens: { refresh_token: string }): Promise<AuthResult<Session>> {
    await this.initialize();
    return this.refreshWith(tokens.refresh_token, 'SIGNED_IN');
  }

  /** Rotates the refresh token now. One refresh at a time: concurrent calls share it. */
  async refreshSession(): Promise<AuthResult<Session>> {
    await this.initialize();
    const token = this.session?.refresh_token;
    if (!token) {
      return { data: null, error: new AuthError('No session to refresh.', 401, 'no_session') };
    }
    return this.refreshWith(token, 'TOKEN_REFRESHED');
  }

  onAuthStateChange(callback: AuthStateChangeCallback): { data: { subscription: Subscription } } {
    const id = Symbol('auth-subscription');
    this.listeners.set(id, callback);
    void this.initialize().then(() => {
      if (this.listeners.has(id)) {
        void this.safely(callback, 'INITIAL_SESSION', this.session);
      }
    });
    return { data: { subscription: { id, unsubscribe: () => void this.listeners.delete(id) } } };
  }

  // ---- Sign in ---------------------------------------------------------------

  /** Password grant (POST /token). The account may still owe a second factor: see `mfa`. */
  signInWithPassword(credentials: { email: string; password: string; deviceName?: string }): Promise<AuthResult<{ session: Session; user: User | null }>> {
    return this.tokenCall(
      () =>
        this.transport.json<TokenResponse>(joinUrl(this.url, 'token'), {
          method: 'POST',
          query: { grant_type: 'password' },
          json: { email: credentials.email, password: credentials.password, device_name: credentials.deviceName },
          anonymous: true,
          headers: this.baseHeaders
        })
    );
  }

  /**
   * POST /signup. When the address must be confirmed the answer has no
   * session (`session: null`): the link of the e-mail confirms it (with
   * `flowType: 'pkce'` it lands with `?code=`, see `exchangeCodeForSession`).
   */
  async signUp(credentials: SignUpCredentials): Promise<AuthResult<{ user: User | null; session: Session | null }>> {
    const pkce = await this.startPkce();
    const result = await this.call(() =>
      this.transport.json<Partial<TokenResponse> & User>(joinUrl(this.url, 'signup'), {
        method: 'POST',
        query: { redirect_to: credentials.options?.emailRedirectTo },
        json: { email: credentials.email, password: credentials.password, data: credentials.options?.data, ...pkce },
        anonymous: true,
        headers: this.baseHeaders
      })
    );
    if (result.error) {
      return result;
    }
    const body = result.data;
    if (typeof body.access_token !== 'string') {
      return { data: { user: body, session: null }, error: null };
    }
    // No confirmation asked: the session is there, the verifier is of no use.
    await this.forgetVerifier();
    await this.initialize();
    const session = await this.adopt(body as TokenResponse, 'SIGNED_IN');
    return { data: { user: session.user, session }, error: null };
  }

  /** An anonymous user and its session (POST /signup without credentials), once an administrator allowed it. */
  signInAnonymously(credentials: { options?: { data?: Record<string, unknown> } } = {}): Promise<AuthResult<{ session: Session; user: User | null }>> {
    return this.tokenCall(() =>
      this.transport.json<TokenResponse>(joinUrl(this.url, 'signup'), {
        method: 'POST',
        json: { data: credentials.options?.data ?? {} },
        anonymous: true,
        headers: this.baseHeaders
      })
    );
  }

  /**
   * Magic link by e-mail (`{ email }`, POST /magiclink) or code by text
   * message (`{ phone }`, POST /otp). `emailRedirectTo`: where the link lands.
   */
  async signInWithOtp(params: { email: string; options?: { emailRedirectTo?: string } } | { phone: string }): Promise<AuthResult<{ message: string }>> {
    if (!('email' in params)) {
      return this.call(() =>
        this.transport.json<{ message: string }>(joinUrl(this.url, 'otp'), { method: 'POST', json: params, anonymous: true, headers: this.baseHeaders })
      );
    }
    const pkce = await this.startPkce();
    return this.call(() =>
      this.transport.json<{ message: string }>(joinUrl(this.url, 'magiclink'), {
        method: 'POST',
        query: { redirect_to: params.options?.emailRedirectTo },
        json: { email: params.email, ...pkce },
        anonymous: true,
        headers: this.baseHeaders
      })
    );
  }

  /**
   * POST /recover: e-mails the link that lets the person choose a new
   * password. With `flowType: 'pkce'` it lands on `redirectTo` with
   * `?code=`; `exchangeCodeForSession` then opens the session (event
   * PASSWORD_RECOVERY) that sets the password.
   */
  async resetPasswordForEmail(email: string, options: { redirectTo?: string } = {}): Promise<AuthResult<Record<string, never>>> {
    const pkce = await this.startPkce(true);
    return this.call(async () => {
      await this.transport.json(joinUrl(this.url, 'recover'), {
        method: 'POST',
        query: { redirect_to: options.redirectTo },
        json: { email, ...pkce },
        anonymous: true,
        headers: this.baseHeaders
      });
      return {};
    });
  }

  /**
   * PKCE: trades the `code` of the redirect URL, with the verifier this
   * client kept when the flow started, for a session
   * (POST /token?grant_type=pkce). The verifier is forgotten once used.
   */
  async exchangeCodeForSession(authCode: string): Promise<AuthResult<{ session: Session; user: User | null }>> {
    const stored = await this.readVerifier();
    if (!stored) {
      return {
        data: null,
        error: new AuthError('PKCE code verifier not found in storage: the flow was started by another client or browser.', 400, 'pkce_code_verifier_not_found')
      };
    }
    const recovery = stored.endsWith(RECOVERY_SUFFIX);
    const verifier = recovery ? stored.slice(0, -RECOVERY_SUFFIX.length) : stored;
    const result = await this.call(() =>
      this.transport.json<TokenResponse>(joinUrl(this.url, 'token'), {
        method: 'POST',
        query: { grant_type: 'pkce' },
        json: { auth_code: authCode, code_verifier: verifier },
        anonymous: true,
        headers: this.baseHeaders
      })
    );
    if (result.error) {
      return result;
    }
    await this.forgetVerifier();
    await this.initialize();
    const session = await this.adopt(result.data, recovery ? 'PASSWORD_RECOVERY' : 'SIGNED_IN');
    return { data: { session, user: session.user }, error: null };
  }

  /**
   * Confirms a magic link or an invitation (`type: 'magiclink' | 'invite'`,
   * with `email` and `token`; an invitation also takes the `password` the
   * person chooses), or a text message code (`type: 'sms'`, `phone`, `token`).
   */
  verifyOtp(
    params:
      | { type: 'magiclink' | 'invite'; email: string; token: string; password?: string }
      | { type: 'sms'; phone: string; token: string }
  ): Promise<AuthResult<{ session: Session; user: User | null }>> {
    const sms = params.type === 'sms';
    return this.tokenCall(() =>
      this.transport.json<TokenResponse>(joinUrl(this.url, sms ? 'otp/verify' : 'verify'), {
        method: 'POST',
        json: sms ? { phone: params.phone, token: params.token } : params,
        anonymous: true,
        headers: this.baseHeaders
      })
    );
  }

  /** Single sign-on (OIDC/SAML): finds the provider, returns where to send the browser. */
  async signInWithSSO(params: SsoSignInParams): Promise<AuthResult<SsoStart>> {
    const result = await this.call(() =>
      this.transport.json<SsoStart>(joinUrl(this.url, 'sso'), {
        method: 'POST',
        json: { email: params.email, domain: params.domain, provider_id: params.providerId, redirect_to: params.redirectTo },
        anonymous: true,
        headers: this.baseHeaders
      })
    );
    const location = (globalThis as { location?: { assign(url: string): void } }).location;
    if (result.data && !params.skipBrowserRedirect && location) {
      location.assign(result.data.url);
    }
    return result;
  }

  /** Exchanges the one-time `code` the SSO callback put in the redirect URL for a session. */
  exchangeSsoCode(code: string): Promise<AuthResult<{ session: Session; user: User | null }>> {
    return this.tokenCall(() =>
      this.transport.json<TokenResponse>(joinUrl(this.url, 'sso/exchange'), { method: 'POST', json: { code }, anonymous: true, headers: this.baseHeaders })
    );
  }

  /**
   * Social provider (Socialite): the URL to open, `GET /authorize?provider=`.
   * Asynchronous, as in supabase-js: with `flowType: 'pkce'` the challenge
   * is computed and its verifier stored first.
   */
  async signInWithOAuth(params: {
    provider: string;
    skipBrowserRedirect?: boolean;
    options?: { redirectTo?: string; skipBrowserRedirect?: boolean };
  }): Promise<{ data: { provider: string; url: string } }> {
    const pkce = await this.startPkce();
    const url = `${joinUrl(this.url, 'authorize')}${buildQuery({ provider: params.provider, redirect_to: params.options?.redirectTo, ...pkce })}`;
    const location = (globalThis as { location?: { assign(url: string): void } }).location;
    if (!(params.skipBrowserRedirect ?? params.options?.skipBrowserRedirect) && location) {
      location.assign(url);
    }
    return { data: { provider: params.provider, url } };
  }

  /** Short-lived proof of the password or of a factor code, needed by sensitive actions. */
  reauthenticate(params: { password: string } | { factorId: string; code: string }): Promise<AuthResult<Record<string, unknown>>> {
    const json = 'password' in params ? { password: params.password } : { factor_id: params.factorId, code: params.code };
    return this.call(() => this.transport.json<Record<string, unknown>>(joinUrl(this.url, 'reauthenticate'), { method: 'POST', json }));
  }

  // ---- Sign out and devices ---------------------------------------------------

  /** `local` (this device), `global` (every device) or `others`. The local session is always dropped, except for `others`. */
  async signOut(options: { scope?: SignOutScope } = {}): Promise<{ error: AuthError | null }> {
    await this.initialize();
    const scope = options.scope ?? 'local';
    let error: AuthError | null = null;
    if (this.session) {
      const result = await this.call(() => this.transport.json(joinUrl(this.url, 'logout'), { method: 'POST', query: { scope } }));
      // 401: the session was already revoked, which is what was asked.
      if (result.error && result.error.status !== 401) {
        error = result.error;
      }
    }
    if (scope !== 'others') {
      await this.clear('SIGNED_OUT');
    }
    return { error };
  }

  listSessions(): Promise<AuthResult<DeviceSession[]>> {
    return this.call(async () => (await this.transport.json<{ sessions: DeviceSession[] }>(joinUrl(this.url, 'sessions'))).sessions ?? []);
  }

  revokeSession(id: string): Promise<AuthResult<{ id: string }>> {
    return this.call(() => this.transport.json<{ id: string }>(joinUrl(this.url, `sessions/${encodeURIComponent(id)}`), { method: 'DELETE' }));
  }

  // ---- Internals --------------------------------------------------------------

  /** @internal Resolves a call to `{ data, error }`. */
  call<T>(run: () => Promise<T>): Promise<AuthResult<T>> {
    return attempt(AuthError, run);
  }

  /** @internal Adopts the tokens of a response and announces the change. */
  async adopt(body: TokenResponse, event: AuthChangeEvent): Promise<Session> {
    const session = toSession(body, this.session?.user ?? null);
    this.session = session;
    await this.persist();
    this.schedule();
    await this.emit(event);
    return session;
  }

  /** @internal Current session without refreshing (assurance level reads). */
  peek(): Session | null {
    return this.session;
  }

  private async tokenCall(run: () => Promise<TokenResponse>): Promise<AuthResult<{ session: Session; user: User | null }>> {
    const result = await this.call(run);
    if (result.error) {
      return result;
    }
    await this.initialize();
    const session = await this.adopt(result.data, 'SIGNED_IN');
    return { data: { session, user: session.user }, error: null };
  }

  /**
   * With `flowType: 'pkce'`: a new verifier, kept in `storage` (marked for
   * a recovery), and the challenge to send; nothing otherwise. Without
   * `crypto.subtle` the verifier itself is sent (`plain`).
   */
  private async startPkce(recovery = false): Promise<PkceParams> {
    if (this.flowType !== 'pkce') {
      return {};
    }
    const verifier = generateVerifier();
    try {
      await this.storage.setItem(this.verifierKey(), recovery ? `${verifier}${RECOVERY_SUFFIX}` : verifier);
    } catch {
      // Storage unavailable: the exchange will report the missing verifier.
    }
    const challenge = await s256Challenge(verifier);
    return challenge ? { code_challenge: challenge, code_challenge_method: 's256' } : { code_challenge: verifier, code_challenge_method: 'plain' };
  }

  private verifierKey(): string {
    return `${this.storageKey}-code-verifier`;
  }

  private async readVerifier(): Promise<string | null> {
    try {
      return (await this.storage.getItem(this.verifierKey())) || null;
    } catch {
      return null;
    }
  }

  private async forgetVerifier(): Promise<void> {
    try {
      await this.storage.removeItem(this.verifierKey());
    } catch {
      // Nothing was kept.
    }
  }

  private initialize(): Promise<void> {
    this.ready ??= (async () => {
      const stored = await this.read();
      if (!stored) {
        return;
      }
      this.session = stored;
      if (this.autoRefresh && this.expiresSoon(stored)) {
        await this.refreshWith(stored.refresh_token, 'TOKEN_REFRESHED', false);
      } else {
        this.schedule();
      }
    })();
    return this.ready;
  }

  private expiresSoon(session: Session): boolean {
    return session.expires_at - this.margin <= nowSeconds();
  }

  private refreshWith(refreshToken: string, event: AuthChangeEvent, announce = true): Promise<AuthResult<Session>> {
    this.refreshing ??= (async (): Promise<AuthResult<Session>> => {
      const result = await this.call(() =>
        this.transport.json<TokenResponse>(joinUrl(this.url, 'token'), {
          method: 'POST',
          query: { grant_type: 'refresh_token' },
          json: { refresh_token: refreshToken },
          anonymous: true,
          headers: this.baseHeaders
        })
      );
      if (result.error) {
        if (result.error.status === 0 || result.error.status >= 500) {
          // Unreachable server: keep the session, try again soon.
          this.schedule(this.retryDelay);
        } else {
          // Rejected (revoked, reused, banned...): the session is over.
          await this.clear('SIGNED_OUT');
        }
        return result;
      }
      const session = toSession(result.data, this.session?.user ?? null);
      this.session = session;
      await this.persist();
      this.schedule();
      if (announce) {
        await this.emit(event);
      }
      return { data: session, error: null };
    })().finally(() => {
      this.refreshing = null;
    });
    return this.refreshing;
  }

  /** Arms the timer that refreshes the token `margin` seconds before it ends. */
  private schedule(delayMs?: number): void {
    this.unschedule();
    if (!this.autoRefresh || !this.session) {
      return;
    }
    const delay = delayMs ?? Math.max(0, (this.session.expires_at - this.margin - nowSeconds()) * 1000);
    this.timer = setTimeout(() => {
      this.timer = null;
      void this.refreshSession();
    }, delay);
    (this.timer as { unref?: () => void }).unref?.();
  }

  private unschedule(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }

  private async clear(event: AuthChangeEvent): Promise<void> {
    this.unschedule();
    const had = this.session !== null;
    this.session = null;
    try {
      await this.storage.removeItem(this.storageKey);
    } catch {
      // Storage unavailable: nothing was kept anyway.
    }
    if (had) {
      await this.emit(event);
    }
  }

  /** Stores the user read from the server in the session, if there is one. */
  private async keepUser(user: User): Promise<User> {
    if (this.session) {
      this.session = { ...this.session, user };
      await this.persist();
    }
    return user;
  }

  private async persist(): Promise<void> {
    try {
      if (this.session) {
        await this.storage.setItem(this.storageKey, JSON.stringify(this.session));
      }
    } catch {
      // Private mode, quota: the session lives on in memory.
    }
  }

  private async read(): Promise<Session | null> {
    try {
      const raw = await this.storage.getItem(this.storageKey);
      if (!raw) {
        return null;
      }
      const value = JSON.parse(raw) as Partial<Session>;
      return typeof value.access_token === 'string' && typeof value.refresh_token === 'string' && typeof value.expires_at === 'number' ? (value as Session) : null;
    } catch {
      return null;
    }
  }

  private async emit(event: AuthChangeEvent): Promise<void> {
    await Promise.all([...this.listeners.values()].map((callback) => this.safely(callback, event, this.session)));
  }

  private async safely(callback: AuthStateChangeCallback, event: AuthChangeEvent, session: Session | null): Promise<void> {
    try {
      await callback(event, session);
    } catch {
      // A failing listener must not break the others or the refresh.
    }
  }
}

/** GET and PUT /user answer the GoTrue user at the top level; `{ user }` is accepted too. */
function userOf(body: User | { user: User }): User {
  const wrapped = (body as { user?: unknown }).user;
  return wrapped !== null && typeof wrapped === 'object' && !('id' in body) ? (wrapped as User) : (body as User);
}

function toSession(body: TokenResponse, previousUser: User | null): Session {
  const claims = decodeJwt(body.access_token);
  const aal = body.aal ?? ((claims?.['aal'] as Session['aal'] | undefined) ?? null);
  return {
    access_token: body.access_token,
    refresh_token: body.refresh_token,
    token_type: 'bearer',
    expires_in: body.expires_in,
    expires_at: body.expires_at ?? nowSeconds() + body.expires_in,
    aal,
    mfa_required: body.mfa_required ?? false,
    user: body.user ?? previousUser
  };
}

function hostOf(url: string): string {
  try {
    return new URL(url).host;
  } catch {
    return 'default';
  }
}

/**
 * `auth.admin`: for an administrator session. Writes need a recent
 * authentication (`auth.reauthenticate()` first: `reauthentication_required`).
 * The server also takes a project's secret key without a session (Supabase's
 * service_role), sent by a client that is not a browser.
 */
export class AuthAdminApi {
  constructor(private readonly auth: AuthClient) {}

  inviteUserByEmail(email: string, options: InviteUserOptions = {}): Promise<AuthResult<{ user: User; reinvited: boolean }>> {
    return this.auth.call(() =>
      this.auth.transport.json(joinUrl(this.auth.url, 'admin/invite'), {
        method: 'POST',
        json: { email, role: options.role, first_name: options.firstName, last_name: options.lastName }
      })
    );
  }

  listUserSessions(userId: number | string): Promise<AuthResult<DeviceSession[]>> {
    return this.auth.call(async () => (await this.auth.transport.json<{ sessions: DeviceSession[] }>(joinUrl(this.auth.url, `admin/users/${userId}/sessions`))).sessions ?? []);
  }

  /** One device (`sessionId`) or all of them. */
  signOutUser(userId: number | string, sessionId?: string): Promise<AuthResult<Record<string, unknown>>> {
    const path = sessionId ? `admin/users/${userId}/sessions/${encodeURIComponent(sessionId)}` : `admin/users/${userId}/sessions`;
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, path), { method: 'DELETE' }));
  }

  banUser(userId: number | string, duration: BanDuration): Promise<AuthResult<{ banned_until: string | null }>> {
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, `admin/users/${userId}/ban`), { method: 'POST', json: { duration } }));
  }

  unbanUser(userId: number | string): Promise<AuthResult<{ banned_until: string | null }>> {
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, `admin/users/${userId}/unban`), { method: 'POST', json: {} }));
  }

  /** Removes every second factor of an account. */
  resetUserFactors(userId: number | string): Promise<AuthResult<Record<string, unknown>>> {
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, `admin/users/${userId}/factors`), { method: 'DELETE' }));
  }

  /** One page of the accounts, with the pagination of the `Link` and `X-Total-Count` headers. */
  listUsers(params: PageParams = {}): Promise<AuthResult<UserList>> {
    return this.auth.call(async () => {
      const response = await this.auth.transport.raw(joinUrl(this.auth.url, 'admin/users'), {
        query: { page: params.page, per_page: params.perPage }
      });
      const body = ((await readBody(response)) ?? {}) as { users?: User[]; aud?: string };
      const pages: Record<string, number> = {};
      for (const part of (response.headers.get('link') ?? '').split(',')) {
        const page = /[?&]page=(\d+)/.exec(part);
        const rel = /rel="([a-z]+)"/.exec(part);
        if (page && rel) {
          pages[rel[1]] = Number(page[1]);
        }
      }
      const total = Number(response.headers.get('x-total-count') ?? 0);
      return {
        users: body.users ?? [],
        aud: body.aud ?? 'authenticated',
        nextPage: pages['next'] ?? null,
        lastPage: pages['last'] ?? 0,
        total: Number.isFinite(total) ? total : 0
      };
    });
  }

  createUser(attributes: AdminUserAttributes): Promise<AuthResult<{ user: User }>> {
    return this.auth.call(async () => ({ user: await this.auth.transport.json<User>(joinUrl(this.auth.url, 'admin/users'), { method: 'POST', json: attributes }) }));
  }

  getUserById(userId: number | string): Promise<AuthResult<{ user: User }>> {
    return this.auth.call(async () => ({ user: await this.auth.transport.json<User>(joinUrl(this.auth.url, `admin/users/${userId}`)) }));
  }

  updateUserById(userId: number | string, attributes: AdminUserAttributes): Promise<AuthResult<{ user: User }>> {
    return this.auth.call(async () => ({ user: await this.auth.transport.json<User>(joinUrl(this.auth.url, `admin/users/${userId}`), { method: 'PUT', json: attributes }) }));
  }

  /** `shouldSoftDelete` needs a user model with soft deletes on the server. */
  deleteUser(userId: number | string, shouldSoftDelete = false): Promise<AuthResult<Record<string, unknown>>> {
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, `admin/users/${userId}`), { method: 'DELETE', json: { should_soft_delete: shouldSoftDelete } }));
  }

  /** The link of a flow, answered instead of e-mailed (`properties` and `user`, as supabase-js). */
  generateLink(params: GenerateLinkParams): Promise<AuthResult<{ properties: GenerateLinkProperties; user: User }>> {
    return this.auth.call(async () => {
      const body = await this.auth.transport.json<GenerateLinkProperties & User>(joinUrl(this.auth.url, 'admin/generate_link'), {
        method: 'POST',
        query: { redirect_to: params.options?.redirectTo },
        json: { type: params.type, email: params.email, password: params.password, new_email: params.newEmail, data: params.options?.data }
      });
      const { action_link, email_otp, hashed_token, redirect_to, verification_type, ...user } = body;
      return { properties: { action_link, email_otp, hashed_token, redirect_to, verification_type }, user: user as User };
    });
  }

  /** `auth.admin.mfa`: the factors of any account. */
  readonly mfa = {
    listFactors: (params: { userId: number | string }): Promise<AuthResult<{ factors: AdminFactor[] }>> =>
      this.auth.call(async () => ({ factors: await this.auth.transport.json<AdminFactor[]>(joinUrl(this.auth.url, `admin/users/${params.userId}/factors`)) })),
    deleteFactor: (params: { userId: number | string; id: string }): Promise<AuthResult<AdminFactor>> =>
      this.auth.call(() =>
        this.auth.transport.json<AdminFactor>(joinUrl(this.auth.url, `admin/users/${params.userId}/factors/${encodeURIComponent(params.id)}`), { method: 'DELETE' })
      )
  };
}
