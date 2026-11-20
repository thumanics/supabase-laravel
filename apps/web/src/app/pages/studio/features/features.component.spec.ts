import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatButtonToggleChange } from '@angular/material/button-toggle';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { Setting } from 'src/app/interfaces/setting';
import { MenuRealtimeService } from 'src/app/services/menu-realtime.service';
import { SettingsService } from 'src/app/services/settings.service';
import { OPS_API_URL } from '../ops/ops-http';
import { FeaturesComponent } from './features.component';
import { FeatureState, FeaturesService, MaintenanceSettings, PlatformFeature, PlatformFeaturesState, RolePreview } from './features.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const URL = 'http://api.test/api/studio/features';

const feature = (overrides: Partial<PlatformFeature>): PlatformFeature => ({
  key: 'graphql',
  kind: 'brick',
  enabled: true,
  state: 'all',
  states: ['all', 'admins', 'off'],
  locked: false,
  requires: [],
  soft: [],
  dependents: [],
  menus: [],
  route: null,
  icon: 'extension',
  link: null,
  ...overrides
});

const state = (overrides: Partial<PlatformFeaturesState> = {}): PlatformFeaturesState => ({
  features: [
    feature({ key: 'graphql' }),
    feature({ key: 'realtime', dependents: ['chat'], route: '/index/studio/realtime' }),
    feature({ key: 'storage', dependents: ['chat'] }),
    feature({ key: 'chat', requires: ['realtime', 'storage'], soft: [], route: '/index/chat' }),
    feature({ key: 'sync', soft: ['realtime'] }),
    feature({ key: 'sms_signin', kind: 'auth', enabled: false, link: '/index/studio/ops/auth-settings' }),
    feature({ key: 'rest', kind: 'core' })
  ],
  changed: [],
  ...overrides
});

const maintenanceOff: MaintenanceSettings = {
  enabled: false,
  active: false,
  pending: false,
  message: null,
  messages: { fr: null, en: null, pt: null },
  until: null,
  scheduled_at: null
};

const userPreview: RolePreview = {
  roles: ['admin', 'user'],
  role: 'user',
  bricks: [],
  menus: [],
  groups: [],
  hidden: []
};

describe('FeaturesService', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
  });

  it('loads and switches through the features endpoints', async () => {
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(FeaturesService);

    const loaded = service.load();
    http.expectOne(URL).flush({ data: state() });
    expect((await loaded).data?.features.length).toBe(7);

    const switched = service.set('realtime', 'off', true);
    const put = http.expectOne(`${URL}/realtime`);
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ state: 'off', cascade: true });
    put.flush({ data: state({ changed: ['realtime', 'chat'] }) });
    expect((await switched).data?.changed).toEqual(['realtime', 'chat']);
    http.verify();
  });

  it('loads and saves the maintenance, and previews a role', async () => {
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(FeaturesService);

    const loaded = service.loadMaintenance();
    http.expectOne('http://api.test/api/studio/maintenance').flush({ data: maintenanceOff });
    expect((await loaded).data?.active).toBeFalse();

    const update = { enabled: true, message: 'x', messages: { fr: null, en: null, pt: null }, until: null, scheduled_at: null };
    const saved = service.saveMaintenance(update);
    const put = http.expectOne('http://api.test/api/studio/maintenance');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual(update);
    put.flush({ data: { ...maintenanceOff, enabled: true, active: true } });
    expect((await saved).data?.active).toBeTrue();

    const previewed = service.preview('user');
    const get = http.expectOne((request) => request.url === `${URL}/preview`);
    expect(get.request.params.get('role')).toBe('user');
    get.flush({ data: userPreview });
    expect((await previewed).data?.role).toBe('user');
    http.verify();
  });

  it('resolves a refusal to an error with its code', async () => {
    const http = TestBed.inject(HttpTestingController);
    const pending = TestBed.inject(FeaturesService).set('realtime', 'off', false);
    http.expectOne(`${URL}/realtime`).flush({ message: 'dependents', code: 'feature_has_dependents', features: ['chat'] }, { status: 422, statusText: 'Unprocessable' });

    const { data, error } = await pending;
    expect(data).toBeNull();
    expect(error?.code).toBe('feature_has_dependents');
  });
});

describe('FeatureFlagsService', () => {
  let settings: { setting: Setting | null };

  beforeEach(() => {
    settings = { setting: null };
    TestBed.configureTestingModule({ providers: [{ provide: SettingsService, useValue: settings }] });
  });

  it('leaves everything on until the API lists the bricks that are on', () => {
    const flags = TestBed.inject(FeatureFlagsService);
    expect(flags.isEnabled('chat')).toBeTrue();
    settings.setting = {} as Setting;
    expect(flags.isEnabled('chat')).toBeTrue();
    settings.setting = { features: ['storage'] } as unknown as Setting;
    expect(flags.isEnabled('chat')).toBeFalse();
    expect(flags.isEnabled('storage')).toBeTrue();
  });

  it('follows the list the screen adopts', () => {
    settings.setting = { features: ['chat'] } as unknown as Setting;
    const flags = TestBed.inject(FeatureFlagsService);
    flags.adopt(['storage']);
    expect(settings.setting?.features).toEqual(['storage']);
    expect(flags.isEnabled('chat')).toBeFalse();
  });

  it('keeps the states of the bricks (administrators) with the list', () => {
    settings.setting = { features: ['chat'] } as unknown as Setting;
    TestBed.inject(FeatureFlagsService).adopt(['chat'], { chat: 'admins' });
    expect(settings.setting?.feature_states).toEqual({ chat: 'admins' });
  });
});

describe('FeaturesComponent', () => {
  let fixture: ComponentFixture<FeaturesComponent>;
  let component: FeaturesComponent;
  let api: { load: jasmine.Spy; set: jasmine.Spy; loadMaintenance: jasmine.Spy; preview: jasmine.Spy };
  let confirm: jasmine.Spy;
  let flags: { adopt: jasmine.Spy };
  let menus: { reloadMenus: jasmine.Spy };

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const change = (value: FeatureState): MatButtonToggleChange => ({ value, source: { buttonToggleGroup: { value: null } } } as unknown as MatButtonToggleChange);

  const create = async (): Promise<void> => {
    fixture = TestBed.createComponent(FeaturesComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = {
      load: jasmine.createSpy('load').and.resolveTo({ data: state(), error: null }),
      set: jasmine.createSpy('set').and.resolveTo({ data: state({ changed: ['graphql'] }), error: null }),
      loadMaintenance: jasmine.createSpy('loadMaintenance').and.resolveTo({ data: maintenanceOff, error: null }),
      preview: jasmine.createSpy('preview').and.resolveTo({ data: userPreview, error: null })
    };
    confirm = jasmine.createSpy('open').and.returnValue({ afterClosed: () => of(true) });
    flags = { adopt: jasmine.createSpy('adopt') };
    menus = { reloadMenus: jasmine.createSpy('reloadMenus') };

    await TestBed.configureTestingModule({
      imports: [FeaturesComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: FeaturesService, useValue: api },
        { provide: ReauthService, useValue: { run: (call: () => Promise<unknown>) => call() } },
        { provide: FeatureFlagsService, useValue: flags },
        { provide: MenuRealtimeService, useValue: menus },
        { provide: MatDialog, useValue: { open: confirm } }
      ]
    }).compileComponents();
  });

  it('shows a card per brick, its dependencies, the authentication link and the core', async () => {
    await create();

    expect(element('feature-graphql')).not.toBeNull();
    expect(element('feature-chat')).not.toBeNull();
    expect(element('requires-chat')?.textContent).toContain('studio_features.bricks.realtime.name');
    expect(element('requires-chat')?.textContent).toContain('studio_features.bricks.storage.name');
    expect(element('soft-sync')?.textContent).toContain('studio_features.bricks.realtime.name');
    expect(element('soft-chat')).toBeNull();
    expect(element('open-chat')).not.toBeNull();
    expect(element('open-graphql')).toBeNull();
    expect(element('switch-sms_signin')).toBeNull();
    expect(element('auth-link-sms_signin')).not.toBeNull();
    expect(element('feature-rest')?.textContent).toContain('studio_features.core_badge');
    expect(element('switch-rest')).toBeNull();
  });

  it('no longer hosts the maintenance card (Settings does) and has a second tab, "what each role sees", opened on demand', async () => {
    await create();

    expect(element('maintenance-card')).toBeNull();
    expect(api.loadMaintenance).not.toHaveBeenCalled();
    expect(element('role-preview')).toBeNull();
    expect(api.preview).not.toHaveBeenCalled();

    const tabs = fixture.nativeElement.querySelectorAll('[data-testid="features-tabs"] a[mat-tab-link]') as NodeListOf<HTMLElement>;
    expect(tabs.length).toBe(2);
    tabs[1].click();
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(api.preview).toHaveBeenCalledTimes(1);
    expect(element('role-preview')).not.toBeNull();
  });

  it('shows the tab named in the URL (?tab=roles)', async () => {
    await create();
    await TestBed.inject(Router).navigateByUrl('/?tab=roles');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(element('role-preview')).not.toBeNull();
    expect(element('features-tab-roles')?.getAttribute('aria-selected')).toBe('true');
  });

  it('offers a three-way control, two ways for an administrator screen, and a hint when a brick is reserved for now', async () => {
    api.load.and.resolveTo({
      data: state({
        features: [
          feature({ key: 'storage', state: 'admins' }),
          feature({ key: 'webhooks', state: 'admins', states: ['admins', 'off'], admin_only: true }),
          feature({ key: 'graphql' })
        ]
      }),
      error: null
    });
    await create();

    expect(element('audience-graphql-all')).not.toBeNull();
    expect(element('audience-graphql-admins')).not.toBeNull();
    expect(element('audience-graphql-off')).not.toBeNull();
    expect(element('audience-webhooks-all')).toBeNull();
    expect(element('audience-webhooks-off')).not.toBeNull();
    expect(element('admins-hint-storage')).not.toBeNull();
    expect(element('admins-hint-webhooks')).toBeNull();
    expect(element('admins-hint-graphql')).toBeNull();
  });

  it('asks for a confirmation before lowering a brick, then reloads the sidebar and the flags', async () => {
    await create();

    await component.setState(component.features()[0], change('off'));

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(api.set).toHaveBeenCalledOnceWith('graphql', 'off', false);
    expect(flags.adopt).toHaveBeenCalled();
    expect(menus.reloadMenus).toHaveBeenCalled();
  });

  it('confirms too when a brick goes to administrators only', async () => {
    await create();

    await component.setState(component.features()[0], change('admins'));

    expect((confirm.calls.mostRecent().args[1] as { data: { title: string } }).data.title).toBe('studio_features.confirm_admins_title');
    expect(api.set).toHaveBeenCalledOnceWith('graphql', 'admins', false);
  });

  it('does nothing when the confirmation is refused', async () => {
    confirm.and.returnValue({ afterClosed: () => of(false) });
    await create();

    await component.setState(component.features()[0], change('off'));

    expect(api.set).not.toHaveBeenCalled();
    expect(menus.reloadMenus).not.toHaveBeenCalled();
  });

  it('lists the dependent bricks in the confirmation and lowers them with it', async () => {
    await create();
    const realtime = component.features().find((item) => item.key === 'realtime') as PlatformFeature;

    await component.setState(realtime, change('admins'));

    const config = confirm.calls.mostRecent().args[1] as { data: { message: string } };
    expect(config.data.message).toContain('studio_features.confirm_also');
    expect(api.set).toHaveBeenCalledOnceWith('realtime', 'admins', true);
  });

  it('opens a brick without a confirmation, with its requirements when they are lower', async () => {
    api.load.and.resolveTo({
      data: state({ features: state().features.map((item) => (['realtime', 'chat'].includes(item.key) ? { ...item, state: 'admins' as FeatureState } : item)) }),
      error: null
    });
    await create();
    const chat = component.features().find((item) => item.key === 'chat') as PlatformFeature;

    await component.setState(chat, change('all'));

    expect(confirm).not.toHaveBeenCalled();
    expect(api.set).toHaveBeenCalledOnceWith('chat', 'all', true);
  });

  it('keeps the state and shows the error when the API refuses', async () => {
    api.set.and.resolveTo({ data: null, error: { code: 'feature_has_dependents', message: 'refused', status: 422, details: null } });
    await create();

    await component.setState(component.features()[0], change('off'));

    expect(flags.adopt).not.toHaveBeenCalled();
    expect(menus.reloadMenus).not.toHaveBeenCalled();
    expect(component.features()[0].state).toBe('all');
  });
});
