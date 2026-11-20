import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { INTERNATIONAL_NUMBER, SmsComponent } from './sms.component';
import {
  EMPTY_SMS_FILTERS,
  SmsMessageRow,
  SmsMessagesPage,
  SmsOverview,
  SmsProviderStatus,
  SmsService,
  failureTone,
  smsStatusTone
} from './sms.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const provider = (overrides: Partial<SmsProviderStatus> = {}): SmsProviderStatus => ({
  name: 'android_gateway',
  configured: true,
  position: 1,
  reachable: true,
  authorized: true,
  gateway_status: 'pass',
  device_last_seen: '2026-11-19T10:00:00Z',
  device_online: true,
  last_success_at: '2026-11-19T09:55:00Z',
  last_failure_at: null,
  last_error: null,
  sent_24h: 4,
  delivered_24h: 10,
  failed_24h: 2,
  failure_rate_24h: 12.5,
  ...overrides
});

const overview = (overrides: Partial<SmsOverview> = {}): SmsOverview => ({
  checked_at: '2026-11-19T10:00:05Z',
  providers: [provider(), provider({ name: 'twilio', position: 2, reachable: null, authorized: null, gateway_status: null, device_last_seen: null, device_online: null, failure_rate_24h: null })],
  totals: { sent: 4, delivered: 10, failed: 2, queued: 0 },
  meta: {
    order: ['android_gateway', 'twilio'],
    purposes: ['otp', 'alert', 'test', 'other'],
    statuses: ['queued', 'sent', 'delivered', 'failed'],
    webhook_url: 'https://api.example.com/api/sms/webhooks/android-gateway',
    webhook_configured: true,
    retention_days: 30,
    global_hourly_cap: 120,
    sms_enabled: true
  },
  ...overrides
});

const row = (overrides: Partial<SmsMessageRow> = {}): SmsMessageRow => ({
  id: 'm1',
  provider: 'android_gateway',
  recipient: '+33*******78',
  purpose: 'otp',
  status: 'delivered',
  body: null,
  error: null,
  attempts: 1,
  created_at: '2026-11-19T10:00:00Z',
  sent_at: '2026-11-19T10:00:01Z',
  delivered_at: '2026-11-19T10:00:05Z',
  failed_at: null,
  ...overrides
});

const log = (items: SmsMessageRow[] = [row(), row({ id: 'm2', status: 'failed', error: 'HTTP 503', attempts: 2 })]): SmsMessagesPage => ({
  items,
  meta: { page: 1, last_page: 3, total: 60, per_page: 25 }
});

describe('SmsService', () => {
  const setup = (): { http: HttpTestingController; service: SmsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(SmsService) };
  };

  it('reads the status, and a fresh one on demand', async () => {
    const { http, service } = setup();

    const first = service.overview();
    http.expectOne((req) => req.url === 'http://api.test/api/studio/sms' && req.params.keys().length === 0).flush({ data: overview() });
    expect((await first).data?.providers.length).toBe(2);

    const fresh = service.overview(true);
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/sms');
    expect(request.request.params.get('fresh')).toBe('1');
    request.flush({ data: overview() });
    await fresh;
  });

  it('sends only the filters that are set', async () => {
    const { http, service } = setup();

    const pending = service.messages({ ...EMPTY_SMS_FILTERS, status: 'failed', from: '2026-11-01', page: 2 });
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/sms/messages');
    expect(request.request.params.get('status')).toBe('failed');
    expect(request.request.params.get('from')).toBe('2026-11-01');
    expect(request.request.params.get('page')).toBe('2');
    expect(request.request.params.has('purpose')).toBeFalse();
    expect(request.request.params.has('to')).toBeFalse();
    request.flush({ data: log() });
    await pending;
    http.verify();
  });

  it('posts the test number and the webhook registration', async () => {
    const { http, service } = setup();

    const test = service.sendTest('+33612345678');
    const request = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/sms/test' });
    expect(request.request.body).toEqual({ phone: '+33612345678' });
    request.flush({ data: { ok: true, status: 'sent', provider: 'android_gateway', error: null } });
    expect((await test).data?.ok).toBeTrue();

    const webhook = service.registerWebhook(true);
    const registration = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/sms/webhook/register' });
    expect(registration.request.body).toEqual({ rotate: true });
    registration.flush({ message: 'No.', code: 'https_required' }, { status: 422, statusText: 'Unprocessable' });
    expect((await webhook).error?.status).toBe(422);
    http.verify();
  });
});

describe('sms helpers', () => {
  it('tones the status and the failure rate', () => {
    expect(smsStatusTone('delivered')).toBe('sp-pill--ok');
    expect(smsStatusTone('failed')).toBe('sp-pill--danger');
    expect(smsStatusTone('queued')).toBe('');
    expect(failureTone(null)).toBe('');
    expect(failureTone(5)).toBe('sp-pill--ok');
    expect(failureTone(10)).toBe('sp-pill--warn');
    expect(failureTone(30)).toBe('sp-pill--danger');
  });

  it('accepts international numbers only', () => {
    expect(INTERNATIONAL_NUMBER.test('+33 6 12 34 56 78')).toBeTrue();
    expect(INTERNATIONAL_NUMBER.test('0612345678')).toBeFalse();
    expect(INTERNATIONAL_NUMBER.test('+0612345678')).toBeFalse();
  });
});

describe('SmsComponent', () => {
  let fixture: ComponentFixture<SmsComponent>;
  let component: SmsComponent;
  let api: jasmine.SpyObj<SmsService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => Array.from(fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`));

  const create = (): void => {
    fixture = TestBed.createComponent(SmsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  /** Shows a tab and lets the page draw it. */
  const show = (id: string): void => {
    component.tabs.selectId(id);
    fixture.detectChanges();
  };

  const type = (testId: string, value: string): void => {
    const input = element(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<SmsService>('SmsService', ['overview', 'messages', 'sendTest', 'registerWebhook']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.overview.and.resolveTo({ data: overview(), error: null });
    api.messages.and.resolveTo({ data: log(), error: null });
    api.sendTest.and.resolveTo({ data: { ok: true, status: 'sent', provider: 'android_gateway', error: null }, error: null });
    api.registerWebhook.and.resolveTo({
      data: { events: ['sms:sent'], url: 'https://api.example.com/x', key_generated: true, key_pushed: true, signing_key: null },
      error: null
    });

    await TestBed.configureTestingModule({
      imports: [SmsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: SmsService, useValue: api },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('shows a card per provider with its counts and the log with masked numbers', fakeAsync(() => {
    create();

    expect(all('provider-android_gateway').length).toBe(1);
    expect(element('provider-twilio')).not.toBeNull();
    expect(element('provider-android_gateway')?.textContent).toContain('10');
    expect(element('provider-rate')?.textContent).toContain('12.5 %');

    show('log');
    expect(all('sms-recipient').map((cell) => cell.textContent?.trim())).toEqual(['+33*******78', '+33*******78']);
    expect(element('sms-m2')?.textContent).toContain('HTTP 503');

    show('test');
    expect(element('sms-webhook-url')?.textContent).toContain('/api/sms/webhooks/android-gateway');
  }));

  it('splits the page in three tabs and keeps the one shown in the URL', fakeAsync(() => {
    create();
    const router = TestBed.inject(Router);

    expect(component.tabs.active()).toBe('state');
    expect(element('sms-providers')).not.toBeNull();
    expect(element('sms-table')).toBeNull();
    expect(element('sms-test-send')).toBeNull();

    show('log');
    tick();
    expect(router.url).toContain('tab=log');
    expect(element('sms-table')).not.toBeNull();
    expect(element('sms-providers')).toBeNull();

    show('test');
    expect(element('sms-test-send')).not.toBeNull();
    expect(element('sms-webhook-url')).not.toBeNull();
  }));

  it('shows the tab named in the URL (?tab=log)', fakeAsync(() => {
    create();
    void TestBed.inject(Router).navigateByUrl('/?tab=log');
    tick();
    fixture.detectChanges();

    expect(component.tabs.active()).toBe('log');
    expect(element('sms-table')).not.toBeNull();
    expect(element('sms-providers')).toBeNull();
    expect(element('tab-log')?.getAttribute('aria-selected')).toBe('true');
  }));

  it('judges the health of a provider', fakeAsync(() => {
    create();

    expect(component.health(provider())).toBe('ok');
    expect(component.health(provider({ configured: false }))).toBe('not_configured');
    expect(component.health(provider({ reachable: false }))).toBe('down');
    expect(component.health(provider({ authorized: false }))).toBe('down');
    expect(component.health(provider({ device_online: false }))).toBe('warn');
    expect(component.health(provider({ gateway_status: 'warn' }))).toBe('warn');
  }));

  it('reloads the log from the first page when a filter changes', fakeAsync(() => {
    create();
    api.messages.calls.reset();

    component.goTo(2);
    flushMicrotasks();
    expect(api.messages.calls.mostRecent().args[0].page).toBe(2);

    component.setFilter({ status: 'failed' });
    flushMicrotasks();
    expect(api.messages.calls.mostRecent().args[0]).toEqual({ ...EMPTY_SMS_FILTERS, status: 'failed', page: 1 });

    component.resetFilters();
    flushMicrotasks();
    expect(api.messages.calls.mostRecent().args[0]).toEqual(EMPTY_SMS_FILTERS);
  }));

  it('sends the test only for an international number', fakeAsync(() => {
    create();
    show('test');

    type('sms-test-phone', '0612345678');
    expect((element('sms-test-send') as HTMLButtonElement).disabled).toBeTrue();
    expect(element('sms-test-invalid')).not.toBeNull();

    type('sms-test-phone', '+33612345678');
    expect((element('sms-test-send') as HTMLButtonElement).disabled).toBeFalse();
    void component.sendTest();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.sendTest).toHaveBeenCalledOnceWith('+33612345678');
    expect(element('sms-test-result')?.textContent).toContain('studio_sms.test.ok');
  }));

  it('reports a failed test with its reason', fakeAsync(() => {
    api.sendTest.and.resolveTo({ data: { ok: false, status: 'failed', provider: null, error: 'refused' }, error: null });
    create();
    show('test');

    type('sms-test-phone', '+33612345678');
    void component.sendTest();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('sms-test-result')?.textContent).toContain('refused');
  }));

  it('tells that an action needs a recent authentication or was throttled', fakeAsync(() => {
    api.sendTest.and.resolveTo({ data: null, error: new OpsError('Too Many Attempts.', 429, 'throttled') });
    create();
    show('test');

    type('sms-test-phone', '+33612345678');
    void component.sendTest();
    flushMicrotasks();

    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_sms.errors.throttled');
  }));

  it('registers the webhook, and shows the key once when the gateway could not take it', fakeAsync(() => {
    api.registerWebhook.and.resolveTo({
      data: { events: ['sms:sent'], url: 'https://api.example.com/x', key_generated: true, key_pushed: false, signing_key: 'abc-secret-key' },
      error: null
    });
    create();
    show('test');

    (element('sms-register-webhook') as HTMLButtonElement).click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.registerWebhook).toHaveBeenCalledOnceWith(false);
    expect(element('sms-signing-key')?.textContent).toContain('abc-secret-key');

    (element('sms-key-dismiss') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element('sms-signing-key')).toBeNull();
    expect(fixture.nativeElement.textContent).not.toContain('abc-secret-key');
  }));

  it('does not show a key when the gateway took it', fakeAsync(() => {
    create();
    show('test');

    (element('sms-register-webhook') as HTMLButtonElement).click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('sms-signing-key')).toBeNull();
    expect(element('sms-webhook-result')).not.toBeNull();
  }));

  it('keeps the last state under an alert when the reload fails', fakeAsync(() => {
    create();
    api.overview.and.resolveTo({ data: null, error: new OpsError('down', 500, 'server_error') });

    void component.load();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('sms-error')).not.toBeNull();
    expect(element('provider-android_gateway')).not.toBeNull();
  }));
});
