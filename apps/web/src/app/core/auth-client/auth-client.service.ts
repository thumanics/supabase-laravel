import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, NgZone, OnDestroy, computed, inject, signal } from '@angular/core';
import { Observable, Subject, firstValueFrom } from 'rxjs';
import { isNetworkFailure } from '../offline/connectivity.service';
import { PendingSignOutService } from '../offline/pending-signout.service';
import { PLATFORM_CONSOLE } from '../platform-console';
import { SessionSnapshotService } from '../offline/session-snapshot.service';
import { AuthBroadcast } from './auth-broadcast';
import { AUTH_BROADCAST_CHANNEL, AUTH_STATUS_URL, AUTH_URL } from './auth-client.config';
import { captchaOptions } from '../captcha/captcha.types';
import { runAuthRequest, toAuthError } from './auth-http';
import { AuthAdminApi } from './auth-admin-api';
import { AuthMfaApi } from './auth-mfa-api';
import { AuthPasskeyApi } from './auth-passkey-api';
import {
  SsoLoginProvider,
  SsoSignInParams,
  SsoStart,
  AuthChangeEvent,
  AuthError,
  AuthResult,
  AuthSession,
  AuthStateChange,
  AuthStateChangeCallback,
  AuthStatus,
  AuthStatusPayload,
  AuthSubscription,
  AuthUser,
  AuthUserResponse,
  GoTrueUserPayload,
  AuthenticatorAssurance,
  DeviceSession,
  Factor,
  SignOutScope
} from './auth-client.types';

/** Rejection of a session check that was held back by an owed sign-out. */
const SIGN_OUT_PENDING = Symbol('sign-out-pending');

/** Events another tab must hear about. */
const SHARED_EVENTS: ReadonlySet<AuthChangeEvent> = new Set<AuthChangeEvent>([
  'SIGNED_IN',
  'SIGNED_OUT',
  'USER_UPDATED',
  'MFA_CHALLENGE_VERIFIED'
]);

interface AuthState {
  status: AuthStatus;
  session: AuthSession | null;
}

interface SessionLoad {
  generation: number;
  promise: Promise<AuthResult<{ session: AuthSession | null }>>;
}

/**
 * Client of the auth brick, shaped like supabase-js `supabase.auth`
 * (https://supabase.com/docs/reference/javascript/auth-api), and the single
 * source of truth of the session state in the Angular app:
 *
 *   readonly user = inject(AuthClient).user;            // signal
 *   auth.onAuthStateChange((event, session) => ...);    // supabase-js events
 *   const { data, error } = await auth.mfa.challengeAndVerify({ factorId, code });
 *
 * The session itself is the HttpOnly Sanctum cookie (decision of the
 * programme): the client holds its STATE (user, aal, second factor pending),
 * read from GET /api/authenticate once, then kept current by the actions
 * that change it (login, OTP or factor verification, logout, 401) and by
 * the other tabs (BroadcastChannel). Guards read the signals; they do not
 * call the server on every navigation.
 *
 * Requests go through the app HttpClient: the interceptors add the cookie,
 * the X-XSRF-TOKEN header and the language.
 */
@Injectable({ providedIn: 'root' })
export class AuthClient implements OnDestroy {
  private readonly http = inject(HttpClient);
  private readonly zone = inject(NgZone);
  private readonly url = inject(AUTH_URL).replace(/\/+$/, '');
  private readonly statusUrl = inject(AUTH_STATUS_URL);
  private readonly snapshots = inject(SessionSnapshotService);
  private readonly pendingSignOut = inject(PendingSignOutService);
  /** The console of the platform: its host has no project session to ask for. */
  private readonly console = inject(PLATFORM_CONSOLE);

  private readonly state = signal<AuthState>({ status: 'loading', session: null });
  private readonly rawStatus = signal<AuthStatusPayload | null>(null);
  private readonly factorList = signal<Factor[] | null>(null);
  private readonly offlineFlag = signal(false);
  private readonly changes = new Subject<AuthStateChange>();

  /** Bumped by invalidate(): an answer started before it is not trusted. */
  private generation = 0;
  private loadedGeneration = -1;
  private load: SessionLoad | null = null;

  private readonly broadcast = new AuthBroadcast(inject(AUTH_BROADCAST_CHANNEL), (event) =>
    this.zone.run(() => this.onOtherTab(event))
  );

  readonly status = computed(() => this.state().status);
  readonly session = computed(() => this.state().session);
  readonly user = computed<AuthUser | null>(() => this.state().session?.user ?? null);
  /** The server answered at least once. */
  readonly ready = computed(() => this.state().status !== 'loading');
  /** Signed in AND second factor satisfied: the application is open. */
  readonly isAuthenticated = computed(() => this.state().status === 'signed_in');
  readonly mfaPending = computed(() => this.state().status === 'mfa_pending');
  readonly aal = computed(() => this.state().session?.aal ?? null);
  /**
   * The session was restored from the local snapshot because the server was
   * unreachable at start: nothing has confirmed it yet. Cleared once the
   * server answers (`confirmOfflineSession`), at sign-out and on a 401.
   */
  readonly offlineSession = this.offlineFlag.asReadonly();
  /**
   * This browser signed out (or locked) while the server could not be reached:
   * the server still has to be told. While true no session is established.
   */
  readonly signOutPending = this.pendingSignOut.pending;
  /** Factors of the account, once `mfa.listFactors()` ran (null before). */
  readonly factors = this.factorList.asReadonly();
  /** Last GET /api/authenticate payload, for the legacy AuthService only. */
  readonly statusPayload = this.rawStatus.asReadonly();

  /** Every change, with its origin (this tab or another one). */
  readonly changes$: Observable<AuthStateChange> = this.changes.asObservable();

  readonly mfa = new AuthMfaApi(this.http, this.url, {
    assurance: () => this.assurance(),
    onVerified: async () => {
      await this.reload('MFA_CHALLENGE_VERIFIED');
    },
    onUnenrolled: async () => {
      await this.reload();
    },
    setFactors: (factors) => this.factorList.set(factors)
  });

  /** Administration of the accounts (role admin): invitations, sessions, MFA reset, bans. */
  readonly admin = new AuthAdminApi(this.http, this.url);

  /** Passkeys (WebAuthn) of the account and sign-in with one; the ceremony is run by `PasskeyService`. */
  readonly passkeys = new AuthPasskeyApi(this.http, this.url, {
    onSignedIn: async () => {
      await this.reload('SIGNED_IN');
    }
  });

  ngOnDestroy(): void {
    this.broadcast.close();
    this.changes.complete();
  }

  // ---------------------------------------------------------------------
  // Session state
  // ---------------------------------------------------------------------

  /**
   * The current session, asking the server only when the state is unknown
   * or was invalidated (first navigation, after a login...). Concurrent
   * callers share one request.
   */
  getSession(): Promise<AuthResult<{ session: AuthSession | null }>> {
    // A sign-out the server has not heard of yet: every check goes through the
    // replay first (the login page loading, a guard), never the cached state.
    if (this.loadedGeneration === this.generation && this.ready() && !this.pendingSignOut.isPending()) {
      return Promise.resolve({ data: { session: this.session() }, error: null });
    }
    return this.fetchSession();
  }

  /**
   * Ask the server again whatever the cached state (e.g. after a long idle
   * period). Emits TOKEN_REFRESHED when nothing changed.
   */
  refreshSession(): Promise<AuthResult<{ session: AuthSession | null }>> {
    this.invalidate();
    return this.fetchSession();
  }

  /**
   * The cached state is out of date (a login, an OTP code or a 403
   * otp_required just changed it on the server): the next getSession()
   * asks the server.
   */
  invalidate(): void {
    this.generation++;
  }

  /**
   * The session ended (logout through the legacy /api/logout, 401 of an
   * expired session): forget it here and tell the other tabs.
   */
  notifySignedOut(): void {
    this.factorList.set(null);
    this.offlineFlag.set(false);
    void this.snapshots.clear();
    this.rawStatus.set({ status: false, user: null });
    this.loadedGeneration = ++this.generation;
    this.applyState(null, 'local', 'SIGNED_OUT');
  }

  /**
   * supabase-js `onAuthStateChange`: the callback first receives
   * INITIAL_SESSION (once the state is known), then every change.
   * https://supabase.com/docs/reference/javascript/auth-onauthstatechange
   */
  onAuthStateChange(callback: AuthStateChangeCallback): { data: { subscription: AuthSubscription } } {
    let active = true;
    const subscription = this.changes$.subscribe((change) => callback(change.event, change.session));

    if (this.ready()) {
      queueMicrotask(() => {
        if (active) {
          callback('INITIAL_SESSION', this.session());
        }
      });
    } else if (!this.load) {
      void this.getSession();
    }

    return {
      data: {
        subscription: {
          unsubscribe: () => {
            active = false;
            subscription.unsubscribe();
          }
        }
      }
    };
  }

  // ---------------------------------------------------------------------
  // packages/auth endpoints
  // ---------------------------------------------------------------------

  /** GET /auth/v1/user: user, session id, aal and factors, straight from the server. */
  getUser(): Promise<AuthResult<AuthUserResponse>> {
    // The server answers the GoTrue user at the top level (supabase-js
    // `getUser()` reads it there), with the state of the session beside it.
    return runAuthRequest(this.http.get<GoTrueUserPayload>(`${this.url}/user`), (payload) => {
      const { session_id, aal, mfa_required, factors, ...user } = payload;
      return {
        user,
        session_id: session_id ?? null,
        aal: aal ?? null,
        mfa_required: mfa_required === true,
        factors: factors ?? []
      };
    });
  }

  /** Devices of the account (GET /auth/v1/sessions). */
  listSessions(): Promise<AuthResult<DeviceSession[]>> {
    return runAuthRequest(this.http.get<{ sessions: DeviceSession[] }>(`${this.url}/sessions`), (res) => res.sessions);
  }

  /** Revoke one device; revoking the current one signs this browser out. */
  async revokeSession(id: string): Promise<AuthResult<{ id: string }>> {
    const current = (await this.listSessions()).data?.find((session) => session.current)?.id;
    const result = await runAuthRequest(
      this.http.delete<{ id?: string }>(`${this.url}/sessions/${encodeURIComponent(id)}`),
      () => ({ id })
    );
    if (result.data && id === current) {
      this.notifySignedOut();
    }
    return result;
  }

  /**
   * POST /auth/v1/reauthenticate: prove the identity again before an action
   * guarded by `auth.reauth` (error code `reauthentication_required`).
   */
  reauthenticate(params: { password: string }): Promise<AuthResult<{ reauthenticated_at: string | null }>> {
    return runAuthRequest(
      this.http.post<{ reauthenticated_at?: string | null }>(`${this.url}/reauthenticate`, { password: params.password }),
      (res) => ({ reauthenticated_at: res.reauthenticated_at ?? null })
    );
  }

  /**
   * POST /auth/v1/verify (supabase-js `verifyOtp`): follow a magic link or
   * accept an invitation (`type: 'invite'`, with the password the invited
   * person chooses). The link is spent by its first use; on success the
   * session is open in this browser.
   */
  async verifyOtp(params: {
    type: 'magiclink' | 'invite';
    token: string;
    email: string;
    password?: string;
  }): Promise<AuthResult<{ user: AuthUser | null }>> {
    const body: Record<string, string> = { type: params.type, token: params.token, email: params.email };
    if (params.password) {
      body['password'] = params.password;
    }
    const result = await runAuthRequest(this.http.post<{ user?: AuthUser | null }>(`${this.url}/verify`, body), (res) => ({
      user: res.user ?? null
    }));
    if (result.data) {
      await this.reload('SIGNED_IN');
    }
    return result;
  }

  /**
   * POST /auth/v1/otp (supabase-js `signInWithOtp({ phone })`): a code by
   * text message. The answer is the same whether the number is known or
   * not; 404 `disabled` when the server has the method turned off.
   */
  signInWithOtp(params: { phone: string; captchaToken?: string | null }): Promise<AuthResult<{ message: string }>> {
    return runAuthRequest(this.http.post<{ message?: string }>(`${this.url}/otp`, { phone: params.phone }, captchaOptions(params.captchaToken)), (res) => ({
      message: res.message ?? ''
    }));
  }

  /** POST /auth/v1/otp/verify: the code of the text message opens the session. */
  async verifyPhoneOtp(params: { phone: string; token: string }): Promise<AuthResult<{ user: AuthUser | null }>> {
    const result = await runAuthRequest(
      this.http.post<{ user?: AuthUser | null }>(`${this.url}/otp/verify`, { phone: params.phone, token: params.token }),
      (res) => ({ user: res.user ?? null })
    );
    if (result.data) {
      await this.reload('SIGNED_IN');
    }
    return result;
  }

  /** POST /auth/v1/phone/challenge: a code to the number of the signed-in profile. */
  challengePhone(): Promise<AuthResult<{ message: string }>> {
    return runAuthRequest(this.http.post<{ message?: string }>(`${this.url}/phone/challenge`, {}), (res) => ({
      message: res.message ?? ''
    }));
  }

  /** POST /auth/v1/phone/verify: marks the number of the profile as verified. */
  verifyPhone(params: { token: string }): Promise<AuthResult<{ phone_verified: boolean }>> {
    return runAuthRequest(
      this.http.post<{ phone_verified?: boolean }>(`${this.url}/phone/verify`, { token: params.token }),
      (res) => ({ phone_verified: res.phone_verified === true })
    );
  }

  /**
   * POST /auth/v1/sso (supabase-js `signInWithSSO`): the address of the
   * identity provider the browser must go to. The API also sets an
   * HttpOnly cookie binding the sign-in to this browser.
   */
  signInWithSSO(params: SsoSignInParams): Promise<AuthResult<SsoStart>> {
    const body: Record<string, string> = {};
    if (params.email) {
      body['email'] = params.email;
    }
    if (params.domain) {
      body['domain'] = params.domain;
    }
    if (params.providerId) {
      body['provider_id'] = params.providerId;
    }
    if (params.redirectTo) {
      body['redirect_to'] = params.redirectTo;
    }
    return runAuthRequest(this.http.post<SsoStart>(`${this.url}/sso`, body), (res) => ({
      url: res.url,
      provider: res.provider ?? null
    }));
  }

  /**
   * GET /auth/v1/sso/providers: the identity providers an administrator
   * chose to show on the login page (id and name only). An empty list when
   * the single sign-on is off.
   */
  listSsoProviders(): Promise<AuthResult<SsoLoginProvider[]>> {
    return runAuthRequest(this.http.get<{ providers?: SsoLoginProvider[] }>(`${this.url}/sso/providers`), (res) => res.providers ?? []);
  }

  /**
   * POST /auth/v1/sso/exchange: trades the single-use code the identity
   * provider sent the browser back with for the session (same browser: the
   * cookie of `signInWithSSO` travels with the request).
   */
  async exchangeSsoCode(code: string): Promise<AuthResult<{ user: AuthUser | null }>> {
    const result = await runAuthRequest(this.http.post<{ user?: AuthUser | null }>(`${this.url}/sso/exchange`, { code }), (res) => ({
      user: res.user ?? null
    }));
    if (result.data) {
      await this.reload('SIGNED_IN');
    }
    return result;
  }

  /**
   * POST /auth/v1/logout?scope= (supabase-js `signOut({ scope })`):
   * `local` this browser, `global` every device, `others` every device but
   * this one (the session stays open).
   */
  async signOut(options: { scope?: SignOutScope } = {}): Promise<{ error: AuthError | null }> {
    const scope = options.scope ?? 'local';
    const params = new HttpParams().set('scope', scope);
    const { error } = await runAuthRequest(this.http.post(`${this.url}/logout`, {}, { params }));

    // 401: the session was already gone; the outcome is the same.
    if (scope !== 'others' && (!error || error.status === 401)) {
      this.notifySignedOut();
      return { error: null };
    }
    // Whatever the server said, signing out of THIS browser always clears the
    // local state (session, snapshot, offline copy): a shared device must not
    // keep it because the network was down. A network failure is not reported
    // as an error of the local sign-out; the other devices are untouched.
    if (scope !== 'others') {
      this.notifySignedOut();
      if (error !== null && error.status !== 401) {
        // Signed out here only: unless the server said the session is
        // already gone (401), it is still open there (network failure, 5xx,
        // a refused CSRF token) and the sign-out is owed.
        this.pendingSignOut.mark();
      }
      return { error: error !== null && isNetworkFailure(error.status) && scope === 'local' ? null : error };
    }
    return { error };
  }

  // ---------------------------------------------------------------------
  // Offline session (cold start without network)
  // ---------------------------------------------------------------------

  /** Replays an owed sign-out (the network may be back): 'none' when nothing is owed. */
  async retryPendingSignOut(): Promise<'none' | 'done' | 'offline'> {
    if (!this.pendingSignOut.isPending()) {
      return 'none';
    }
    return this.pendingSignOut.replay();
  }

  /**
   * Re-runs the real session check of a session restored from the local
   * snapshot. 'offline': the server is still unreachable (or failed with a
   * 5xx), nothing changes. 'confirmed': the server answered, the snapshot is
   * replaced and the offline mark dropped. 'ended': the server refused the
   * session (401, blocked, banned...), it is signed out and everything local
   * is cleared; the blocked / banned redirect itself belongs to the error
   * interceptor, as for any request.
   */
  async confirmOfflineSession(): Promise<'offline' | 'confirmed' | 'ended'> {
    if (!this.offlineFlag()) {
      return 'confirmed';
    }
    const outcome = await this.verifyWithServer();
    return outcome === 'unreachable' || outcome === 'error' ? 'offline' : outcome;
  }

  /**
   * Asks the server for the session NOW, whatever the cached state, and says
   * what came of it: 'confirmed' (state and snapshot refreshed), 'ended' (the
   * server refused it: signed out, everything local cleared), 'unreachable'
   * (no answer: network failure) or 'error' (the server answered with a 5xx).
   * Unlike `refreshSession`, an unreachable server is reported, not hidden
   * behind the last known state: the idle timeout needs to tell them apart.
   */
  async verifyWithServer(): Promise<'confirmed' | 'ended' | 'unreachable' | 'error'> {
    if (this.console) {
      return 'ended';
    }
    const generation = ++this.generation;
    let payload: AuthStatusPayload;
    try {
      payload = await firstValueFrom(this.http.get<AuthStatusPayload>(this.statusUrl));
    } catch (error) {
      const failure = toAuthError(error);
      if (isNetworkFailure(failure.status)) {
        return 'unreachable';
      }
      if (failure.status >= 500) {
        return 'error';
      }
      // 401, 403 (blocked, banned), 419...: the server's verdict.
      this.rawStatus.set({ status: false, user: null });
      this.loadedGeneration = ++this.generation;
      this.offlineFlag.set(false);
      this.applyState(null, 'local', 'SIGNED_OUT');
      return 'ended';
    }
    if (generation !== this.generation) {
      return 'error';
    }
    const session = toSession(payload);
    this.rawStatus.set(payload);
    this.loadedGeneration = generation;
    this.offlineFlag.set(false);
    this.applyState(session, 'local');
    return session === null ? 'ended' : 'confirmed';
  }

  /**
   * The boot call failed on the network. With a session already known (this
   * page load confirmed it, or restored it) the last known state stands. At
   * the very start, the snapshot of the last confirmed session is restored
   * when it is younger than 7 days; otherwise the failure is reported.
   */
  private async onNetworkFailure(
    error: AuthError,
    origin: 'local' | 'remote',
    generation: number
  ): Promise<AuthResult<{ session: AuthSession | null }>> {
    const known = this.state().session;
    if (known !== null) {
      return { data: { session: known }, error: null };
    }
    if (this.ready() || this.pendingSignOut.isPending()) {
      return { data: null, error };
    }
    const restored = await this.snapshots.load();
    if (restored === null || generation !== this.generation) {
      return { data: null, error };
    }
    this.rawStatus.set({
      status: true,
      user: restored.user,
      otp_required: restored.nextLevel === 'aal2',
      otp_pending: false,
      aal: restored.aal
    });
    this.loadedGeneration = generation;
    this.offlineFlag.set(true);
    this.applyState(restored, origin);
    return { data: { session: restored }, error: null };
  }

  // ---------------------------------------------------------------------
  // Internals
  // ---------------------------------------------------------------------

  private assurance(): AuthenticatorAssurance {
    const session = this.session();
    return { currentLevel: session?.aal ?? null, nextLevel: session?.nextLevel ?? null };
  }

  private async reload(forced?: AuthChangeEvent): Promise<void> {
    // Reached after a sign-in (or a factor) the server accepted: the cookie
    // now names the NEW session, the old sign-out owed is moot.
    this.pendingSignOut.clear();
    this.invalidate();
    await this.fetchSession('local', forced);
  }

  private fetchSession(
    origin: 'local' | 'remote' = 'local',
    forced?: AuthChangeEvent
  ): Promise<AuthResult<{ session: AuthSession | null }>> {
    // On the console of the platform nothing asks the project API (it answers
    // 404 there): no session, no request, no replay of an owed sign-out.
    if (this.console) {
      return Promise.resolve({ data: { session: null }, error: null });
    }
    const generation = this.generation;
    if (this.load && this.load.generation === generation && !forced) {
      return this.load.promise;
    }

    // While a sign-out is owed to the server, `/authenticate` is not asked and
    // no session is established: the sign-out is replayed first. Cleared by the
    // server's answer, the NEXT check asks `/authenticate` as usual.
    const request: Promise<AuthStatusPayload> = this.pendingSignOut.isPending()
      ? // Whatever the replay says, this check ends signed out: replayed, the
        // cookie is gone; not replayed, nothing may open a session yet.
        this.pendingSignOut.replay().then(() => Promise.reject(SIGN_OUT_PENDING))
      : firstValueFrom(this.http.get<AuthStatusPayload>(this.statusUrl));

    const promise = request.then(
      (payload) => {
        // A newer invalidate() happened meanwhile (a login, a code, another
        // tab): this answer may be stale, ask again rather than hand it to a
        // guard while the store keeps its previous state.
        if (generation !== this.generation) {
          return this.fetchSession(origin);
        }
        const session = toSession(payload);
        this.rawStatus.set(payload);
        this.loadedGeneration = generation;
        this.applyState(session, origin, forced);
        return { data: { session }, error: null };
      },
      (error: unknown) => {
        if (generation !== this.generation) {
          return this.fetchSession(origin);
        }
        if (error === SIGN_OUT_PENDING) {
          // Signed out here, the server not reachable yet: stay signed out.
          this.rawStatus.set({ status: false, user: null });
          this.loadedGeneration = generation;
          this.applyState(null, origin);
          return { data: { session: null }, error: null };
        }
        const authError = toAuthError(error);
        // 401 session_expired: packages/auth refused a revoked / idle / too
        // old session row and dropped the cookie. That is an answer: signed out.
        if (authError.status === 401) {
          this.rawStatus.set({ status: false, user: null });
          this.loadedGeneration = generation;
          this.applyState(null, origin);
          return { data: { session: null }, error: null };
        }
        if (isNetworkFailure(authError.status)) {
          return this.onNetworkFailure(authError, origin, generation);
        }
        return { data: null, error: authError };
      }
    );

    const load: SessionLoad = { generation, promise };
    this.load = load;
    void promise.finally(() => {
      if (this.load === load) {
        this.load = null;
      }
    });
    return promise;
  }

  private applyState(next: AuthSession | null, origin: 'local' | 'remote', forced?: AuthChangeEvent): void {
    const previousState = this.state();
    const previous = previousState.session;
    const first = previousState.status === 'loading';

    this.state.set({ status: statusOf(next), session: next });
    if (next === null) {
      this.factorList.set(null);
      // The server (or the user) ended the session: no snapshot survives it.
      this.offlineFlag.set(false);
      void this.snapshots.clear();
    } else if (!this.offlineFlag()) {
      // Confirmed by the server just now: the snapshot follows (a restored
      // session must not renew its own snapshot).
      void this.snapshots.save(next);
    }

    // A forced event (e.g. MFA_CHALLENGE_VERIFIED after a verify) only holds
    // if the server still reports a session.
    const honoured = forced !== undefined && (next !== null || forced === 'SIGNED_OUT') ? forced : undefined;
    const event = honoured ?? (first ? 'INITIAL_SESSION' : deriveEvent(previous, next));
    if (event === null) {
      return;
    }

    this.changes.next({ event, session: next, previous, fromOtherTab: origin === 'remote' });

    if (origin === 'local' && SHARED_EVENTS.has(event)) {
      this.broadcast.post(event);
    }
  }

  private onOtherTab(event: AuthChangeEvent): void {
    if (event === 'SIGNED_OUT') {
      // Same cookie: the server already closed this tab's session too.
      if (this.session() !== null) {
        this.rawStatus.set({ status: false, user: null });
        this.loadedGeneration = ++this.generation;
        this.applyState(null, 'remote');
      } else {
        this.invalidate();
      }
      return;
    }

    // Never trust the message for the state itself: ask the server.
    this.invalidate();
    if (this.ready()) {
      void this.fetchSession('remote');
    }
  }
}

function statusOf(session: AuthSession | null): AuthStatus {
  if (session === null) {
    return 'signed_out';
  }
  return session.mfaPending ? 'mfa_pending' : 'signed_in';
}

/** Map GET /api/authenticate to the session state. */
export function toSession(payload: AuthStatusPayload | null | undefined): AuthSession | null {
  if (!payload?.status || !payload.user) {
    return null;
  }

  const mfaPending =
    typeof payload.otp_pending === 'boolean'
      ? payload.otp_pending
      : !!payload.otp_required && !payload.status_otp && !payload.otp_status_auth;
  const mfaRequired = typeof payload.mfa_required === 'boolean' ? payload.mfa_required : mfaPending || !!payload.otp_required;
  const aal = payload.aal ?? (mfaRequired && !mfaPending ? 'aal2' : 'aal1');

  return {
    user: payload.user,
    aal,
    nextLevel: mfaRequired ? 'aal2' : 'aal1',
    mfaPending,
    otpId: payload.otp_id ?? null,
    checkedAt: Date.now()
  };
}

/** Which supabase-js event a state transition is. */
export function deriveEvent(previous: AuthSession | null, next: AuthSession | null): AuthChangeEvent | null {
  if (previous === null && next === null) {
    return null;
  }
  if (previous === null) {
    return 'SIGNED_IN';
  }
  if (next === null) {
    return 'SIGNED_OUT';
  }
  if ((previous.mfaPending && !next.mfaPending) || (previous.aal === 'aal1' && next.aal === 'aal2')) {
    return 'MFA_CHALLENGE_VERIFIED';
  }
  if (previous.user.id !== undefined && next.user.id !== undefined && previous.user.id !== next.user.id) {
    return 'SIGNED_IN';
  }
  if (previous.mfaPending !== next.mfaPending || JSON.stringify(previous.user) !== JSON.stringify(next.user)) {
    return 'USER_UPDATED';
  }
  return 'TOKEN_REFRESHED';
}
