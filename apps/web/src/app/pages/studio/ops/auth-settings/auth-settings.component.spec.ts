import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { ResponseGlobalServer } from 'src/app/interfaces/Response-globalServer';
import { Setting } from 'src/app/interfaces/setting';
import { SettingsService } from 'src/app/services/settings.service';
import { OpsError } from '../ops-http';
import { AuthSettingsComponent } from './auth-settings.component';
import { AuthSettingsService, AuthSettingsState, AuthSettingsValues } from './auth-settings.service';

const VALUES: AuthSettingsValues = {
  signup_enabled: true,
  password_min_length: 12,
  mfa_required_for_admins: false,
  session_idle_minutes: 120,
  session_max_minutes: null,
  jwt_ttl_seconds: 3600,
  refresh_ttl_minutes: 43200,
  external_providers: []
};

const state = (values: Partial<AuthSettingsValues> = {}, overridden: (keyof AuthSettingsValues)[] = []): AuthSettingsState => ({
  values: { ...VALUES, ...values },
  meta: { defaults: VALUES, overridden, available_providers: ['github'] }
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

  async function create(): Promise<void> {
    fixture = TestBed.createComponent(AuthSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    // ngOnInit started a first load; this one is awaited to its end.
    await component.load();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    auth = jasmine.createSpyObj<AuthSettingsService>('AuthSettingsService', ['load', 'update']);
    app = jasmine.createSpyObj<SettingsService>('SettingsService', ['getSettings', 'updateSetting']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    auth.load.and.resolveTo({ data: state(), error: null });
    app.getSettings.and.returnValue(of(APP_SETTINGS));
    app.updateSetting.and.returnValue(of({} as ResponseGlobalServer));

    await TestBed.configureTestingModule({
      imports: [AuthSettingsComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: AuthSettingsService, useValue: auth },
        { provide: SettingsService, useValue: app },
        { provide: MatSnackBar, useValue: snackbar }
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
    component.authForm.markAsDirty();
    await component.saveAuth();

    expect(auth.update).toHaveBeenCalledOnceWith(jasmine.objectContaining({ signup_enabled: false, password_min_length: 12 }));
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
    component.authForm.markAsDirty();
    await component.saveAuth();
    fixture.detectChanges();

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

  it('shows the load error and no form to a refused account', async () => {
    auth.load.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });
    await create();

    expect(component.loadError()?.status).toBe(403);
    expect(fixture.nativeElement.querySelector('[role="alert"]')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('[data-testid="save-auth"]')).toBeNull();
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
});
