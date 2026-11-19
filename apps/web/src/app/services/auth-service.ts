import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { BehaviorSubject, catchError, from, map, Observable, of, Subscription, switchMap, tap, throwError } from 'rxjs';
import { isNetworkFailure } from '../core/offline/connectivity.service';
import { PendingSignOutService } from '../core/offline/pending-signout.service';
import { TranslateService } from '@ngx-translate/core';
import { Router } from '@angular/router';
import { environment } from 'src/environments/environment';
import { User } from '../interfaces/User';
import { ParamsEmailVerify } from '../interfaces/Params-email-verify';
import { ResponseGlobalServer } from '../interfaces/Response-globalServer';
import { credentialsFormLogin } from '../interfaces/Credentials-form-login';
import { Auth } from '../classes/Auth';
import { credentialsFormForgot } from '../interfaces/Credentials-form-forgot';
import { ParamsPassword } from '../interfaces/Params-password';
import { credentialsFormOtp } from '../interfaces/Credentials-form-otp';
import { NavigationLoaderService } from '../core/navigation/navigation-loader.service';
import { VexConfigService } from '@vex/config/vex-config.service';
import { Menu } from '../interfaces/Menu';
import { WebsocketService } from './websocket.service';
import { clearRedirectUrl } from '../guards/auth.guard';
import { AuthClient, AuthSession, AuthStateChange } from '../core/auth-client';
import { captchaOptions } from '../core/captcha/captcha.types';

/**
 * Legacy facade of the authentication, kept for compatibility.
 *
 * The source of truth of the session is now `AuthClient`
 * (core/auth-client): this service mirrors its state into the old fields
 * (`user`, `user$`, `response`) and keeps what is not migrated yet — the
 * /api login, register, password and e-mail OTP calls, the websocket
 * listeners and the menus. See core/auth-client/README.md for what is left
 * to migrate.
 */
@Injectable({
  providedIn: 'root'
})
export class AuthService {
  private readonly http = inject(HttpClient);
  private readonly navigationLoader = inject(NavigationLoaderService);
  private readonly configService = inject(VexConfigService);
  private readonly router = inject(Router);
  private readonly websocketService = inject(WebsocketService);
  private readonly authClient = inject(AuthClient);
  private readonly pendingSignOut = inject(PendingSignOutService);
  private readonly translate = inject(TranslateService);

  private apiUrl = environment.apiUrl;
  private _user: User | null = null;
  private _response: ResponseGlobalServer | null = null;
  private blockStatusSubscription!: Subscription;

  public title$: Observable<string> = this.configService.select(
    (config) => config.sidenav.title
  );

  public image$ = this.configService.config$.pipe(
    map((config) => config.sidenav.imageUrl)
  );

  private _userSubject = new BehaviorSubject<User | null>(null);
  public user$: Observable<User | null> = this._userSubject.asObservable();

  public site_description$: Observable<string> = this.configService.select(
    (config) => config.sidenav.description
  );
  public site_subtitle$: Observable<string> = this.configService.select(
    (config) => config.sidenav.site_subtitle
  );
  public site_informations$: Observable<string> = this.configService.select(
    (config) => config.sidenav.informations
  );

  public accept_terms$: Observable<string> = this.configService.select(
    (config) => config.sidenav.accept_terms
  );


  constructor() {
    this.authClient.changes$.subscribe((change) => this.syncFromAuthClient(change));
    if (this.authClient.ready()) {
      this.syncFromAuthClient({
        event: 'INITIAL_SESSION',
        session: this.authClient.session(),
        previous: null,
        fromOtherTab: false
      });
    }
  }

  /**
   * Mirror the AuthClient state into the legacy fields. While the second
   * factor is pending the app user stays unset (the API only sends names
   * and roles for the OTP page) and no private channel is opened
   * (/broadcasting/auth is refused until then).
   */
  private syncFromAuthClient({ session, previous }: AuthStateChange): void {
    this.response = (this.authClient.statusPayload() as ResponseGlobalServer | null) ?? null;

    if (session === null || session.mfaPending) {
      const previousId = previous?.user.id ?? this.user?.id;
      if (typeof previousId === 'number') {
        this.websocketService.disconnectListeners(previousId);
      }
      this.user = null;
      return;
    }

    this.user = session.user as unknown as User;
    const userId = session.user.id;
    if (!session.user.is_blocked && typeof userId === 'number') {
      this.websocketService.initListeners(userId);
    }
  }

  getCsrfToken(): Observable<any> {
    return this.http.get(`${this.apiUrl}/csrf-cookie`, {
      withCredentials: true
    });
  }

  register(userData: User, captchaToken?: string | null): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/register`,
      userData,
      captchaOptions(captchaToken)
    );
  }

  emailverify(paramsData: ParamsEmailVerify): Observable<ResponseGlobalServer> {
    const id = encodeURIComponent(paramsData.id);
    const hash = encodeURIComponent(paramsData.hash);

    // Lien de vérification d'un compte utilisateur (URL signée Laravel).
    const params = new HttpParams()
      .set('expires', paramsData.expires)
      .set('signature', paramsData.signature);
    const uuid = encodeURIComponent(paramsData.uuid);
    return this.http.get<ResponseGlobalServer>(
      `${this.apiUrl}/email/verify/${id}/${hash}/${uuid}`,
      { params }
    );
  }

  /**
   * Before a sign-in: a sign-out the server has not heard of is replayed
   * first, otherwise the old session would outlive it. When the server cannot
   * be reached the sign-in cannot either: the usual "online only" error.
   */
  beforeSignIn(): Observable<void> {
    if (!this.pendingSignOut.isPending()) {
      return of(undefined);
    }
    return from(this.pendingSignOut.replay()).pipe(
      switchMap((outcome) =>
        outcome === 'done'
          ? of(undefined)
          : throwError(
              () =>
                new HttpErrorResponse({
                  status: 0,
                  statusText: 'Offline',
                  url: `${this.apiUrl}/login`,
                  error: { message: this.translate.instant('offline.online_only'), code: 'OFFLINE_WRITE' }
                })
            )
      )
    );
  }

  login(credentials: credentialsFormLogin, captchaToken?: string | null): Observable<ResponseGlobalServer> {
    return this.beforeSignIn()
      .pipe(switchMap(() => this.http.post<ResponseGlobalServer>(`${this.apiUrl}/login`, credentials, captchaOptions(captchaToken))))
      .pipe(
        tap((response) => {
          // The "not logged in" state read by the login page's guard is stale:
          // the next guard asks the server (and emits SIGNED_IN to every tab).
          this.resetAuthenticateCache();
          if (response.user) {
            this.user = response.user;
          }
        })
      );
  }

  logout(isBlocked: boolean = false): Observable<any> {
    // Déconnexion volontaire : on oublie l'URL de retour. La conserver faisait
    // atterrir le compte suivant (autre rôle) sur la page de l'utilisateur
    // précédent. L'URL n'est mémorisée que par authGuard (session expirée).
    clearRedirectUrl();
    // POST: a state-changing request must never be a GET (CSRF via top-level navigation).
    return this.http.post(`${this.apiUrl}/logout`, {}).pipe(
      tap(() => {
        // The server confirmed: nothing is owed to it.
        this.pendingSignOut.clear();
        this.forgetSession();
        if (!isBlocked) {
          this.router.navigate(['/login']);
        }
      }),
      catchError((error: unknown) => {
        // Whatever the server answered, signing out clears the local state
        // (session, snapshot, offline copy): 401 = already gone on the server
        // (and a store still saying "second factor pending" would send the
        // login page back to /otp); network failure = signed out offline, on
        // a shared device nothing may stay behind. Only an answer of the
        // server (a 5xx) is still reported to the caller.
        this.forgetSession();
        if (error instanceof HttpErrorResponse && error.status === 401) {
          // The session is over on the server too.
          this.pendingSignOut.clear();
        } else {
          // Signed out HERE only. Any other outcome (network failure, 5xx,
          // 419: the server refused the request for its CSRF token and did
          // NOT end the session) leaves the server session open: it would
          // sign this browser back in. The sign-out is owed and replayed.
          this.pendingSignOut.mark();
        }
        if (error instanceof HttpErrorResponse && isNetworkFailure(error.status)) {
          if (!isBlocked) {
            void this.router.navigate(['/login']);
          }
          // No error toast, but not a plain success either: the message tells
          // what is true (callers show `message` when it is not empty).
          return of({
            status: true,
            message: this.translate.instant('offline.pending_signout')
          } as ResponseGlobalServer);
        }
        return throwError(() => error);
      })
    );
  }

  /**
   * Signs out of THIS browser without the server having answered (it stayed
   * silent): the session is forgotten here and the sign-out is owed to the
   * server, replayed before any later session check.
   */
  forgetLocally(): void {
    this.forgetSession();
    this.pendingSignOut.mark();
  }

  /** The session ended: forget it here, in the AuthClient store and in the other tabs. */
  private forgetSession(): void {
    if (this.user) {
      const userId = this.user.id;
      if (typeof userId === 'number') {
        this.websocketService.disconnectListeners(userId);
      }
    }
    if (this.blockStatusSubscription) {
      this.blockStatusSubscription.unsubscribe();
    }
    this.user = null;
    // SIGNED_OUT for the AuthClient store, the guards and the other tabs.
    this.authClient.notifySignedOut();
  }

  /**
   * Ask the server for the session state NOW (e.g. the idle timer wants the
   * truth after an OS sleep). Guards must not use it: they read the
   * AuthClient store (`getSession()`), which only calls the server when its
   * state is unknown or invalidated.
   *
   * @deprecated use `AuthClient.refreshSession()` / `getSession()`.
   */
  authenticate(): Observable<ResponseGlobalServer> {
    return from(this.authClient.refreshSession()).pipe(
      map(({ data, error }) => {
        if (error) {
          throw error;
        }
        return AuthService.toLegacyResponse(data?.session ?? null, this.authClient.statusPayload());
      })
    );
  }

  /**
   * The cached session state is stale (login, OTP code accepted, 403
   * otp_required...): the next guard asks the server again.
   *
   * @deprecated use `AuthClient.invalidate()`.
   */
  resetAuthenticateCache(): void {
    this.authClient.invalidate();
  }

  /** Legacy `/authenticate` shape of an AuthClient session. */
  static toLegacyResponse(session: AuthSession | null, payload: unknown = null): ResponseGlobalServer {
    const raw = payload as ResponseGlobalServer | null;
    if (session === null) {
      return { status: false };
    }
    if (raw?.status) {
      return raw;
    }
    return {
      status: true,
      user: session.user as unknown as User,
      otp_required: session.nextLevel === 'aal2',
      otp_pending: session.mfaPending,
      otp_id: session.otpId ?? undefined
    };
  }

  /**
   * The account has OTP enabled and THIS session has not entered its code yet:
   * the API refuses every other request (403 `otp_required`) until it is.
   * `otp_pending` is sent by the API; the fallback reads the older fields.
   */
  static isOtpPending(response: ResponseGlobalServer | null | undefined): boolean {
    if (!response?.status) {
      return false;
    }
    if (typeof response.otp_pending === 'boolean') {
      return response.otp_pending;
    }
    return !!response.otp_required && !response.status_otp && !response.otp_status_auth;
  }

  public initBlockStatusCheck(): void {
    this.blockStatusSubscription = this.websocketService.blockStatusUpdate$.subscribe(
      (data: { is_blocked: boolean }) => {
        if (data.is_blocked) {
          this.router.navigate(['/user-blocked']).then(() => {
            this.logout(true).subscribe();
          });
        }
      }
    );
  }

  forgotPassword(
    email: credentialsFormForgot | null,
    captchaToken?: string | null
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/forgot-password`,
      email,
      captchaOptions(captchaToken)
    );
  }

  ResenderVerificationEmail(
    credentials: credentialsFormForgot,
    captchaToken?: string | null
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/email/verification-resend`,
      credentials,
      captchaOptions(captchaToken)
    );
  }

  resetPassword(credentials: ParamsPassword): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/reset-password`,
      credentials
    );
  }

  verificationOtp(
    credentials: credentialsFormOtp
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/verify-otp`,
      credentials
    );
  }

  ResenderOtp(
    credentials: credentialsFormOtp
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/send-otp`,
      credentials
    );
  }

  UpdateOtp(credentials: credentialsFormOtp): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/toggle-otp`,
      credentials
    );
  }

  get user(): User | null {
    return this._user;
  }

  set user(value: User | null) {
    this._user = value;
    this._userSubject.next(value);
    if (value !== null) {
      Auth.userEmitter.emit(value);
      Auth.user = value;
    }
  }

  get response(): ResponseGlobalServer | null {
    return this._response;
  }

  set response(value: ResponseGlobalServer | null) {
    try {
      if (value !== null) {
        Auth.responseServerEmitter.emit(value);
        Auth.response = value;
      }
      this._response = value;
    } catch (error) {
      console.error('Error setting response:', error);
    }
  }

  getRolesNames(): string[] {
    return this.user?.roles?.map((permission) => permission.name) || [];
  }

  getPermissionNames(): string[] {
    return this.user?.permissions?.map((permission) => permission.name) || [];
  }

  getAllPermission(): string[] {
    const userPermissions = this.getPermissionNames();
    const userRoles = this.getRolesNames();
    const allPermissions = [...new Set([...userPermissions, ...userRoles])];
    return allPermissions;
  }

  getMenuByRole(
    rolesNames: string[],
    unreadCount$?: Observable<number>,
    resolverData?: Menu[]
  ) {
    this.navigationLoader.loadNavigation(
      rolesNames,
      unreadCount$,
      resolverData
    );
  }

  getAllCountry(): Observable<ResponseGlobalServer> {
    return this.http.get<ResponseGlobalServer>(`${this.apiUrl}/countries`);
  }

  getuserItemsinfos() {
    return Auth.getuserInfos();
  }

  isUserBlocked(): boolean {
    return this.user?.is_blocked === true;
  }

  canAccessApplication(): boolean {
    return this.user !== null && !this.isUserBlocked();
  }
}