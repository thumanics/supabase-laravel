import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { HttpErrorResponse } from '@angular/common/http';
import { of, throwError } from 'rxjs';
import { ResponseGlobalServer } from 'src/app/interfaces/Response-globalServer';
import { Setting } from 'src/app/interfaces/setting';
import { SettingsService } from 'src/app/services/settings.service';
import { VEX_THEMES } from '@vex/config/config.token';
import { VexConfigService } from '@vex/config/vex-config.service';
import { OpsError } from '../ops-http';
import { AuthSettingsComponent } from './auth-settings.component';
import { AuthSettingsProvider, AuthSettingsService, AuthSettingsState, AuthSettingsValues } from './auth-settings.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const VALUES: AuthSettingsValues = {
  signup_enabled: true,
  password_min_length: 12,
  mfa_required_for_admins: false,
  passkeys_enabled: false,
  sms_enabled: false,
  sso_enabled: false,
  captcha_enabled: false,
  captcha_provider: 'pow',
  session_idle_minutes: 120,
  session_max_minutes: null,
  jwt_ttl_seconds: 3600,
  refresh_ttl_minutes: 43200,
  external_providers: []
};

const PROVIDERS: AuthSettingsProvider[] = [
  { name: 'github', configured: true, enabled: false, env: ['GITHUB_CLIENT_ID', 'GITHUB_CLIENT_SECRET', 'GITHUB_REDIRECT_URI'] },
  { name: 'google', configured: false, enabled: false, env: ['GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI'] }
];

const state = (values: Partial<AuthSettingsValues> = {}, overridden: (keyof AuthSettingsValues)[] = []): AuthSettingsState => ({
  values: { ...VALUES, ...values },
  meta: {
    defaults: VALUES,
    overridden,
    available_providers: ['github'],
    providers: PROVIDERS,
    socialite_installed: true,
    captcha: {
      providers: [
        { name: 'pow', configured: true },
        { name: 'turnstile', configured: false },
        { name: 'hcaptcha', configured: true }
      ],
      env: ['CAPTCHA_SITE_KEY', 'CAPTCHA_SECRET']
    }
  }
});

const APP_SETTINGS = {
  site_name: 'Socle',
  site_subtitle: 'Admin',
  site_web: 'https://example.test',
  site_description: 'Demo',
  site_active: true,
  site_logo: 'logo.png'
} as Setting;

describe('AuthSettingsComponent', () => {
  let fixture: ComponentFixture<AuthSettingsComponent>;
  let component: AuthSettingsComponent;
  let auth: jasmine.SpyObj<AuthSettingsService>;
  let app: jasmine.SpyObj<SettingsService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  /** Shows a tab and lets the page draw it. */
  function show(id: string): void {
    component.tabs.selectId(id);
    fixture.detectChanges();
  }

  async function create(): Promise<void> {
    fixture = TestBed.createComponent(AuthSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    // ngOnInit started a first load; this one is awaited to its end.
    await component.load();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    auth = jasmine.createSpyObj<AuthSettingsService>('AuthSettingsService', ['load', 'update', 'reauthenticate']);
    app = jasmine.createSpyObj<SettingsService>('SettingsService', ['getSettings', 'updateSetting']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    auth.load.and.resolveTo({ data: state(), error: null });
    app.getSettings.and.returnValue(of(APP_SETTINGS));
    app.updateSetting.and.returnValue(of({} as ResponseGlobalServer));

    await TestBed.configureTestingModule({
      imports: [AuthSettingsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: AuthSettingsService, useValue: auth },
        { provide: SettingsService, useValue: app },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: VEX_THEMES, useValue: [{ name: 'Apple', className: 'vex-theme-apple' }] },
        { provide: VexConfigService, useValue: { ...jasmine.createSpyObj<VexConfigService>('VexConfigService', ['updateConfig']), config$: of({ toolbar: { fixed: true }, layout: 'vertical' }), select: () => of('vertical') } }
      ]
    }).compileComponents();
  });

  it('fills both forms with what the API answers', async () => {
    await create();

    expect(component.loading()).toBeFalse();
    expect(component.authForm.getRawValue()).toEqual(VALUES);
    expect(component.appForm.controls.site_name.value).toBe('Socle');
    expect(component.availableProviders()).toEqual(['github']);
    expect(fixture.nativeElement.querySelector('[data-testid="password_min_length"]').value).toBe('12');
    // Nothing to save until a value changes.
    expect(fixture.nativeElement.querySelector('[data-testid="save-auth"]').disabled).toBeTrue();
  });

  it('refuses out-of-range values before calling the API', async () => {
    await create();

    component.authForm.controls.password_min_length.setValue(4);
    component.authForm.markAsDirty();
    await component.saveAuth();

    expect(component.authForm.invalid).toBeTrue();
    expect(auth.update).not.toHaveBeenCalled();
  });

  it('saves the auth settings and shows the stored values', async () => {
    await create();
    auth.update.and.resolveTo({ data: state({ signup_enabled: false }, ['signup_enabled']), error: null });

    component.authForm.controls.signup_enabled.setValue(false);
    component.authForm.controls.signup_enabled.markAsDirty();
    await component.saveAuth();

    // Only the changed key: the others keep following config/.env.
    expect(auth.update).toHaveBeenCalledOnceWith({ signup_enabled: false });
    expect(component.overridden().has('signup_enabled')).toBeTrue();
    expect(component.authForm.pristine).toBeTrue();
    expect(snackbar.open).toHaveBeenCalled();
  });

  it('shows the messages of a validation failure next to their fields', async () => {
    await create();
    auth.update.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { session_max_minutes: ['Too short.'] })
    });

    component.authForm.controls.session_max_minutes.setValue(60);
    component.authForm.controls.session_max_minutes.markAsDirty();
    await component.saveAuth();
    show('sessions');

    expect(component.fieldErrors()).toEqual({ session_max_minutes: ['Too short.'] });
    expect(fixture.nativeElement.textContent).toContain('Too short.');
    expect(component.savingAuth()).toBeFalse();
  });

  it('resets the form to the defaults of the config without saving', async () => {
    auth.load.and.resolveTo({ data: state({ password_min_length: 20 }, ['password_min_length']), error: null });
    await create();

    component.resetAuthToDefaults();

    expect(component.authForm.controls.password_min_length.value).toBe(12);
    expect(component.authForm.dirty).toBeTrue();
    expect(auth.update).not.toHaveBeenCalled();
  });

  it('removes the stored overrides instead of storing the defaults', async () => {
    auth.load.and.resolveTo({
      data: state({ password_min_length: 20, jwt_ttl_seconds: 120 }, ['password_min_length', 'jwt_ttl_seconds']),
      error: null
    });
    auth.update.and.resolveTo({ data: state({ jwt_ttl_seconds: 600 }, ['jwt_ttl_seconds']), error: null });
    await create();

    component.resetAuthToDefaults();
    // A key edited after the reset is stored, not reset.
    component.authForm.controls.jwt_ttl_seconds.setValue(600);
    component.authForm.controls.jwt_ttl_seconds.markAsDirty();
    await component.saveAuth();

    expect(auth.update).toHaveBeenCalledOnceWith({ jwt_ttl_seconds: 600, reset: ['password_min_length'] });
    expect(component.resetPending()).toBeFalse();
  });

  it('sends nothing when nothing differs from what is stored', async () => {
    await create();

    component.resetAuthToDefaults();
    await component.saveAuth();

    expect(auth.update).not.toHaveBeenCalled();
    expect(component.authForm.pristine).toBeTrue();
  });

  it('lists every supported provider: state, variables to set, switch off until configured', async () => {
    await create();
    show('methods');
    const host: HTMLElement = fixture.nativeElement;
    const toggle = (name: string): HTMLButtonElement =>
      host.querySelector(`[data-testid="provider-toggle-${name}"] button`) as HTMLButtonElement;

    const github = host.querySelector('[data-testid="provider-github"]') as HTMLElement;
    const google = host.querySelector('[data-testid="provider-google"]') as HTMLElement;
    expect(github.querySelector('.sp-pill--ok')?.textContent).toContain('studio_ops.auth.providers.configured');
    expect(github.querySelector('code')).toBeNull();
    expect(toggle('github').disabled).toBeFalse();
    expect(google.querySelector('.sp-pill--warn')?.textContent).toContain('studio_ops.auth.providers.not_configured');
    expect(Array.from(google.querySelectorAll('code')).map((code) => code.textContent)).toEqual([
      'GOOGLE_CLIENT_ID',
      'GOOGLE_CLIENT_SECRET',
      'GOOGLE_REDIRECT_URI'
    ]);
    expect(toggle('google').disabled).toBeTrue();
    expect(host.querySelector('[data-testid="no-provider"]')).toBeNull();
    expect(host.querySelector('[data-testid="socialite-missing"]')).toBeNull();
  });

  it('switches the CAPTCHA on and picks its provider; a provider without keys cannot be saved', async () => {
    await create();
    auth.update.and.resolveTo({ data: state({ captcha_enabled: true, captcha_provider: 'hcaptcha' }, ['captcha_enabled', 'captcha_provider']), error: null });
    show('captcha');

    // Turnstile has no keys on the server: the choice is refused, nothing is sent.
    component.authForm.controls.captcha_provider.setValue('turnstile');
    component.authForm.controls.captcha_provider.markAsDirty();
    fixture.detectChanges();
    expect(component.captchaBlocked()).toBeTrue();
    expect(component.invalid()).toBeTrue();
    expect(fixture.nativeElement.querySelector('[data-testid="captcha-blocked"]')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('[data-testid="captcha-env"]').textContent).toContain('CAPTCHA_SECRET');
    expect(fixture.nativeElement.querySelector('[data-testid="save-auth"]').disabled).toBeTrue();

    component.authForm.controls.captcha_provider.setValue('hcaptcha');
    component.authForm.controls.captcha_enabled.setValue(true);
    component.authForm.controls.captcha_enabled.markAsDirty();
    fixture.detectChanges();
    expect(component.captchaBlocked()).toBeFalse();

    (app as unknown as { setting: Setting | null }).setting = APP_SETTINGS;
    await component.save();
    expect(auth.update).toHaveBeenCalledOnceWith({ captcha_enabled: true, captcha_provider: 'hcaptcha' });
    // The guest pages follow without a reload.
    expect(app.getSettings).toHaveBeenCalledTimes(3);
  });

  it('enabling a provider sends external_providers through the single Save', async () => {
    auth.update.and.resolveTo({ data: state({ external_providers: ['github'] }, ['external_providers']), error: null });
    await create();
    show('methods');

    (fixture.nativeElement.querySelector('[data-testid="provider-toggle-github"] button') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(component.pending()).toBe(1);

    await component.save();
    expect(auth.update).toHaveBeenCalledOnceWith({ external_providers: ['github'] });

    component.toggleProvider('github', false);
    await component.save();
    expect(auth.update.calls.mostRecent().args[0]).toEqual({ external_providers: [] });
  });

  it('falls back to the configured providers when the API sends no list, and says when Socialite is missing', async () => {
    auth.load.and.resolveTo({
      data: {
        values: VALUES,
        meta: { defaults: VALUES, overridden: [], available_providers: ['github'], socialite_installed: false }
      },
      error: null
    });
    await create();

    show('methods');
    expect(component.providers()).toEqual([{ name: 'github', configured: true, enabled: false, env: [] }]);
    expect(fixture.nativeElement.querySelector('[data-testid="socialite-missing"]')).not.toBeNull();
  });

  it('groups the settings by theme in tabs and keeps the tab in the URL', async () => {
    await create();
    const host: HTMLElement = fixture.nativeElement;
    const router = TestBed.inject(Router);

    expect(component.tabs.active()).toBe('registration');
    expect(host.querySelector('[data-testid="signup-enabled"]')).not.toBeNull();
    expect(host.querySelector('[data-testid="password_min_length"]')).not.toBeNull();
    // The other tabs stay mounted, hidden: one form, one Save.
    expect(host.querySelector('[data-testid="jwt_ttl_seconds"]')?.closest('[hidden]')).not.toBeNull();
    expect(host.querySelector('[data-testid="panel-registration"]')?.hasAttribute('hidden')).toBeFalse();
    expect(host.querySelector('[data-testid="tab-sessions"]')?.getAttribute('href')).toContain('tab=sessions');

    show('sessions');
    await fixture.whenStable();
    expect(router.url).toContain('tab=sessions');
    for (const key of ['session_idle_minutes', 'session_max_minutes', 'jwt_ttl_seconds', 'refresh_ttl_minutes']) {
      expect(host.querySelector(`[data-testid="${key}"]`)).withContext(key).not.toBeNull();
    }
    expect(host.querySelector('[data-testid="password_min_length"]')?.closest('[hidden]')).not.toBeNull();
    expect(host.querySelector('[data-testid="jwt_ttl_seconds"]')?.closest('[hidden]')).toBeNull();

    show('second-factor');
    expect(host.querySelector('[data-testid="mfa_required_for_admins"]')).not.toBeNull();
    show('methods');
    for (const key of ['passkeys_enabled', 'sms_enabled', 'sso_enabled']) {
      expect(host.querySelector(`[data-testid="${key}"]`)).withContext(key).not.toBeNull();
    }
    show('captcha');
    expect(host.querySelector('[data-testid="captcha_enabled"]')).not.toBeNull();
    expect(host.querySelector('[data-testid="captcha-provider"]')).not.toBeNull();
    show('application');
    expect(host.querySelector('[data-testid="site-theme"]')).not.toBeNull();
    // One header, one Save, whatever the tab.
    expect(host.querySelectorAll('[data-testid="save-auth"]').length).toBe(1);
  });

  it('uses Material fields with a floating label, no bare control', async () => {
    await create();
    const host: HTMLElement = fixture.nativeElement;

    expect(host.querySelector('.sp-input')).toBeNull();
    expect(host.querySelectorAll('input:not(.mat-mdc-input-element):not([type="checkbox"]), select').length).toBe(0);
    const field = (host.querySelector('[data-testid="password_min_length"]') as HTMLElement).closest('mat-form-field');
    expect(field?.querySelector('mat-label')?.textContent).toContain('studio_ops.auth.fields.password_min_length');
    expect(field?.closest('.sp-fields')).not.toBeNull();
  });

  it('drops a provider that lost its credentials before sending', async () => {
    auth.load.and.resolveTo({ data: state({ external_providers: ['gitlab'] }, ['external_providers']), error: null });
    auth.update.and.resolveTo({ data: state({ external_providers: ['github'] }, ['external_providers']), error: null });
    await create();

    component.authForm.controls.external_providers.setValue(['gitlab', 'github']);
    component.authForm.controls.external_providers.markAsDirty();
    await component.saveAuth();

    expect(auth.update).toHaveBeenCalledOnceWith({ external_providers: ['github'] });
  });

  it('asks for the password when the API wants a recent authentication, then saves again', async () => {
    await create();
    auth.update.and.returnValues(
      Promise.resolve({ data: null, error: new OpsError('No.', 403, 'reauthentication_required') }),
      Promise.resolve({ data: state({ signup_enabled: false }, ['signup_enabled']), error: null })
    );
    auth.reauthenticate.and.returnValues(
      Promise.resolve({ data: null, error: new OpsError('Bad.', 401, 'invalid_credentials') }),
      Promise.resolve({ data: {}, error: null })
    );

    component.authForm.controls.signup_enabled.setValue(false);
    component.authForm.controls.signup_enabled.markAsDirty();
    await component.saveAuth();
    fixture.detectChanges();

    expect(component.reauthRequired()).toBeTrue();
    expect(fixture.nativeElement.querySelector('[data-testid="reauth-password"]')).not.toBeNull();
    // The change is kept while the password is asked.
    expect(component.authForm.controls.signup_enabled.value).toBeFalse();
    expect(snackbar.open).not.toHaveBeenCalled();

    // Nothing is sent without a password.
    await component.confirmReauth();
    expect(auth.reauthenticate).not.toHaveBeenCalled();

    component.reauthPassword.setValue('wrong');
    await component.confirmReauth();
    expect(component.reauthFailed()).toBeTrue();
    expect(auth.update).toHaveBeenCalledTimes(1);

    component.reauthPassword.setValue('P@sser13-Test');
    await component.confirmReauth();

    expect(auth.reauthenticate).toHaveBeenCalledWith('P@sser13-Test');
    expect(auth.update).toHaveBeenCalledTimes(2);
    expect(auth.update.calls.mostRecent().args[0]).toEqual({ signup_enabled: false });
    expect(component.reauthRequired()).toBeFalse();
    expect(component.reauthPassword.value).toBe('');
    expect(component.authForm.pristine).toBeTrue();
  });

  it('shows the load error and no form to a refused account', async () => {
    auth.load.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });
    await create();

    expect(component.loadError()?.status).toBe(403);
    expect(fixture.nativeElement.querySelector('[role="alert"]')).not.toBeNull();
    // The auth rows are gone; the general settings stay editable under the single Save.
    expect(fixture.nativeElement.querySelector('[data-testid="signup-enabled"]')).toBeNull();
    expect(fixture.nativeElement.querySelector('[data-testid="save-auth"]')).not.toBeNull();
  });

  it('counts the unsaved settings of both forms and saves them with one button', async () => {
    await create();
    const host = fixture.nativeElement as HTMLElement;
    const button = (): HTMLButtonElement => host.querySelector('[data-testid="save-auth"]') as HTMLButtonElement;
    expect(host.querySelector('[data-testid="pending-count"]')).toBeNull();

    component.authForm.controls.password_min_length.setValue(16);
    component.authForm.controls.password_min_length.markAsDirty();
    component.appForm.controls.site_name.setValue('Renamed');
    component.appForm.controls.site_name.markAsDirty();
    fixture.detectChanges();

    expect(component.pending()).toBe(2);
    expect(host.querySelector('[data-testid="pending-count"]')).not.toBeNull();
    expect(button().disabled).toBeFalse();

    auth.update.and.resolveTo({ data: state(), error: null });
    await component.save();
    fixture.detectChanges();

    expect(auth.update).toHaveBeenCalledTimes(1);
    expect(app.updateSetting).toHaveBeenCalledTimes(1);
    expect(component.pending()).toBe(0);
    expect(button().disabled).toBeTrue();
  });

  it('keeps the general settings back while the auth settings are not stored', async () => {
    await create();
    component.authForm.controls.password_min_length.setValue(16);
    component.authForm.controls.password_min_length.markAsDirty();
    component.appForm.controls.site_name.setValue('Renamed');
    component.appForm.controls.site_name.markAsDirty();

    auth.update.and.resolveTo({ data: null, error: new OpsError('No.', 403, 'reauthentication_required') });
    await component.save();

    expect(component.reauthRequired()).toBeTrue();
    expect(app.updateSetting).not.toHaveBeenCalled();

    component.cancelReauth();
    auth.update.and.resolveTo({ data: null, error: new OpsError('Refused.', 422, 'validation_failed') });
    await component.save();

    expect(app.updateSetting).not.toHaveBeenCalled();
    expect(component.pending()).toBe(2);
  });

  it('cancels the unsaved changes without calling the API', async () => {
    await create();
    component.authForm.controls.password_min_length.setValue(16);
    component.authForm.controls.password_min_length.markAsDirty();
    component.appForm.controls.site_name.setValue('Renamed');
    component.appForm.controls.site_name.markAsDirty();

    component.cancelChanges();

    expect(component.pending()).toBe(0);
    expect(component.authForm.controls.password_min_length.value).toBe(12);
    expect(component.appForm.controls.site_name.value).toBe('Socle');
    expect(auth.update).not.toHaveBeenCalled();
    expect(app.updateSetting).not.toHaveBeenCalled();
  });

  it('saves the general settings through the existing settings service, logo untouched', async () => {
    await create();

    component.appForm.controls.site_name.setValue('Nouveau nom');
    component.appForm.markAsDirty();
    await component.saveApp();

    expect(app.updateSetting).toHaveBeenCalledOnceWith(
      jasmine.objectContaining({ site_name: 'Nouveau nom', site_active: true, site_logo: 'logo.png' })
    );
    expect(component.appForm.pristine).toBeTrue();
  });

  it('limits the web site like the API and shows the message of a refused field', async () => {
    await create();

    component.appForm.controls.site_web.setValue('https://a-very-long-host.example.test');
    component.appForm.markAsDirty();
    await component.saveApp();
    expect(component.appForm.controls.site_web.hasError('maxlength')).toBeTrue();
    expect(app.updateSetting).not.toHaveBeenCalled();

    app.updateSetting.and.returnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 422,
            error: { message: 'Invalid.', errors: { site_name: ['The site name is too long.'] } }
          })
      )
    );
    component.appForm.controls.site_web.setValue('example.test');
    await component.saveApp();

    expect(snackbar.open.calls.mostRecent().args[0]).toContain('The site name is too long.');
    expect(component.savingApp()).toBeFalse();
  });
});
