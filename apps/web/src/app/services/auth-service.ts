import { Injectable } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { BehaviorSubject, map, Observable, shareReplay, Subscription, tap } from 'rxjs';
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
import { RegisterUserModel } from '../interfaces/Register';
import { clearRedirectUrl } from '../guards/auth.guard';

@Injectable({
  providedIn: 'root'
})
export class AuthService {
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

  /** Requête /authenticate en cours : partagée entre tous les guards de la même navigation. */
  private _authenticateInFlight: Observable<ResponseGlobalServer> | null = null;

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


  constructor(
    private readonly http: HttpClient,
    private readonly navigationLoader: NavigationLoaderService,
    private readonly configService: VexConfigService,
    private readonly router: Router,
    private readonly websocketService: WebsocketService
  ) {
  }

  getCsrfToken(): Observable<any> {
    return this.http.get(`${this.apiUrl}/csrf-cookie`, {
      withCredentials: true
    });
  }

  register(userData: User): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/register`,
      userData
    );
  }

  signup(userData: RegisterUserModel | FormData): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/compte-inscription`,
      userData
    );
  }

  emailverify(paramsData: ParamsEmailVerify): Observable<ResponseGlobalServer> {
    const id = encodeURIComponent(paramsData.id);
    const hash = encodeURIComponent(paramsData.hash);

    // Lien d'une demande d'inscription : le hash est un HMAC (id, email,
    // expires) vérifié côté API ; seul `expires` est transmis en query.
    if (paramsData.email) {
      const params = new HttpParams().set('expires', paramsData.expires);
      const email = encodeURIComponent(paramsData.email);
      return this.http.get<ResponseGlobalServer>(
        `${this.apiUrl}/email/verify/inscription/${id}/${hash}/${email}`,
        { params }
      );
    }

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

  login(credentials: credentialsFormLogin): Observable<ResponseGlobalServer> {
    return this.http
      .post<ResponseGlobalServer>(`${this.apiUrl}/login`, credentials)
      .pipe(
        tap((response) => {
          // The "not logged in" answer read by the login page's guard is stale.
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
        if (!isBlocked) {
          this.router.navigate(['/login']);
        }
      })
    );
  }

  authenticate(): Observable<ResponseGlobalServer> {
    // Plusieurs guards (authGuard, noAuthGuard, maintenanceGuard…) peuvent appeler
    // authenticate() lors de la même navigation. On partage la même requête HTTP
    // pendant 1 seconde pour éviter les doublons de 401 dans la console.
    if (this._authenticateInFlight) {
      return this._authenticateInFlight;
    }

    this._authenticateInFlight = this.http
      .get<ResponseGlobalServer>(`${this.apiUrl}/authenticate`)
      .pipe(
        tap((response) => {
          // Code pending: the API only sends a minimal user (name, roles) for
          // the OTP page; the app user stays unset until the code is verified.
          // No private channel either: /broadcasting/auth is refused until then.
          const otpPending = AuthService.isOtpPending(response);
          this.user = otpPending ? null : response.user || null;
          if (response.user && !response.user.is_blocked && !otpPending) {
            const userId = response.user.id;
            if (typeof userId === 'number') {
              this.websocketService.initListeners(userId);
            }
          }
        }),
        shareReplay(1)
      );

    // Libérer le cache après la navigation (1 s suffit pour couvrir tous les guards)
    setTimeout(() => { this._authenticateInFlight = null; }, 1000);

    return this._authenticateInFlight;
  }

  /**
   * Forget the shared /authenticate answer (e.g. right after the OTP code is
   * accepted, so the next guard does not reuse the "code pending" answer).
   */
  resetAuthenticateCache(): void {
    this._authenticateInFlight = null;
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
    email: credentialsFormForgot | null
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/forgot-password`,
      email
    );
  }

  ResenderVerificationEmail(
    credentials: credentialsFormForgot
  ): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/email/verification-resend`,
      credentials
    );
  }

  validateToken(token: string, email: string) {
    return this.http.post(`${this.apiUrl}/validate-reset-token`, {
      token,
      email
    });
  }

  resetPassword(credentials: ParamsPassword): Observable<ResponseGlobalServer> {
    return this.http.post<ResponseGlobalServer>(
      `${this.apiUrl}/reset-password`,
      credentials
    );
  }

  changePassword(
    credentials: ParamsPassword
  ): Observable<ResponseGlobalServer> {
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