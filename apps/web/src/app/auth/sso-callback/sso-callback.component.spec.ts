import { Location } from '@angular/common';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthClient, AuthError, AuthResult, AuthUser } from 'src/app/core/auth-client';
import { AuthService } from 'src/app/services/auth-service';
import { PostLoginRedirect } from '../sign-in/post-login-redirect.service';
import { SsoCallbackComponent, ssoErrorKey } from './sso-callback.component';

type Exchange = Promise<AuthResult<{ user: AuthUser | null }>>;

describe('SsoCallbackComponent', () => {
  let auth: jasmine.SpyObj<Pick<AuthClient, 'exchangeSsoCode'>>;
  let redirect: jasmine.SpyObj<PostLoginRedirect>;
  let location: jasmine.SpyObj<Pick<Location, 'replaceState'>>;
  let fixture: ComponentFixture<SsoCallbackComponent>;

  async function setup(query: Record<string, string>, exchange?: () => Exchange): Promise<void> {
    auth = jasmine.createSpyObj('AuthClient', ['exchangeSsoCode']);
    auth.exchangeSsoCode.and.callFake(exchange ?? (() => Promise.resolve({ data: { user: { id: 1 } }, error: null })));
    redirect = jasmine.createSpyObj<PostLoginRedirect>('PostLoginRedirect', ['go']);
    redirect.go.and.resolveTo(true);
    location = jasmine.createSpyObj('Location', ['replaceState']);

    await TestBed.configureTestingModule({
      imports: [SsoCallbackComponent, TranslateModule.forRoot()],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        { provide: AuthClient, useValue: auth },
        { provide: PostLoginRedirect, useValue: redirect },
        { provide: Location, useValue: location },
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } },
        { provide: AuthService, useValue: { image$: of(null), site_subtitle$: of(''), site_description$: of('') } }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(SsoCallbackComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const refused = (status: number, code: string) => (): Exchange =>
    Promise.resolve({ data: null, error: new AuthError('refused', status, code) });

  it('trades the code for the session, then continues like any login', async () => {
    await setup({ code: 'single-use' });

    expect(auth.exchangeSsoCode).toHaveBeenCalledOnceWith('single-use');
    expect(redirect.go).toHaveBeenCalledTimes(1);
    expect(fixture.componentInstance.errorKey()).toBeNull();
    expect(element('sso-callback-error')).toBeNull();
  });

  it('takes the code out of the address bar', async () => {
    await setup({ code: 'single-use' });

    expect(location.replaceState).toHaveBeenCalledOnceWith('/auth/sso');
  });

  it('shows the reason the identity provider or the API refused, without exchanging anything', async () => {
    await setup({ error: 'user_not_found', error_description: '<b>Click here</b>' });

    expect(auth.exchangeSsoCode).not.toHaveBeenCalled();
    expect(redirect.go).not.toHaveBeenCalled();
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.user_not_found');
    const alert = element('sso-callback-error');
    expect(alert?.getAttribute('role')).toBe('alert');
    // The description of the address is never shown: anybody can write a link.
    expect(fixture.nativeElement.textContent).not.toContain('Click here');
    expect(element('sso-callback-login')?.getAttribute('href')).toBe('/login');
  });

  it('prefers the error when a link carries both a code and an error', async () => {
    await setup({ code: 'single-use', error: 'provider_error' });

    expect(auth.exchangeSsoCode).not.toHaveBeenCalled();
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.provider_error');
  });

  it('falls back to a generic message for an unknown reason', async () => {
    await setup({ error: 'something_new' });

    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.generic');
  });

  it('says a page opened without a code is not a usable link', async () => {
    await setup({});

    expect(auth.exchangeSsoCode).not.toHaveBeenCalled();
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.invalid_code');
  });

  it('says a code refused by the exchange is spent or from another browser', async () => {
    await setup({ code: 'spent' }, refused(401, 'invalid_code'));

    expect(redirect.go).not.toHaveBeenCalled();
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.invalid_code');
    expect(element('sso-callback-login')).not.toBeNull();
  });

  it('names a blocked account, a disabled server and a throttled exchange', async () => {
    await setup({ code: 'c' }, refused(403, 'user_blocked'));
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.user_blocked');

    TestBed.resetTestingModule();
    await setup({ code: 'c' }, refused(404, 'disabled'));
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.disabled');

    TestBed.resetTestingModule();
    await setup({ code: 'c' }, refused(429, 'http_error'));
    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.rate_limited');
  });

  it('does not stay on a spinner when the navigation is refused', async () => {
    await setup({ code: 'single-use' });
    redirect.go.and.resolveTo(false);
    await fixture.componentInstance.ngOnInit();

    expect(fixture.componentInstance.errorKey()).toBe('sso_callback.errors.generic');
  });

  it('has a message for every reason the API sends', () => {
    expect(ssoErrorKey('email_not_verified')).toBe('sso_callback.errors.email_not_verified');
    expect(ssoErrorKey('invalid_state')).toBe('sso_callback.errors.invalid_state');
    expect(ssoErrorKey(null)).toBe('sso_callback.errors.generic');
    expect(ssoErrorKey('invalid_code', 429)).toBe('sso_callback.errors.rate_limited');
  });
});
