import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import {
  ActivatedRouteSnapshot,
  CanActivateFn,
  Router,
  RouterStateSnapshot,
  UrlTree,
  provideRouter
} from '@angular/router';
import {
  AUTH_BROADCAST_CHANNEL,
  AUTH_STATUS_URL,
  AuthStatusPayload
} from '../core/auth-client';
import { AuthService } from '../services/auth-service';
import { authGuard } from './auth.guard';
import { noAuthGuard } from './no-auth.guard';
import { otpGuard } from './otp.guard';

const statusUrl = 'http://api.test/api/authenticate';
const OPEN: AuthStatusPayload = {
  status: true,
  user: { id: 3, email: 'u@example.com', roles: [{ name: 'user' }] },
  otp_pending: false,
  aal: 'aal1',
  mfa_required: false
};
const PENDING: AuthStatusPayload = {
  status: true,
  user: { first_name: 'U', roles: [] },
  otp_pending: true,
  aal: 'aal1',
  mfa_required: true
};
const GUEST: AuthStatusPayload = { status: false, user: null };

describe('auth guards (AuthClient store)', () => {
  let http: HttpTestingController;
  let router: Router;
  const authService = jasmine.createSpyObj<AuthService>('AuthService', [
    'getRolesNames',
    'getMenuByRole'
  ]);

  beforeEach(() => {
    authService.getRolesNames.and.returnValue(['user']);
    authService.getMenuByRole.calls.reset();
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AUTH_STATUS_URL, useValue: statusUrl },
        {
          provide: AUTH_BROADCAST_CHANNEL,
          useValue: 'guards-' + Math.random()
        },
        { provide: AuthService, useValue: authService }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    router = TestBed.inject(Router);
  });

  afterEach(() => http.verify());

  function run(
    guard: CanActivateFn,
    url = '/index'
  ): Promise<boolean | UrlTree> {
    return TestBed.runInInjectionContext(
      () =>
        guard(
          {} as ActivatedRouteSnapshot,
          { url } as RouterStateSnapshot
        ) as Promise<boolean | UrlTree>
    );
  }

  async function answer(payload: AuthStatusPayload): Promise<void> {
    await Promise.resolve();
    http.expectOne(statusUrl).flush(payload);
  }

  function target(result: boolean | UrlTree): string | boolean {
    return result instanceof UrlTree ? router.serializeUrl(result) : result;
  }

  it('opens the app once, then reads the store without calling the server again', async () => {
    const first = run(authGuard);
    await answer(OPEN);
    expect(await first).toBeTrue();
    expect(authService.getMenuByRole).toHaveBeenCalledWith(['user']);

    // Second navigation: no request expected (http.verify() in afterEach).
    expect(await run(authGuard)).toBeTrue();
    expect(target(await run(noAuthGuard))).toBe('/index');
    expect(target(await run(otpGuard))).toBe('/index');
  });

  it('sends a pending second factor to /otp and lets the OTP page open', async () => {
    const result = run(authGuard);
    await answer(PENDING);
    expect(target(await result)).toBe('/otp');
    expect(await run(otpGuard)).toBeTrue();
    expect(target(await run(noAuthGuard))).toBe('/otp');
  });

  it('sends a visitor to the login page and keeps the guest pages open', async () => {
    const result = run(authGuard);
    await answer(GUEST);
    expect(target(await result)).toBe('/login');
    expect(await run(noAuthGuard)).toBeTrue();
    expect(target(await run(otpGuard))).toBe('/login');
  });

  it('treats an unreachable server as signed out', async () => {
    const result = run(authGuard);
    await Promise.resolve();
    http
      .expectOne(statusUrl)
      .flush(null, { status: 500, statusText: 'Server Error' });
    expect(target(await result)).toBe('/login');
  });
});
