import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ChangeDetectionStrategy, Component, importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideMomentDateAdapter } from '@angular/material-moment-adapter';
import { FormGroup } from '@angular/forms';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, Router, provideRouter } from '@angular/router';
import { FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { TranslateModule } from '@ngx-translate/core';
import { Observable, of, throwError } from 'rxjs';
import { ResponseGlobalServer } from 'src/app/interfaces/Response-globalServer';
import { Setting } from 'src/app/interfaces/setting';
import { ValidationFormly } from 'src/app/interfaces/ValidationFormly';
import { User } from 'src/app/models/user.model';
import { AuthService } from 'src/app/services/auth-service';
import { SettingsService } from 'src/app/services/settings.service';
import { UsersService } from '../../users/users.service';
import { SettingsCard, SettingsCardsService } from '../services/settings-cards.service';
import { MaintenanceCardComponent } from '../maintenance/maintenance-card.component';
import { ShowSettingsComponent } from './show-settings.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

/** The maintenance form has its own spec: here only its place on the page. */
@Component({ selector: 'vex-maintenance-card', template: '<section data-testid="maintenance-card"></section>', changeDetection: ChangeDetectionStrategy.OnPush })
class MaintenanceCardStub {}

@Component({
  selector: 'vex-test-language',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<button type="button" data-testid="language-control">fr</button>`
})
class LanguageStubComponent {}

@Component({
  selector: 'vex-test-password',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<form data-testid="password-form"></form>`
})
class PasswordStubComponent {}

const CARDS: SettingsCard[] = [
  { icon: 'language', title: 'Language', description: 'Interface language', component: LanguageStubComponent, section: 'preferences', layout: 'row' },
  { icon: 'lock', title: 'Password', description: 'Change it', component: PasswordStubComponent, section: 'security', layout: 'block' }
];

const SETTINGS = {
  site_name: 'Socle',
  site_subtitle: 'Admin',
  site_web: 'example.test',
  site_description: 'Demo',
  site_active: true,
  site_logo: 'logo.png'
} as Setting;

const account = (role: string): User =>
  ({
    id: 7,
    slug: 'ada-lovelace',
    first_name: 'Adaline',
    last_name: 'Lovelace',
    email: 'ada@example.test',
    phone: '',
    birthday: null,
    photo: 'https://cdn.example.test/ada.png',
    roles: [{ id: 1, name: role, display_name: role }],
    permissions: []
  }) as unknown as User;

describe('ShowSettingsComponent', () => {
  let fixture: ComponentFixture<ShowSettingsComponent>;
  let component: ShowSettingsComponent;
  let users: jasmine.SpyObj<UsersService>;
  let settings: { setting: Setting | null; updateSetting: jasmine.Spy };
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let auth: { user: User | null; getAllCountry: () => Observable<{ data: unknown[] }> };

  const element = (): HTMLElement => fixture.nativeElement as HTMLElement;
  const saveButton = (): HTMLButtonElement => element().querySelector('[data-testid="save-settings"]') as HTMLButtonElement;
  const pendingCount = (): HTMLElement | null => element().querySelector('[data-testid="pending-count"]');

  function edit(form: 'profileForm' | 'appForm', key: string, value: unknown): void {
    const control = (component[form] as FormGroup).get(key);
    if (!control) {
      throw new Error(`No control "${key}"`);
    }
    control.setValue(value);
    control.markAsDirty();
    fixture.detectChanges();
  }

  /** Shows a tab and lets the page draw it. */
  function show(id: string): void {
    component.tabs.selectId(id);
    fixture.detectChanges();
  }

  async function create(role: string, fragment: string | null = null): Promise<void> {
    // The country and phone selects load the countries on init.
    auth = { user: account(role), getAllCountry: () => of({ data: [] }) };
    users = jasmine.createSpyObj<UsersService>('UsersService', ['updateUser']);
    settings = { setting: { ...SETTINGS }, updateSetting: jasmine.createSpy('updateSetting') };
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    await TestBed.configureTestingModule({
      imports: [ShowSettingsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot(), FormlyModule.forRoot(ValidationFormly), FormlyMaterialModule),
        provideNoopAnimations(),
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideMomentDateAdapter(),
        { provide: AuthService, useValue: auth },
        { provide: UsersService, useValue: users },
        { provide: SettingsService, useValue: settings },
        { provide: SettingsCardsService, useValue: { getCardsForCurrentUser: () => CARDS } },
        { provide: MatSnackBar, useValue: snackbar },
        {
          provide: ActivatedRoute,
          useValue: { fragment: of(fragment), data: of({ usersData: { roles: [{ id: 1, name: role, display_name: role }], permissions: [] } }) }
        }
      ]
    })
      .overrideComponent(ShowSettingsComponent, { remove: { imports: [MaintenanceCardComponent] }, add: { imports: [MaintenanceCardStub] } })
      .compileComponents();

    fixture = TestBed.createComponent(ShowSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  it('is one page: a toolbar with a single Save, sections, one row per setting, no card', async () => {
    await create('user');

    expect(element().querySelectorAll('vex-page-toolbar').length).toBe(1);
    expect(element().querySelectorAll('vex-page-toolbar button').length).toBe(1);
    expect(saveButton().disabled).toBeTrue();
    expect(pendingCount()).toBeNull();

    expect(element().querySelector('mat-expansion-panel, mat-accordion, .card')).toBeNull();
    for (const key of ['first_name', 'last_name', 'email', 'birthday', 'phone', 'roles', 'photo']) {
      expect(element().querySelector(`formly-field.setting-${key}`)).withContext(key).not.toBeNull();
    }
    // Never sent by this page: blocking is an administrator's action, OTP has its own row.
    expect(element().querySelector('.setting-is_blocked')).toBeNull();
    expect(element().querySelector('.setting-otp_enabled')).toBeNull();
    // Text fields are Material fields with a floating label, in the form grid.
    const firstName = element().querySelector('formly-field.setting-first_name') as HTMLElement;
    expect(firstName.querySelector('mat-form-field mat-label')).not.toBeNull();
    expect(firstName.querySelector('.sp-row')).toBeNull();
    expect((element().querySelector('img.avatar') as HTMLImageElement).src).toBe('https://cdn.example.test/ada.png');
  });

  it('lists the settings that have their own component under their section', async () => {
    await create('user');

    show('preferences');
    const preferences = element().querySelector('[data-testid="section-preferences"]') as HTMLElement;
    expect(preferences.querySelector('.sp-row__text')?.textContent).toContain('Language');
    expect(preferences.querySelector('.sp-row__control [data-testid="language-control"]')).not.toBeNull();

    show('security');
    const security = element().querySelector('[data-testid="section-security"]') as HTMLElement;
    expect(security.querySelector('.basis-full [data-testid="password-form"]')).not.toBeNull();
    expect(element().querySelector('[data-testid="section-administration"]')).toBeNull();
  });

  it('puts the maintenance form first, for an administrator only', async () => {
    await create('user');
    expect(element().querySelector('[data-testid="maintenance-card"]')).toBeNull();

    TestBed.resetTestingModule();
    await create('admin');
    expect(component.tabIds()[0]).toBe('maintenance');
    expect(component.tabs.active()).toBe('maintenance');
    expect(element().querySelector('[data-testid="maintenance-card"]')).not.toBeNull();
  });

  it('shows the application settings to an administrator only', async () => {
    await create('user');
    expect(element().querySelector('[data-testid="application-settings"]')).toBeNull();
    expect(component.appFields()).toEqual([]);

    TestBed.resetTestingModule();
    await create('admin');
    show('administration');
    const application = element().querySelector('[data-testid="application-settings"]') as HTMLElement;
    expect(application.querySelector('.setting-site_name mat-form-field input')).not.toBeNull();
    expect((application.querySelector('.setting-site_name input') as HTMLInputElement).value).toBe('Socle');
    // A boolean is a switch on a full-width row: label on the left, control on the right.
    const active = application.querySelector('.setting-site_active') as HTMLElement;
    expect(active.classList).toContain('sp-field--full');
    expect(active.querySelector('.sp-row .sp-row__control mat-slide-toggle')).not.toBeNull();
  });

  it('has the tabs of the role: no Maintenance nor Administration for an account, the form tab first', async () => {
    await create('user');
    expect(component.tabIds()).toEqual(['profile', 'preferences', 'security']);
    expect(component.tabs.active()).toBe('profile');
    expect(element().querySelector('[data-testid="settings-tab-maintenance"]')).toBeNull();

    TestBed.resetTestingModule();
    await create('admin');
    expect(component.tabIds()).toEqual(['maintenance', 'profile', 'preferences', 'security', 'administration']);
  });

  it('keeps the tab in the URL, and the fragment of the user menu opens its tab', async () => {
    await create('user', 'security');
    const router = TestBed.inject(Router);

    expect(component.tabs.active()).toBe('security');
    await fixture.whenStable();
    expect(router.url).toContain('tab=security');
    expect(element().querySelector('[data-testid="section-security"]')).not.toBeNull();
    expect(element().querySelector('[data-testid="save-settings"]')).not.toBeNull();
  });

  it('puts a dot on the tab of an unsaved form while the single Save stays in the header', async () => {
    await create('admin');
    expect(element().querySelector('[data-testid="tab-dot-profile"]')).toBeNull();

    edit('profileForm', 'first_name', 'Augusta');
    edit('appForm', 'site_name', 'Studio');

    expect(component.profileDirty()).toBeTrue();
    expect(element().querySelector('[data-testid="tab-dot-profile"]')).not.toBeNull();
    expect(element().querySelector('[data-testid="tab-dot-administration"]')).not.toBeNull();
    expect(component.pending()).toBe(2);
    expect(saveButton().disabled).toBeFalse();
    // Both forms are saved although only one tab is shown.
    users.updateUser.and.returnValue(of({ message: 'Saved', data: { slug: 'ada-lovelace' } } as unknown as ResponseGlobalServer));
    settings.updateSetting.and.returnValue(of({ message: 'Stored', data: { ...SETTINGS, site_name: 'Studio' } } as unknown as ResponseGlobalServer));
    saveButton().click();
    expect(users.updateUser).toHaveBeenCalledTimes(1);
    expect(settings.updateSetting).toHaveBeenCalledTimes(1);
  });

  it('counts the changed fields and sends the profile to PUT /users/{slug}', async () => {
    await create('user');
    users.updateUser.and.returnValue(
      of({ message: 'Saved', data: { slug: 'ada-lovelace', first_name: 'Augusta', last_name: 'King' } } as unknown as ResponseGlobalServer)
    );

    edit('profileForm', 'first_name', 'Augusta');
    edit('profileForm', 'last_name', 'King');

    expect(component.pending()).toBe(2);
    expect(pendingCount()).not.toBeNull();
    expect(saveButton().disabled).toBeFalse();

    saveButton().click();
    fixture.detectChanges();

    expect(users.updateUser).toHaveBeenCalledTimes(1);
    const [slug, body] = users.updateUser.calls.mostRecent().args;
    expect(slug).toBe('ada-lovelace');
    expect(body.get('first_name')).toBe('Augusta');
    expect(body.get('last_name')).toBe('King');
    expect(body.get('email')).toBe('ada@example.test');
    expect(body.get('roles[0]')).toBe('user');
    expect(settings.updateSetting).not.toHaveBeenCalled();

    expect(component.pending()).toBe(0);
    expect(saveButton().disabled).toBeTrue();
    expect(auth.user?.first_name).toBe('Augusta');
    expect(component.profileModel['first_name']).toBe('Augusta');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('Saved');
  });

  it('sends the application settings to POST /settings and keeps the profile out of it', async () => {
    await create('admin');
    const stored = { ...SETTINGS, site_name: 'Studio' };
    settings.updateSetting.and.returnValue(of({ message: 'Stored', data: stored } as unknown as ResponseGlobalServer));

    edit('appForm', 'site_name', 'Studio');
    expect(component.pending()).toBe(1);

    component.save();
    fixture.detectChanges();

    expect(settings.updateSetting).toHaveBeenCalledTimes(1);
    expect(settings.updateSetting.calls.mostRecent().args[0].site_name).toBe('Studio');
    expect(users.updateUser).not.toHaveBeenCalled();
    expect(settings.setting).toEqual(stored);
    expect(component.pending()).toBe(0);
  });

  it('sends nothing while a changed field is refused', async () => {
    await create('user');

    edit('profileForm', 'first_name', '');

    expect(component.invalid()).toBeTrue();
    expect(saveButton().disabled).toBeTrue();
    component.save();
    expect(users.updateUser).not.toHaveBeenCalled();
  });

  it('keeps the changes when the API refuses them', async () => {
    await create('user');
    users.updateUser.and.returnValue(throwError(() => new Error('422')));

    edit('profileForm', 'first_name', 'Augusta');
    component.save();
    fixture.detectChanges();

    expect(component.pending()).toBe(1);
    expect(component.saving()).toBeFalse();
    expect(component.profileModel['first_name']).toBe('Augusta');
    expect(auth.user?.first_name).toBe('Adaline');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('settings_page.save_error');
  });
});
