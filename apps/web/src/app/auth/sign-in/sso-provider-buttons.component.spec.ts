import { TestBed } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient, AuthError } from 'src/app/core/auth-client';
import { SSO_NAVIGATE, SsoProviderButtonsComponent } from './sso-provider-buttons.component';

describe('SsoProviderButtonsComponent', () => {
  let assign: jasmine.Spy;

  const setup = async (auth: Partial<Record<'listSsoProviders' | 'signInWithSSO', jasmine.Spy>>) => {
    assign = jasmine.createSpy('assign');
    await TestBed.configureTestingModule({
      imports: [SsoProviderButtonsComponent, TranslateModule.forRoot()],
      providers: [
        { provide: AuthClient, useValue: auth },
        { provide: SSO_NAVIGATE, useValue: assign }
      ]
    }).compileComponents();

    const fixture = TestBed.createComponent(SsoProviderButtonsComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;
  const listed = () => jasmine.createSpy('listSsoProviders').and.resolveTo({ data: [{ id: 'p1', type: 'oidc', name: 'Okta' }], error: null });

  it('renders nothing when no provider is shown or the list cannot be read', async () => {
    const empty = await setup({ listSsoProviders: jasmine.createSpy().and.resolveTo({ data: [], error: null }) });
    expect(el(empty, 'sso-providers')).toBeNull();

    TestBed.resetTestingModule();
    const failed = await setup({ listSsoProviders: jasmine.createSpy().and.resolveTo({ data: null, error: new AuthError('down', 0, 'network_error') }) });
    expect(el(failed, 'sso-providers')).toBeNull();
  });

  it('starts the sign-in by the id of the provider and sends the browser to it', async () => {
    const signInWithSSO = jasmine.createSpy('signInWithSSO').and.resolveTo({ data: { url: 'https://idp.example.com/authorize?state=s', provider: null }, error: null });
    const fixture = await setup({ listSsoProviders: listed(), signInWithSSO });

    el(fixture, 'sign-in-with-p1')?.click();
    await fixture.whenStable();

    expect(signInWithSSO).toHaveBeenCalledOnceWith({ providerId: 'p1' });
    expect(assign).toHaveBeenCalledOnceWith('https://idp.example.com/authorize?state=s');
    expect(fixture.componentInstance.busy()).toBe('p1');
  });

  it('never follows an address that is not http(s), and says when the method is off', async () => {
    const signInWithSSO = jasmine.createSpy('signInWithSSO').and.resolveTo({ data: { url: 'javascript:alert(1)', provider: null }, error: null });
    const fixture = await setup({ listSsoProviders: listed(), signInWithSSO });
    let unavailable = 0;
    fixture.componentInstance.unavailable.subscribe(() => unavailable++);

    await fixture.componentInstance.signIn({ id: 'p1', type: 'oidc', name: 'Okta' });
    expect(assign).not.toHaveBeenCalled();
    expect(fixture.componentInstance.errorKey()).toBe('sign_in.errors.generic');
    expect(fixture.componentInstance.busy()).toBeNull();

    signInWithSSO.and.resolveTo({ data: null, error: new AuthError('Single sign-on is disabled.', 404, 'disabled') });
    await fixture.componentInstance.signIn({ id: 'p1', type: 'oidc', name: 'Okta' });
    expect(unavailable).toBe(1);
    expect(assign).not.toHaveBeenCalled();
  });
});
