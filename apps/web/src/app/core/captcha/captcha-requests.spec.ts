import { importProvidersFrom } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { EMPTY, of } from 'rxjs';
import { VexConfigService } from '@vex/config/vex-config.service';
import { environment } from 'src/environments/environment';
import { AUTH_BROADCAST_CHANNEL, AuthClient } from '../auth-client';
import { NavigationLoaderService } from '../navigation/navigation-loader.service';
import { AdminAuthService } from 'src/app/services/admin-auth.service';
import { AuthService } from 'src/app/services/auth-service';
import { WebsocketService } from 'src/app/services/websocket.service';
import { CAPTCHA_HEADER, captchaOptions } from './captcha.types';

/**
 * The token travels on the calls that ask for it and on no other: it is
 * attached by the auth services, there is no interceptor.
 */
describe('CAPTCHA token on the guest requests', () => {
  const api = environment.apiUrl;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: AUTH_BROADCAST_CHANNEL, useValue: 'captcha-' + Math.random() },
        { provide: WebsocketService, useValue: {} },
        { provide: NavigationLoaderService, useValue: {} },
        { provide: VexConfigService, useValue: { select: () => of(''), config$: of({ sidenav: { imageUrl: '' } }) } },
        {
          provide: AuthClient,
          useValue: { changes$: EMPTY, ready: () => false, invalidate: () => undefined }
        }
      ]
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  const header = (url: string, method = 'POST'): string | null => {
    const request = http.expectOne((req) => req.url === url && req.method === method);
    request.flush({});
    return request.request.headers.get(CAPTCHA_HEADER);
  };

  it('builds no header without a token', () => {
    expect(captchaOptions(null)).toEqual({});
    expect(captchaOptions(undefined)).toEqual({});
    expect(captchaOptions('t')).toEqual({ headers: { [CAPTCHA_HEADER]: 't' } });
  });

  it('sends it with the sign-in, the sign-up, forgot password and the resend of the verification e-mail', () => {
    const auth = TestBed.inject(AuthService);
    const credentials = { email: 'a@example.com', password: 'x', remember_me: false };

    auth.login(credentials, 'tok-login').subscribe();
    // beforeSignIn() is synchronous when no sign-out is owed.
    expect(header(`${api}/login`)).toBe('tok-login');

    auth.register({ email: 'a@example.com' } as never, 'tok-register').subscribe();
    expect(header(`${api}/register`)).toBe('tok-register');

    auth.forgotPassword({ email: 'a@example.com' }, 'tok-forgot').subscribe();
    expect(header(`${api}/forgot-password`)).toBe('tok-forgot');

    auth.ResenderVerificationEmail({ email: 'a@example.com' }, 'tok-resend').subscribe();
    expect(header(`${api}/email/verification-resend`)).toBe('tok-resend');
  });

  it('sends it with the administrators sign-in', () => {
    TestBed.inject(AdminAuthService).login({ email: 'a@example.com', password: 'x', remember_me: false }, 'tok-admin').subscribe();

    expect(header(`${api}/admin/login`)).toBe('tok-admin');
  });

  it('sends nothing when the CAPTCHA is off (no token)', () => {
    const auth = TestBed.inject(AuthService);

    auth.login({ email: 'a@example.com', password: 'x', remember_me: false }, null).subscribe();
    expect(header(`${api}/login`)).toBeNull();

    auth.forgotPassword({ email: 'a@example.com' }).subscribe();
    expect(header(`${api}/forgot-password`)).toBeNull();
  });

  it('does not add it to any other request', () => {
    TestBed.inject(AuthService);
    TestBed.inject(HttpClient).post(`${api}/logout`, {}).subscribe();
    TestBed.inject(HttpClient).post(`${api}/reset-password`, {}).subscribe();

    expect(header(`${api}/logout`)).toBeNull();
    expect(header(`${api}/reset-password`)).toBeNull();
  });
});
