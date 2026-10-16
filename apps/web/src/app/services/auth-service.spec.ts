import { importProvidersFrom } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient, withInterceptorsFromDi } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Router, provideRouter } from '@angular/router';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { MatSnackBarModule } from '@angular/material/snack-bar';
import { TranslateModule } from '@ngx-translate/core';
import { NgxPermissionsModule } from 'ngx-permissions';
import { Subject, firstValueFrom, of } from 'rxjs';
import { VexConfigService } from '@vex/config/vex-config.service';
import { environment } from 'src/environments/environment';
import { AUTH_BROADCAST_CHANNEL, AuthClient, AuthStatusPayload } from '../core/auth-client';
import { NavigationLoaderService } from '../core/navigation/navigation-loader.service';
import { httpInterceptorProviders } from '../interceptors';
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
    websocket = jasmine.createSpyObj<WebsocketService>('WebsocketService', ['initListeners', 'disconnectListeners'], {
      blockStatusUpdate$: new Subject<{ is_blocked: boolean }>()
    });
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withInterceptorsFromDi()),
        provideHttpClientTesting(),
        httpInterceptorProviders,
        importProvidersFrom(TranslateModule.forRoot(), NgxPermissionsModule.forRoot(), MatSnackBarModule),
        { provide: AUTH_BROADCAST_CHANNEL, useValue: 'wiring-' + Math.random() },
        { provide: WebsocketService, useValue: websocket },
        { provide: NavigationLoaderService, useValue: jasmine.createSpyObj('NavigationLoaderService', ['loadNavigation']) },
        { provide: VexConfigService, useValue: { select: () => of(''), config$: of({ sidenav: { imageUrl: '' } }) } },
        { provide: LanguageService, useValue: { getLangueCode: () => 'fr' } }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
  });

  afterEach(() => http.verify());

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

    const request = firstValueFrom(TestBed.inject(HttpClient).get(`${api}/user-menus`), { defaultValue: null });
    http.expectOne(`${api}/user-menus`).flush({ message: 'Unauthenticated.' }, { status: 401, statusText: 'Unauthorized' });
    await request;

    expect(auth.status()).toBe('signed_out');
    expect(TestBed.inject(AuthService).user).toBeNull();
    expect(websocket.disconnectListeners).toHaveBeenCalledWith(7);
  });

  it('leaves a wrong MFA code to the caller instead of ending the session', async () => {
    const auth = await signIn();

    const result = auth.mfa.verify({ factorId: 'f-1', code: '000000' });
    await Promise.resolve();
    http
      .expectOne(`${api.replace(/\/api$/, '')}/auth/v1/factors/f-1/verify`)
      .flush({ message: 'Invalid code.', code: 'invalid_code' }, { status: 401, statusText: 'Unauthorized' });

    expect((await result).error?.code).toBe('invalid_code');
    expect(auth.status()).toBe('signed_in');
  });
});
