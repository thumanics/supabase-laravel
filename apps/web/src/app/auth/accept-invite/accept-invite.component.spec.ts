import { of } from 'rxjs';
import { AuthService } from 'src/app/services/auth-service';
import { importProvidersFrom } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, Router, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient, AuthError } from 'src/app/core/auth-client';
import { AcceptInviteComponent } from './accept-invite.component';

describe('AcceptInviteComponent', () => {
  let auth: jasmine.SpyObj<AuthClient>;

  function create(query: Record<string, string>): AcceptInviteComponent {
    TestBed.configureTestingModule({
      imports: [AcceptInviteComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: AuthClient, useValue: auth },
        // The frame of the guest pages shows the site (logo, subtitle, description).
        { provide: AuthService, useValue: { image$: of(null), site_subtitle$: of(''), site_description$: of('') } },
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } }
      ]
    });
    const fixture = TestBed.createComponent(AcceptInviteComponent);
    fixture.detectChanges();
    return fixture.componentInstance;
  }

  beforeEach(() => {
    auth = jasmine.createSpyObj<AuthClient>('AuthClient', ['verifyOtp']);
  });

  it('refuses a link without its token', async () => {
    const component = create({ email: 'guest@example.com' });

    expect(component.usable).toBeFalse();
    await component.submit();
    expect(auth.verifyOtp).not.toHaveBeenCalled();
  });

  it('does not submit a password shorter than the 12 characters of the API', async () => {
    const component = create({ email: 'guest@example.com', token: 'tok' });
    component.form.setValue({ password: 'Sh0rt-Pass!', confirmation: 'Sh0rt-Pass!' });

    await component.submit();

    expect(component.form.controls.password.hasError('minlength')).toBeTrue();
    expect(auth.verifyOtp).not.toHaveBeenCalled();
  });

  it('does not submit two different passwords', async () => {
    const component = create({ email: 'guest@example.com', token: 'tok' });
    component.form.setValue({ password: 'Ch0sen-Passw0rd!', confirmation: 'something else' });

    await component.submit();

    expect(component.mismatch).toBeTrue();
    expect(auth.verifyOtp).not.toHaveBeenCalled();
  });

  it('accepts the invitation with the chosen password and enters the app', async () => {
    auth.verifyOtp.and.resolveTo({ data: { user: { id: 12 } }, error: null });
    const component = create({ email: 'guest@example.com', token: 'tok' });
    const navigate = spyOn(TestBed.inject(Router), 'navigateByUrl').and.resolveTo(true);
    component.form.setValue({ password: 'Ch0sen-Passw0rd!', confirmation: 'Ch0sen-Passw0rd!' });

    await component.submit();

    expect(auth.verifyOtp).toHaveBeenCalledWith({
      type: 'invite',
      token: 'tok',
      email: 'guest@example.com',
      password: 'Ch0sen-Passw0rd!'
    });
    expect(navigate).toHaveBeenCalledWith('/index');
  });

  it('explains a spent or expired link and stays on the page', async () => {
    auth.verifyOtp.and.resolveTo({ data: null, error: new AuthError('Expired.', 401, 'invalid_token') });
    const component = create({ email: 'guest@example.com', token: 'tok' });
    const navigate = spyOn(TestBed.inject(Router), 'navigateByUrl');
    component.form.setValue({ password: 'Ch0sen-Passw0rd!', confirmation: 'Ch0sen-Passw0rd!' });

    await component.submit();

    expect(component.error()).toBe('studio_users.accept.expired');
    expect(navigate).not.toHaveBeenCalled();
  });
});
