import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router, provideRouter } from '@angular/router';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { AlertChannelDialogComponent, splitList } from './alert-channel-dialog.component';
import { AlertRuleDialogComponent } from './alert-rule-dialog.component';
import { AlertSilenceDialogComponent, localInputValue } from './alert-silence-dialog.component';
import { AlertsComponent } from './alerts.component';
import {
  AlertChannel,
  AlertEventsPage,
  AlertRule,
  AlertsOverview,
  AlertsService,
  conditionText,
  stateTone
} from './alerts.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const rule = (overrides: Partial<AlertRule> = {}): AlertRule => ({
  id: 1,
  name: '5xx élevé',
  enabled: true,
  metric: 'api_5xx_rate',
  unit: '%',
  comparator: '>',
  threshold: 5,
  window_minutes: 5,
  for_minutes: 5,
  severity: 'critical',
  channels: [1],
  repeat_minutes: 30,
  notes: null,
  silenced: false,
  status: { display: 'ok', state: 'ok', reading: 'value', since: null, last_value: 1.5, last_evaluated_at: '2026-11-19T10:00:00Z', last_notified_at: null },
  ...overrides
});

const channel = (overrides: Partial<AlertChannel> = {}): AlertChannel => ({
  id: 1,
  name: 'Slack ops',
  type: 'webhook',
  enabled: true,
  settings: { preset: 'slack', host: 'hooks.example.com', header_name: 'X-Token' },
  secrets_configured: ['url', 'header_value'],
  last_test_at: null,
  last_test_ok: null,
  last_error: null,
  ...overrides
});

const overview = (overrides: Partial<AlertsOverview> = {}): AlertsOverview => ({
  rules: [rule()],
  channels: [channel()],
  silences: [],
  meta: {
    enabled: true,
    last_run_at: '2026-11-19T10:00:00Z',
    firing: 0,
    metrics: [
      { key: 'api_5xx_rate', unit: '%', windowed: true, group: 'api' },
      { key: 'failed_jobs', unit: '', windowed: true, group: 'jobs' }
    ],
    comparators: ['>', '>=', '<', '<='],
    severities: ['info', 'warning', 'critical'],
    channel_types: ['email', 'webhook', 'sms', 'in_app'],
    presets: ['generic', 'slack', 'teams', 'discord'],
    retention_days: 90
  },
  ...overrides
});

const eventsPage = (): AlertEventsPage => ({
  items: [
    { id: 7, rule_id: 1, rule_name: '5xx élevé', type: 'fired', severity: 'critical', metric: 'api_5xx_rate', value: 9, threshold: 5, channel_id: null, channel_name: null, detail: null, created_at: '2026-11-19T10:00:00Z' }
  ],
  meta: { page: 1, last_page: 2, total: 30, per_page: 25 }
});

const closing = (result: unknown): MatDialogRef<unknown> => ({ afterClosed: () => of(result) }) as unknown as MatDialogRef<unknown>;

describe('alerts helpers', () => {
  it('tones the states and writes the condition', () => {
    expect(stateTone('firing')).toBe('sp-pill--danger');
    expect(stateTone('ok')).toBe('sp-pill--ok');
    expect(stateTone('unknown')).toBe('');
    expect(conditionText(rule())).toBe('> 5 %');
    expect(conditionText(rule({ unit: '', threshold: 10 }))).toBe('> 10');
  });

  it('splits a list typed one per line or with commas, without duplicates', () => {
    expect(splitList('a@x.com\nb@x.com, a@x.com;\n')).toEqual(['a@x.com', 'b@x.com']);
    expect(splitList('  ')).toEqual([]);
  });

  it('writes a local datetime value', () => {
    expect(localInputValue(new Date(2026, 10, 19, 9, 5))).toBe('2026-11-19T09:05');
  });
});

describe('AlertsService', () => {
  const setup = (): { http: HttpTestingController; service: AlertsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(AlertsService) };
  };

  it('reads and writes through the studio endpoints', async () => {
    const { http, service } = setup();

    const reading = service.overview();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/alerts' }).flush({ data: overview() });
    expect((await reading).data?.rules.length).toBe(1);

    const events = service.events({ type: 'fired', severity: '', rule_id: 3, page: 2 });
    const get = http.expectOne((request) => request.url === 'http://api.test/api/studio/alerts/events');
    expect(get.request.params.get('type')).toBe('fired');
    expect(get.request.params.has('severity')).toBeFalse();
    expect(get.request.params.get('rule_id')).toBe('3');
    expect(get.request.params.get('page')).toBe('2');
    get.flush({ data: eventsPage() });
    expect((await events).data?.meta.total).toBe(30);

    const updating = service.updateRule(1, { enabled: false });
    const put = http.expectOne({ method: 'PUT', url: 'http://api.test/api/studio/alerts/rules/1' });
    expect(put.request.body).toEqual({ enabled: false });
    put.flush({ data: rule({ enabled: false }) });
    expect((await updating).data?.enabled).toBeFalse();

    const testing = service.testChannel(1);
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/alerts/channels/1/test' }).flush({ data: { ok: true, message: 'ok' } });
    expect((await testing).data?.ok).toBeTrue();

    const silencing = service.createSilence({ rule_id: null, until: '2026-11-20T00:00:00Z', reason: 'Release' });
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/alerts/silences' }).flush({ data: { id: 1 } }, { status: 201, statusText: 'Created' });
    expect((await silencing).error).toBeNull();

    const ending = service.removeSilence(1);
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/alerts/silences/1' }).flush(null, { status: 204, statusText: 'No Content' });
    expect((await ending).error).toBeNull();

    http.verify();
  });
});

describe('AlertsComponent', () => {
  let fixture: ComponentFixture<AlertsComponent>;
  let component: AlertsComponent;
  let api: jasmine.SpyObj<AlertsService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const create = (): void => {
    fixture = TestBed.createComponent(AlertsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  const showTab = (index: number): void => {
    component.tabs.select(index);
    fixture.detectChanges();
    tick();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<AlertsService>('AlertsService', [
      'overview', 'metrics', 'events', 'createRule', 'updateRule', 'removeRule', 'createChannel', 'updateChannel',
      'removeChannel', 'testChannel', 'createSilence', 'removeSilence'
    ]);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.overview.and.resolveTo({ data: overview(), error: null });
    api.events.and.resolveTo({ data: eventsPage(), error: null });
    api.updateRule.and.resolveTo({ data: rule({ enabled: false }), error: null });
    api.updateChannel.and.resolveTo({ data: channel(), error: null });
    api.removeRule.and.resolveTo({ data: null, error: null });
    api.removeChannel.and.resolveTo({ data: null, error: null });
    api.removeSilence.and.resolveTo({ data: null, error: null });
    api.testChannel.and.resolveTo({ data: { ok: true, message: 'ok' }, error: null });

    await TestBed.configureTestingModule({
      imports: [AlertsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: AlertsService, useValue: api },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('shows a rule with its state, current value against the threshold and no banner when nothing fires', fakeAsync(() => {
    create();

    expect(element('rule-row-1')?.textContent).toContain('5xx élevé');
    expect(element('rule-state')?.textContent).toContain('studio_alerts.states.ok');
    expect(element('rule-value')?.textContent).toContain('1.5 %');
    expect(element('rule-value')?.textContent).toContain('> 5 %');
    expect(element('alerts-banner')).toBeNull();
    expect(element('alerts-last-run')?.textContent).toContain('studio_alerts.last_run');
  }));

  it('shows the tab named in the URL (?tab=silences) and its header action', fakeAsync(() => {
    create();
    void TestBed.inject(Router).navigateByUrl('/?tab=silences');
    tick();
    fixture.detectChanges();

    expect(component.tabs.active()).toBe('silences');
    expect(element('silence-add')).not.toBeNull();
    expect(element('rule-add')).toBeNull();
    expect(element('tab-silences')?.getAttribute('aria-selected')).toBe('true');
  }));

  it('shows a banner and a danger pill when a rule is firing', fakeAsync(() => {
    api.overview.and.resolveTo({
      data: overview({ rules: [rule({ status: { ...rule().status, display: 'firing', state: 'firing' } })] }),
      error: null
    });
    create();

    expect(element('alerts-banner')?.textContent).toContain('5xx élevé');
    expect(element('rule-state')?.className).toContain('sp-pill--danger');
  }));

  it('shows an unknown metric and a silenced rule', fakeAsync(() => {
    api.overview.and.resolveTo({
      data: overview({ rules: [rule({ silenced: true, status: { ...rule().status, display: 'unknown', reading: 'unknown', last_value: null } })] }),
      error: null
    });
    create();

    expect(element('rule-state')?.textContent).toContain('studio_alerts.states.unknown');
    expect(element('rule-silenced')).not.toBeNull();
    expect(element('rule-value')?.textContent).toContain('studio_alerts.rules.no_value');
  }));

  it('warns when the evaluation never ran or is switched off', fakeAsync(() => {
    const base = overview();
    api.overview.and.resolveTo({ data: { ...base, meta: { ...base.meta, enabled: false, last_run_at: null } }, error: null });
    create();

    expect(element('alerts-last-run')?.textContent).toContain('studio_alerts.never_run');
    expect(element('alerts-disabled')).not.toBeNull();
  }));

  it('keeps the last list under the alert when loading fails', fakeAsync(() => {
    create();
    api.overview.and.resolveTo({ data: null, error: new OpsError('Down', 500, 'http_error') });

    void component.load();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('alerts-error')?.textContent).toContain('Down');
    expect(element('rule-row-1')).not.toBeNull();
  }));

  it('switches a rule off, and puts the switch back when the API refuses', fakeAsync(() => {
    create();

    void component.setRuleEnabled(rule(), { checked: false, source: { checked: true } } as never);
    flushMicrotasks();
    expect(api.updateRule).toHaveBeenCalledOnceWith(1, { enabled: false });
    expect(api.overview).toHaveBeenCalledTimes(2);

    api.updateRule.and.resolveTo({ data: null, error: new OpsError('Auth', 403, 'reauthentication_required') });
    const source = { checked: false };
    void component.setRuleEnabled(rule(), { checked: false, source } as never);
    flushMicrotasks();

    expect(source.checked).toBeTrue();
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('reauthentication_required');
  }));

  it('deletes a rule only after the confirmation says yes', fakeAsync(() => {
    create();

    dialog.open.and.returnValue(closing(false));
    void component.removeRule(rule());
    flushMicrotasks();
    expect(api.removeRule).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    void component.removeRule(rule());
    flushMicrotasks();
    expect(api.removeRule).toHaveBeenCalledOnceWith(1);
  }));

  it('opens the rule dialog with the metrics and the channels, and reloads after a save', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(rule({ id: 9 })));

    void component.editRule(null);
    flushMicrotasks();

    const data = dialog.open.calls.mostRecent().args[1]?.data as { rule: AlertRule | null; metrics: unknown[]; channels: unknown[] };
    expect(data.rule).toBeNull();
    expect(data.metrics.length).toBe(2);
    expect(data.channels.length).toBe(1);
    expect(api.overview).toHaveBeenCalledTimes(2);
  }));

  it('lists the channels without any secret, only the fact that one is stored, and shows the test result', fakeAsync(() => {
    create();
    showTab(1);

    expect(element('channel-row-1')?.textContent).toContain('hooks.example.com');
    expect(element('channel-secrets')).not.toBeNull();
    expect(element('channel-target')?.textContent).not.toContain('https://');

    api.testChannel.and.resolveTo({ data: { ok: false, message: 'HTTP 500.' }, error: null });
    void component.testChannel(channel());
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.testChannel).toHaveBeenCalledOnceWith(1);
    expect(element('channel-test-result')?.textContent).toContain('studio_alerts.channels.test_failed_detail');
    expect(element('channel-test-result')?.getAttribute('role')).toBe('alert');
  }));

  it('shows the history and asks again with the filters', fakeAsync(() => {
    create();
    showTab(2);

    expect(element('event-row-7')?.textContent).toContain('studio_alerts.events.fired');
    expect(element('events-pager')?.textContent).toContain('studio_alerts.history.page');

    component.setFilter({ type: 'resolved' });
    flushMicrotasks();

    expect(api.events.calls.mostRecent().args[0]).toEqual({ type: 'resolved', severity: '', rule_id: null, page: 1 });

    component.goToPage(2);
    flushMicrotasks();
    expect(api.events.calls.mostRecent().args[0]?.page).toBe(2);
  }));

  it('lists the silences and ends one', fakeAsync(() => {
    api.overview.and.resolveTo({
      data: overview({ silences: [{ id: 4, rule_id: null, until: '2026-11-20T10:00:00Z', reason: 'Release', created_at: null }] }),
      error: null
    });
    create();
    showTab(3);

    expect(element('silence-row-4')?.textContent).toContain('Release');

    void component.endSilence({ id: 4, rule_id: null, until: '', reason: '', created_at: null });
    flushMicrotasks();

    expect(api.removeSilence).toHaveBeenCalledOnceWith(4);
  }));
});

describe('AlertRuleDialogComponent', () => {
  let api: jasmine.SpyObj<AlertsService>;
  let ref: jasmine.SpyObj<MatDialogRef<AlertRuleDialogComponent>>;

  const data = (stored: AlertRule | null): unknown => ({
    rule: stored,
    metrics: overview().meta.metrics,
    channels: overview().channels
  });

  const open = (stored: AlertRule | null): { fixture: ComponentFixture<AlertRuleDialogComponent>; component: AlertRuleDialogComponent } => {
    TestBed.overrideProvider(MAT_DIALOG_DATA, { useValue: data(stored) });
    const fixture = TestBed.createComponent(AlertRuleDialogComponent);
    fixture.detectChanges();
    return { fixture, component: fixture.componentInstance };
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<AlertsService>('AlertsService', ['createRule', 'updateRule', 'metrics']);
    ref = jasmine.createSpyObj<MatDialogRef<AlertRuleDialogComponent>>('MatDialogRef', ['close']);
    api.createRule.and.resolveTo({ data: rule({ id: 5 }), error: null });
    api.updateRule.and.resolveTo({ data: rule(), error: null });
    api.metrics.and.resolveTo({ data: [{ key: 'api_5xx_rate', unit: '%', status: 'value', value: 2.5 }], error: null });

    await TestBed.configureTestingModule({
      imports: [AlertRuleDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: AlertsService, useValue: api },
        { provide: MatDialogRef, useValue: ref },
        { provide: MAT_DIALOG_DATA, useValue: data(null) }
      ]
    }).compileComponents();
  });

  it('refuses an empty name', async () => {
    const { component } = open(null);

    await component.save();

    expect(api.createRule).not.toHaveBeenCalled();
    expect(component.form.controls.name.invalid).toBeTrue();
  });

  it('shows the current value of the chosen metric', async () => {
    const { fixture } = open(null);
    await fixture.whenStable();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="rule-metric-current"]').textContent).toContain('studio_alerts.rules.current_value');
  });

  it('creates a rule with numbers, channels and trimmed text', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: ' Jobs ', metric: 'failed_jobs', threshold: 10, window_minutes: 15, for_minutes: 0, channels: [1], notes: '  ' });

    await component.save();

    expect(api.createRule).toHaveBeenCalledOnceWith({
      name: 'Jobs',
      enabled: true,
      metric: 'failed_jobs',
      comparator: '>',
      threshold: 10,
      window_minutes: 15,
      for_minutes: 0,
      severity: 'warning',
      channels: [1],
      repeat_minutes: 60,
      notes: null
    });
    expect(ref.close).toHaveBeenCalledWith(rule({ id: 5 }));
  });

  it('updates a stored rule', async () => {
    const { component } = open(rule());

    await component.save();

    expect(api.updateRule.calls.mostRecent().args[0]).toBe(1);
    expect(api.createRule).not.toHaveBeenCalled();
  });

  it('shows what the API refuses and asks for the password when needed', async () => {
    api.createRule.and.resolveTo({ data: null, error: new OpsError('Invalid', 422, 'validation_failed', { name: ['Taken.'] }) });
    const { fixture, component } = open(null);
    component.form.patchValue({ name: 'x' });

    await component.save();
    fixture.detectChanges();

    expect(ref.close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.textContent).toContain('Taken.');

    api.createRule.and.resolveTo({ data: null, error: new OpsError('Auth', 403, 'reauthentication_required') });
    await component.save();
    expect(component.formError()).toBe('studio_alerts.errors.reauthentication_required');
  });
});

describe('AlertChannelDialogComponent', () => {
  let api: jasmine.SpyObj<AlertsService>;
  let ref: jasmine.SpyObj<MatDialogRef<AlertChannelDialogComponent>>;

  const open = (stored: AlertChannel | null): { fixture: ComponentFixture<AlertChannelDialogComponent>; component: AlertChannelDialogComponent } => {
    TestBed.overrideProvider(MAT_DIALOG_DATA, { useValue: { channel: stored } });
    const fixture = TestBed.createComponent(AlertChannelDialogComponent);
    fixture.detectChanges();
    return { fixture, component: fixture.componentInstance };
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<AlertsService>('AlertsService', ['createChannel', 'updateChannel']);
    ref = jasmine.createSpyObj<MatDialogRef<AlertChannelDialogComponent>>('MatDialogRef', ['close']);
    api.createChannel.and.resolveTo({ data: channel({ id: 5 }), error: null });
    api.updateChannel.and.resolveTo({ data: channel(), error: null });

    await TestBed.configureTestingModule({
      imports: [AlertChannelDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: AlertsService, useValue: api },
        { provide: MatDialogRef, useValue: ref },
        { provide: MAT_DIALOG_DATA, useValue: { channel: null } }
      ]
    }).compileComponents();
  });

  it('needs valid recipients for an e-mail channel', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'Mail', recipients: 'not-an-email' });
    await component.save();
    expect(api.createChannel).not.toHaveBeenCalled();

    component.form.patchValue({ recipients: 'ops@example.com\ndev@example.com' });
    await component.save();

    expect(api.createChannel).toHaveBeenCalledOnceWith({
      name: 'Mail',
      type: 'email',
      enabled: true,
      settings: { recipients: ['ops@example.com', 'dev@example.com'] },
      secrets: {}
    });
  });

  it('needs international phone numbers for an SMS channel', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'Sms', type: 'sms', phones: '0612345678' });
    component.refresh();
    await component.save();
    expect(api.createChannel).not.toHaveBeenCalled();

    component.form.patchValue({ phones: '+33612345678' });
    await component.save();

    expect(api.createChannel.calls.mostRecent().args[0].settings).toEqual({ phones: ['+33612345678'] });
  });

  it('sends the webhook address as a secret and wipes it from the form once saved', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'Hook', type: 'webhook', preset: 'slack', url: 'https://hooks.example.com/T/B/X', header_name: '' });
    component.refresh();

    await component.save();

    const input = api.createChannel.calls.mostRecent().args[0];
    expect(input.secrets).toEqual({ url: 'https://hooks.example.com/T/B/X' });
    expect(input.settings).toEqual({ preset: 'slack', header_name: '' });
    expect(component.form.controls.url.value).toBe('');
    expect(ref.close).toHaveBeenCalled();
  });

  it('keeps the stored address when the field stays empty and cannot change the type', async () => {
    const { fixture, component } = open(channel());
    fixture.detectChanges();

    expect(component.form.controls.type.disabled).toBeTrue();
    expect(fixture.nativeElement.querySelector('[data-testid="channel-url-hint"]').textContent).toContain('studio_alerts.channels.hints.url_keep');

    await component.save();

    const [id, changes] = api.updateChannel.calls.mostRecent().args;
    expect(id).toBe(1);
    expect(changes.secrets).toEqual({});
    expect('type' in changes).toBeFalse();
  });

  it('removes the stored header value when the header is no longer sent', async () => {
    const { component } = open(channel());
    component.form.patchValue({ header_name: '' });

    await component.save();

    expect(api.updateChannel.calls.mostRecent().args[1].clear_secrets).toEqual(['header_value']);
  });

  it('shows the refusal of the API under the address field', async () => {
    api.createChannel.and.resolveTo({ data: null, error: new OpsError('Invalid', 422, 'validation_failed', { 'secrets.url': ['Refused address.'] }) });
    const { fixture, component } = open(null);
    component.form.patchValue({ name: 'Hook', type: 'webhook', url: 'http://169.254.169.254/' });
    component.refresh();

    await component.save();
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('Refused address.');
  });
});

describe('AlertSilenceDialogComponent', () => {
  let api: jasmine.SpyObj<AlertsService>;
  let ref: jasmine.SpyObj<MatDialogRef<AlertSilenceDialogComponent>>;

  beforeEach(async () => {
    api = jasmine.createSpyObj<AlertsService>('AlertsService', ['createSilence']);
    ref = jasmine.createSpyObj<MatDialogRef<AlertSilenceDialogComponent>>('MatDialogRef', ['close']);
    api.createSilence.and.resolveTo({ data: { id: 1, rule_id: 1, until: '', reason: 'x', created_at: null }, error: null });

    await TestBed.configureTestingModule({
      imports: [AlertSilenceDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: AlertsService, useValue: api },
        { provide: MatDialogRef, useValue: ref },
        { provide: MAT_DIALOG_DATA, useValue: { rules: [rule()], ruleId: 1 } }
      ]
    }).compileComponents();
  });

  it('needs a reason, then silences the rule until the chosen date', async () => {
    const fixture = TestBed.createComponent(AlertSilenceDialogComponent);
    fixture.detectChanges();
    const component = fixture.componentInstance;

    await component.save();
    expect(api.createSilence).not.toHaveBeenCalled();

    component.form.patchValue({ reason: ' Release ' });
    await component.save();

    const input = api.createSilence.calls.mostRecent().args[0];
    expect(input.rule_id).toBe(1);
    expect(input.reason).toBe('Release');
    expect(new Date(input.until).getTime()).toBeGreaterThan(Date.now());
    expect(ref.close).toHaveBeenCalled();
  });

  it('moves the end of the silence with the quick durations', () => {
    const fixture = TestBed.createComponent(AlertSilenceDialogComponent);
    fixture.detectChanges();
    const component = fixture.componentInstance;

    (component as unknown as { setHours(hours: number): void }).setHours(24);

    expect(new Date(component.form.controls.until.value).getTime() - Date.now()).toBeGreaterThan(23 * 3600_000);
  });
});
