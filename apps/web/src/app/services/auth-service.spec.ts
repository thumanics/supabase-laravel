import { importProvidersFrom } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  HttpClient,
  provideHttpClient,
  withInterceptors,
  withXhr
} from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { Router, provideRouter } from '@angular/router';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { MatSnackBarModule } from '@angular/material/snack-bar';
import { TranslateModule } from '@ngx-translate/core';
import { NgxPermissionsModule } from 'ngx-permissions';
import { Subject, firstValueFrom, of } from 'rxjs';
import { VexConfigService } from '@vex/config/vex-config.service';
import { environment } from 'src/environments/environment';
import {
  AUTH_BROADCAST_CHANNEL,
  AuthClient,
  AuthStatusPayload
} from '../core/auth-client';
import { NavigationLoaderService } from '../core/navigation/navigation-loader.service';
import { httpInterceptors } from '../interceptors';
import { PENDING_SIGNOUT_KEY, PendingSignOutService } from '../core/offline/pending-signout.service';
import { SessionErrorHandler } from '../interceptors/error.interceptor';
import { AuthService } from './auth-service';
import { LanguageService } from './language.service';
import { WebsocketService } from './websocket.service';

const OPEN: AuthStatusPayload = {
  status: true,
  user: { id: 7, email: 'ada@example.com', roles: [{ name: 'user' }] },
  otp_pending: false,
  aal: 'aal1',
  mfa_required: false
};
const PENDING: AuthStatusPayload = {
  status: true,
  user: { first_name: 'Ada', roles: [{ name: 'user' }] },
  otp_pending: true,
  aal: 'aal1',
  mfa_required: true
};

/**
 * The legacy AuthService, the interceptors and the AuthClient wired
 * together as in the app (no DI cycle, store mirrored into AuthService,
 * 401 handling), with the realtime and navigation services mocked.
 */
describe('AuthService on top of AuthClient', () => {
  const api = environment.apiUrl;
  let http: HttpTestingController;
  let websocket: jasmine.SpyObj<WebsocketService>;

  beforeEach(() => {
    localStorage.removeItem(PENDING_SIGNOUT_KEY);
    websocket = jasmine.createSpyObj<WebsocketService>(
      'WebsocketService',
      ['initListeners', 'disconnectListeners'],
      {
        blockStatusUpdate$: new Subject<{ is_blocked: boolean }>()
      }
    );
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withXhr(), withInterceptors(httpInterceptors)),
        provideHttpClientTesting(),
        importProvidersFrom(
          TranslateModule.forRoot(),
          NgxPermissionsModule.forRoot(),
          MatSnackBarModule
        ),
        {
          provide: AUTH_BROADCAST_CHANNEL,
          useValue: 'wiring-' + Math.random()
        },
        { provide: WebsocketService, useValue: websocket },
        {
          provide: NavigationLoaderService,
          useValue: jasmine.createSpyObj('NavigationLoaderService', [
            'loadNavigation'
          ])
        },
        {
          provide: VexConfigService,
          useValue: {
            select: () => of(''),
            config$: of({ sidenav: { imageUrl: '' } })
          }
        },
        { provide: LanguageService, useValue: { getLangueCode: () => 'fr' } }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
  });

  afterEach(() => {
    localStorage.removeItem(PENDING_SIGNOUT_KEY);
    http.verify();
  });

  async function signIn(): Promise<AuthClient> {
    TestBed.inject(AuthService);
    const auth = TestBed.inject(AuthClient);
    const session = auth.getSession();
    // First request of the app: the JwtInterceptor primes the CSRF cookie.
    http.expectOne(`${api}/csrf-cookie`).flush({});
    await new Promise((resolve) => setTimeout(resolve));
    http.expectOne(`${api}/authenticate`).flush(OPEN);
    await session;
    return auth;
  }

  it('mirrors the store into the legacy fields and starts the realtime listeners', async () => {
    await signIn();
    const authService = TestBed.inject(AuthService);

    expect(authService.user?.id).toBe(7);
    expect(authService.response?.status).toBeTrue();
    expect(websocket.initListeners).toHaveBeenCalledWith(7);
  });

  it('turns the 401 of an expired session into SIGNED_OUT for the store', async () => {
    const auth = await signIn();

    const request = firstValueFrom(
      TestBed.inject(HttpClient).get(`${api}/user-menus`),
      { defaultValue: null }
    );
    http
      .expectOne(`${api}/user-menus`)
      .flush(
        { message: 'Unauthenticated.' },
        { status: 401, statusText: 'Unauthorized' }
      );
    await request;

    expect(auth.status()).toBe('signed_out');
    expect(TestBed.inject(AuthService).user).toBeNull();
    expect(websocket.disconnectListeners).toHaveBeenCalledWith(7);
  });

  it('ends a session waiting for its second factor when the server answers 401', async () => {
    TestBed.inject(AuthService);
    const auth = TestBed.inject(AuthClient);
    const session = auth.getSession();
    http.expectOne(`${api}/csrf-cookie`).flush({});
    await new Promise((resolve) => setTimeout(resolve));
    http.expectOne(`${api}/authenticate`).flush(PENDING);
    await session;
    expect(auth.status()).toBe('mfa_pending');
    expect(TestBed.inject(AuthService).user).toBeNull();

    // The /mfa page lists the factors; the session was revoked meanwhile.
    const result = auth.mfa.listFactors();
    await Promise.resolve();
    http
      .expectOne(`${api.replace(/\/api$/, '')}/auth/v1/factors`)
      .flush(
        { message: 'Unauthenticated.', session_expired: true },
        { status: 401, statusText: 'Unauthorized' }
      );

    expect((await result).error?.code).toBe('session_expired');
    expect(auth.status()).toBe('signed_out');
    expect(TestBed.inject(Router).navigate).toHaveBeenCalledWith(['/login']);
  });

  it('treats a logout answered 401 as a sign-out, so the login page does not bounce to /otp', async () => {
    TestBed.inject(AuthService);
    const auth = TestBed.inject(AuthClient);
    const session = auth.getSession();
    http.expectOne(`${api}/csrf-cookie`).flush({});
    await new Promise((resolve) => setTimeout(resolve));
    http.expectOne(`${api}/authenticate`).flush(PENDING);
    await session;
    expect(auth.status()).toBe('mfa_pending');

    // "Log out" on the second-factor page: the session had expired meanwhile.
    const logout = firstValueFrom(TestBed.inject(AuthService).logout(), {
      defaultValue: null
    }).catch((error) => error);
    http
      .expectOne(`${api}/logout`)
      .flush(
        { message: 'Unauthenticated.' },
        { status: 401, statusText: 'Unauthorized' }
      );

    expect(await logout).toBeInstanceOf(Object);
    expect(auth.status()).toBe('signed_out');
    expect(TestBed.inject(AuthService).user).toBeNull();
    expect((await auth.getSession()).data?.session).toBeNull();
  });

  it('signing out with the server unreachable still clears the local session, without an error', async () => {
    const auth = await signIn();
    expect(auth.status()).toBe('signed_in');

    const logout = firstValueFrom(TestBed.inject(AuthService).logout());
    http
      .expectOne(`${api}/logout`)
      .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

    // No error reaches the caller (no toast): the user is signed out.
    await expectAsync(logout).toBeResolved();
    expect(auth.status()).toBe('signed_out');
    expect(auth.offlineSession()).toBeFalse();
    expect(TestBed.inject(AuthService).user).toBeNull();
    expect(TestBed.inject(Router).navigate).toHaveBeenCalledWith(['/login']);
  });

  describe('sign-out owed to the server', () => {
    const pendingFlag = () => TestBed.inject(PendingSignOutService).isPending();

    it('an offline sign-out sets the flag, and its answer says what is true (not a plain success)', async () => {
      await signIn();
      const logout = firstValueFrom(TestBed.inject(AuthService).logout());
      http
        .expectOne(`${api}/logout`)
        .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

      const response = (await logout) as { message: string };
      expect(pendingFlag()).toBeTrue();
      // The (untranslated, in this spec) pending notice, never an empty or "success" message.
      expect(response.message).toBe('offline.pending_signout');
    });

    it('a confirmed sign-out (200) does not set it', async () => {
      await signIn();
      const logout = firstValueFrom(TestBed.inject(AuthService).logout());
      http.expectOne(`${api}/logout`).flush({ message: 'bye' });
      await logout;
      expect(pendingFlag()).toBeFalse();
    });

    it('a sign-out answered 401 (session already gone) does not set it', async () => {
      await signIn();
      const logout = firstValueFrom(TestBed.inject(AuthService).logout(), { defaultValue: null }).catch(() => null);
      http.expectOne(`${api}/logout`).flush({ message: 'x' }, { status: 401, statusText: 'Unauthorized' });
      await logout;
      expect(pendingFlag()).toBeFalse();
    });

    it('the idle lock (session ended locally, server not heard) sets it; an expired session (401) does not', async () => {
      await signIn();
      TestBed.inject(SessionErrorHandler).endSessionLocally();
      expect(pendingFlag()).toBeTrue();
      expect(TestBed.inject(AuthClient).status()).toBe('signed_out');
    });

    it('signing in with the flag set replays the sign-out first, then signs in', async () => {
      TestBed.inject(PendingSignOutService).mark();
      const login = firstValueFrom(
        TestBed.inject(AuthService).login({ email: 'a@b.cd', password: 'x' } as never)
      );
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(`${api}/csrf-cookie`).flush({});
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(`${api}/logout`).flush({});
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(`${api}/login`).flush({ status: true });
      await login;
      expect(pendingFlag()).toBeFalse();
    });

    it('signing in with the flag set and the server unreachable fails with the offline message, without a login request', async () => {
      TestBed.inject(PendingSignOutService).mark();
      const login = firstValueFrom(
        TestBed.inject(AuthService).login({ email: 'a@b.cd', password: 'x' } as never)
      ).catch((error) => error);
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(`${api}/csrf-cookie`).flush({});
      await new Promise((resolve) => setTimeout(resolve));
      http
        .expectOne(`${api}/logout`)
        .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

      const error = await login;
      expect(error.error.code).toBe('OFFLINE_WRITE');
      http.expectNone(`${api}/login`);
      expect(pendingFlag()).toBeTrue();
    });
  });

  it('does not bounce the /mfa page through /otp on a 403 otp_required', async () => {
    const auth = await signIn();
    const router = TestBed.inject(Router);
    spyOnProperty(router, 'url', 'get').and.returnValue('/mfa');

    const request = firstValueFrom(
      TestBed.inject(HttpClient).get(`${api}/user-menus`),
      { defaultValue: 'left' }
    );
    http
      .expectOne(`${api}/user-menus`)
      .flush(
        { message: 'OTP required', otp_required: true },
        { status: 403, statusText: 'Forbidden' }
      );

    expect(await request).toBe('left');
    expect(router.navigate).not.toHaveBeenCalledWith(['/otp']);
    expect(auth.status()).toBe('signed_in');
  });

  it('leaves a step-up answer (403 aal_required) of an application route to the caller', async () => {
    const auth = await signIn();
    const router = TestBed.inject(Router);

    const request = firstValueFrom(
      TestBed.inject(HttpClient).delete(`${api}/sensitive/1`),
      { defaultValue: 'left' }
    );
    http
      .expectOne(`${api}/sensitive/1`)
      .flush(
        { message: 'OTP required', otp_required: true, aal_required: 'aal2' },
        { status: 403, statusText: 'Forbidden' }
      );

    await expectAsync(request).toBeRejected();
    expect(router.navigate).not.toHaveBeenCalled();
    expect(auth.status()).toBe('signed_in');
  });

  it('leaves a wrong MFA code to the caller instead of ending the session', async () => {
    const auth = await signIn();

    const result = auth.mfa.verify({ factorId: 'f-1', code: '000000' });
    await Promise.resolve();
    http
      .expectOne(`${api.replace(/\/api$/, '')}/auth/v1/factors/f-1/verify`)
      .flush(
        { message: 'Invalid code.', code: 'invalid_code' },
        { status: 401, statusText: 'Unauthorized' }
      );

    expect((await result).error?.code).toBe('invalid_code');
    expect(auth.status()).toBe('signed_in');
  });
});
