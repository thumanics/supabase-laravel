import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL } from '../ops/ops-http';
import { ConfigurationComponent, configurationTabs, controlValue, sentValue } from './configuration.component';
import { ConfigurationService, PlatformSettingItem, PlatformSettingsState } from './configuration.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const URL = 'http://api.test/api/studio/platform-settings';

const item = (overrides: Partial<PlatformSettingItem>): PlatformSettingItem => ({
  key: 'sql_max_rows',
  type: 'int',
  label: 'studio_configuration.fields.sql_max_rows',
  effect: 'request',
  source: 'default',
  nullable: false,
  min: 1,
  max: 10000,
  values: [],
  value: 500,
  default: 500,
  ...overrides
});

const state = (overrides: Partial<PlatformSettingsState> = {}): PlatformSettingsState => ({
  groups: [
    { group: 'captcha', items: [item({ key: 'captcha_secret', type: 'secret', value: undefined, default: undefined, configured: true, source: 'studio' }), item({ key: 'captcha_site_key', type: 'string', value: 'abc', default: null, nullable: true })] },
    { group: 'graphql', items: [item({ key: 'graphql_enabled', type: 'bool', value: true, default: true, effect: 'restart' })] },
    { group: 'sql', items: [item({ key: 'sql_max_rows', source: 'studio', value: 25, default: 500 })] }
  ],
  env_only: [
    {
      id: 'keys',
      reason: 'studio_configuration.env.keys_reason',
      how: 'studio_configuration.env.keys_how',
      items: [{ env: 'APP_KEY', kind: 'secret', value: null, configured: true }]
    },
    {
      id: 'safety',
      reason: 'studio_configuration.env.safety_reason',
      how: 'studio_configuration.env.safety_how',
      items: [{ env: 'STUDIO_SQL_WRITES', kind: 'boolean', value: false, configured: null }]
    }
  ],
  ...overrides
});

describe('ConfigurationService', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
  });

  it('loads, updates and rotates through the platform-settings endpoints', async () => {
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(ConfigurationService);

    const loaded = service.load();
    http.expectOne(URL).flush({ data: state() });
    expect((await loaded).data?.groups.length).toBe(3);

    const updated = service.update({ settings: { sql_max_rows: 10 }, reset: ['graphql_max_depth'] });
    const put = http.expectOne(URL);
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ settings: { sql_max_rows: 10 }, reset: ['graphql_max_depth'] });
    put.flush({ data: state() });
    expect((await updated).error).toBeNull();

    const rotated = service.rotateMetricsToken();
    const post = http.expectOne(`${URL}/metrics-token`);
    expect(post.request.method).toBe('POST');
    post.flush({ data: { token: 'abc' } });
    expect((await rotated).data).toBe('abc');
    http.verify();
  });

  it('resolves a refused update to an error with the field messages', async () => {
    const http = TestBed.inject(HttpTestingController);
    const pending = TestBed.inject(ConfigurationService).update({ settings: { sql_max_rows: 0 } });
    http.expectOne(URL).flush({ message: 'invalid', errors: { 'settings.sql_max_rows': ['too small'] } }, { status: 422, statusText: 'Unprocessable' });

    const { data, error } = await pending;
    expect(data).toBeNull();
    expect(error?.details?.['settings.sql_max_rows']).toEqual(['too small']);
  });
});

describe('values of the form', () => {
  it('never carries a secret into its control', () => {
    expect(controlValue(item({ type: 'secret', configured: true }))).toBe('');
    expect(controlValue(item({ type: 'bool', value: true }))).toBe(true);
    expect(controlValue(item({ type: 'int', value: null }))).toBeNull();
    expect(controlValue(item({ type: 'string', value: null }))).toBe('');
  });

  it('sends empty text and empty numbers as null', () => {
    expect(sentValue(item({ type: 'string' }), '  ')).toBeNull();
    expect(sentValue(item({ type: 'string' }), ' abc ')).toBe('abc');
    expect(sentValue(item({ type: 'int' }), '')).toBeNull();
    expect(sentValue(item({ type: 'int' }), '42')).toBe(42);
    expect(sentValue(item({ type: 'bool' }), false)).toBe(false);
  });
});

describe('ConfigurationComponent', () => {
  let fixture: ComponentFixture<ConfigurationComponent>;
  let component: ConfigurationComponent;
  let api: { load: jasmine.Spy; update: jasmine.Spy; rotateMetricsToken: jasmine.Spy };

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  /** Shows a tab and lets the page draw it. */
  const show = (id: string): void => {
    component.tabs.selectId(id);
    fixture.detectChanges();
  };

  const create = async (): Promise<void> => {
    fixture = TestBed.createComponent(ConfigurationComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = {
      load: jasmine.createSpy('load').and.resolveTo({ data: state(), error: null }),
      update: jasmine.createSpy('update').and.resolveTo({ data: state(), error: null }),
      rotateMetricsToken: jasmine.createSpy('rotateMetricsToken').and.resolveTo({ data: 'tok', error: null })
    };
    await TestBed.configureTestingModule({
      imports: [ConfigurationComponent],
      providers: [
        ...providePageToolbarTesting(),importProvidersFrom(TranslateModule.forRoot()), provideNoopAnimations(), provideRouter([]), { provide: ConfigurationService, useValue: api }]
    }).compileComponents();
  });

  it('shows a section per group, the source of each value and the environment section', async () => {
    await create();

    expect(element('group-captcha')).not.toBeNull();
    expect(element('reset-captcha_site_key')).toBeNull();
    show('graphql');
    expect(element('group-graphql')).not.toBeNull();
    show('misc');
    expect(element('field-sql_max_rows')).not.toBeNull();
    expect(element('reset-sql_max_rows')).not.toBeNull();
    show('env');
    expect(element('env-value-APP_KEY')?.textContent).toContain('studio_configuration.secret.configured');
    expect(element('env-value-STUDIO_SQL_WRITES')?.textContent).toContain('studio_configuration.env.off');
    expect(component.pending()).toBe(0);
  });

  it('shows a setting reserved to the platform without letting a project change it', async () => {
    api.load.and.resolveTo({
      data: state({
        groups: [{ group: 'sql', items: [item({ key: 'sql_max_rows', value: 25 }), item({ key: 'sql_timeout_ms', value: 5000, locked: true })] }]
      }),
      error: null
    });
    await create();
    show('misc');

    expect(component.form.controls['sql_timeout_ms'].disabled).toBeTrue();
    expect(component.form.controls['sql_max_rows'].disabled).toBeFalse();
    expect(element('locked-sql_timeout_ms')?.textContent).toContain('studio_configuration.locked');
    expect(element('locked-sql_max_rows')).toBeNull();
    expect((element('field-sql_timeout_ms') as HTMLInputElement).disabled).toBeTrue();
  });

  it('has one tab per group, the small ones under Divers, the environment last, and keeps the tab in the URL', async () => {
    await create();
    const router = TestBed.inject(Router);

    expect(component.tabIds()).toEqual(['captcha', 'graphql', 'misc', 'env']);
    expect(component.tabs.active()).toBe('captcha');
    // The other tabs stay mounted, hidden: one form, one Save.
    expect(element('group-graphql')?.closest('[hidden]')).not.toBeNull();
    expect(element('tab-graphql')?.getAttribute('href')).toContain('tab=graphql');

    show('graphql');
    await fixture.whenStable();
    expect(router.url).toContain('tab=graphql');
    expect(element('field-graphql_enabled')).not.toBeNull();
    expect(element('field-captcha_site_key')?.closest('[hidden]')).not.toBeNull();
    expect(element('field-graphql_enabled')?.closest('[hidden]')).toBeNull();
  });

  it('groups the groups no tab names under Divers', () => {
    const groups = [{ group: 'sql', items: [] }, { group: 'cron', items: [] }, { group: 'unknown', items: [] }, { group: 'payments', items: [] }];
    expect(configurationTabs(groups).map((tab) => [tab.id, tab.groups.map((group) => group.group)])).toEqual([
      ['payments', ['payments']],
      ['misc', ['sql', 'cron', 'unknown']]
    ]);
  });

  it('puts a dot on the tab that holds an unsaved change, and one Save sends the changes of every tab', async () => {
    await create();

    expect(element('tab-dot-misc')).toBeNull();
    const rows = component.form.controls['sql_max_rows'];
    rows.setValue(40);
    rows.markAsDirty();
    const flag = component.form.controls['graphql_enabled'];
    flag.setValue(false);
    flag.markAsDirty();
    fixture.detectChanges();

    expect([...component.dirtyTabs()].sort()).toEqual(['graphql', 'misc']);
    expect(component.pending()).toBe(2);

    await component.save();
    expect(api.update).toHaveBeenCalledOnceWith({ settings: { sql_max_rows: 40, graphql_enabled: false } });
    fixture.detectChanges();
    expect(component.dirtyTabs().size).toBe(0);
  });

  it('keeps a secret field empty and out of the update unless something is typed', async () => {
    await create();

    expect((element('field-captcha_secret') as HTMLInputElement).value).toBe('');
    expect(component.buildUpdate()).toEqual({});

    const control = component.form.controls['captcha_secret'];
    control.setValue('new-secret');
    control.markAsDirty();
    expect(component.buildUpdate()).toEqual({ settings: { captcha_secret: 'new-secret' } });
  });

  it('sends only the changed values, the resets and the cleared secrets', async () => {
    await create();

    const rows = component.form.controls['sql_max_rows'];
    rows.setValue(40);
    rows.markAsDirty();
    component.markReset(state().groups[0].items[1]);
    component.markClear(state().groups[0].items[0]);

    expect(component.buildUpdate()).toEqual({ settings: { sql_max_rows: 40 }, reset: ['captcha_site_key'], clear: ['captcha_secret'] });
    expect(component.pending()).toBe(3);

    await component.save();
    expect(api.update).toHaveBeenCalledOnceWith({ settings: { sql_max_rows: 40 }, reset: ['captcha_site_key'], clear: ['captcha_secret'] });
    expect(component.pending()).toBe(0);
  });

  it('shows the messages of a refused value next to its field', async () => {
    api.update.and.resolveTo({ data: null, error: { code: 'validation_failed', message: 'invalid', status: 422, details: { 'settings.sql_max_rows': ['too small'] } } });
    await create();
    const rows = component.form.controls['sql_max_rows'];
    rows.setValue(0);
    rows.markAsDirty();

    await component.save();
    fixture.detectChanges();

    expect(component.errorOf('sql_max_rows')).toBe('too small');
    expect(component.pending()).toBe(1);
  });
});
