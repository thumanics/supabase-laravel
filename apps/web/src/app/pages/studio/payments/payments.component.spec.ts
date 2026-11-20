import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Clipboard } from '@angular/cdk/clipboard';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { provideNativeDateAdapter } from '@angular/material/core';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OPS_API_URL } from '../ops/ops-http';
import { PaymentsComponent, paymentDateFormats } from './payments.component';
import {
  EMPTY_PAYMENT_FILTERS,
  PaymentDetail,
  PaymentProviderCard,
  PaymentRow,
  PaymentsOverview,
  PaymentsPage,
  PaymentsService,
  formatAmount,
  paymentTone,
  relativeTime,
  successTone,
  toIsoDay,
  toMinor
} from './payments.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const card = (overrides: Partial<PaymentProviderCard> = {}): PaymentProviderCard => ({
  provider: 'wave',
  mode: 'test',
  enabled: true,
  configured: true,
  currencies: ['XOF'],
  requires_phone: false,
  supports_refund: true,
  webhook_url: 'https://api.example.com/api/payments/webhooks/wave',
  last_webhook_at: '2026-11-20T10:00:00Z',
  count_24h: 12,
  pending_24h: 1,
  success_rate_24h: 91.7,
  ...overrides
});

const overview = (): PaymentsOverview => ({
  providers: [
    card(),
    card({ provider: 'orange_money', supports_refund: false, last_webhook_at: null, success_rate_24h: null, count_24h: 0 }),
    card({ provider: 'mtn_momo', mode: 'production', requires_phone: true, supports_refund: false, success_rate_24h: 50 })
  ],
  meta: { statuses: ['pending', 'succeeded', 'failed', 'cancelled', 'expired', 'refunding', 'refunded'], ttl_minutes: 30, currencies: ['XOF', 'GHS'], exponents: { XOF: 0, GHS: 2 } }
});

const row = (overrides: Partial<PaymentRow> = {}): PaymentRow => ({
  id: 'p1',
  provider: 'wave',
  status: 'succeeded',
  amount: 5000,
  currency: 'XOF',
  amount_display: '5000 XOF',
  description: 'Facture 12',
  reference: 'PABC123',
  phone: '+22*********42',
  failure_reason: null,
  created_at: '2026-11-20T10:00:00Z',
  paid_at: '2026-11-20T10:01:00Z',
  last_checked_at: null,
  provider_status: 'succeeded',
  user: { id: 4, name: 'Awa Diop' },
  ...overrides
});

const detail = (overrides: Partial<PaymentDetail> = {}): PaymentDetail => ({
  ...row(),
  provider_reference: 'cos-1',
  events: [
    { id: 1, type: 'created', signature: null, from_status: null, to_status: 'pending', provider_status: null, note: null, created_at: '2026-11-20T10:00:00Z' },
    { id: 2, type: 'webhook', signature: 'valid', from_status: 'pending', to_status: 'succeeded', provider_status: 'succeeded', note: null, created_at: '2026-11-20T10:01:00Z' }
  ],
  ...overrides
});

const page = (items: PaymentRow[] = [row(), row({ id: 'p2', status: 'failed', provider: 'orange_money' })]): PaymentsPage => ({
  items,
  meta: { page: 1, last_page: 2, total: 30, per_page: 25 }
});

describe('PaymentsService', () => {
  const setup = (): { http: HttpTestingController; service: PaymentsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(PaymentsService) };
  };

  it('sends only the filters that are set, amounts as digits', async () => {
    const { http, service } = setup();

    const pending = service.list({ ...EMPTY_PAYMENT_FILTERS, status: 'failed', provider: 'wave', min_amount: '500', max_amount: 'abc', page: 2 });
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/payments/items');
    expect(request.request.params.get('status')).toBe('failed');
    expect(request.request.params.get('provider')).toBe('wave');
    expect(request.request.params.get('min_amount')).toBe('500');
    expect(request.request.params.has('max_amount')).toBeFalse();
    expect(request.request.params.get('page')).toBe('2');
    request.flush({ data: page() });
    await pending;
    http.verify();
  });

  it('asks for the whole last day of a range', async () => {
    const { http, service } = setup();

    const pending = service.list({ ...EMPTY_PAYMENT_FILTERS, from: '2026-11-01', to: '2026-11-20' });
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/payments/items');
    expect(request.request.params.get('from')).toBe('2026-11-01');
    expect(request.request.params.get('to')).toBe('2026-11-20 23:59:59');
    request.flush({ data: page() });
    await pending;
    http.verify();
  });

  it('adds up the succeeded payments of the last 24 hours per currency, and stops at an older one', async () => {
    const { http, service } = setup();
    const now = Date.parse('2026-11-20T12:00:00Z');

    const pending = service.collected(new Date(now - 24 * 3_600_000), now);
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/payments/items');
    expect(request.request.params.get('status')).toBe('succeeded');
    request.flush({
      data: {
        items: [
          row({ id: 'a', amount: 5000, currency: 'XOF', paid_at: '2026-11-20T10:00:00Z' }),
          row({ id: 'b', amount: 2500, currency: 'XOF', paid_at: '2026-11-20T09:00:00Z' }),
          row({ id: 'c', amount: 1250, currency: 'GHS', paid_at: '2026-11-20T08:00:00Z' }),
          row({ id: 'd', amount: 9999, currency: 'XOF', paid_at: '2026-11-18T08:00:00Z' })
        ],
        meta: { page: 1, last_page: 3, total: 60, per_page: 25 }
      }
    });
    const result = await pending;
    expect(result.data).toEqual({ totals: { XOF: 7500, GHS: 1250 }, partial: false });
    http.verify();
  });

  it('creates a test payment in minor units', async () => {
    const { http, service } = setup();

    const pending = service.test({ provider: 'mtn_momo', amount: 12.5, currency: 'GHS', phone: ' +233200000000 ' }, { GHS: 2 });
    const request = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/payments/test' });
    expect(request.request.body).toEqual({ provider: 'mtn_momo', amount: 1250, currency: 'GHS', phone: '+233200000000' });
    request.flush({ data: detail() }, { status: 201, statusText: 'Created' });
    expect((await pending).data?.id).toBe('p1');
    http.verify();
  });

  it('asks the refund and keeps the API refusal', async () => {
    const { http, service } = setup();

    const pending = service.refund('p1');
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/payments/p1/refund' }).flush({ message: 'No.', code: 'refund_refused' }, { status: 422, statusText: 'Unprocessable' });
    expect((await pending).error?.status).toBe(422);
    http.verify();
  });
});

describe('payments helpers', () => {
  it('writes an amount with its currency: XOF without decimals, GHS with two', () => {
    const clean = (text: string): string => text.replace(/\s/g, ' ');
    expect(clean(formatAmount(5000, 'XOF', { XOF: 0 }, 'fr-FR'))).toBe('5 000 F CFA');
    expect(clean(formatAmount(1250, 'GHS', { GHS: 2 }, 'en-US'))).toContain('12.50');
    expect(formatAmount(1250, 'ZZZ1', { ZZZ1: 2 }, 'en-US')).toBe('12.50 ZZZ1');
  });

  it('says how long ago a date is, in the locale', () => {
    const now = Date.parse('2026-11-20T12:00:00Z');
    expect(relativeTime('2026-11-20T11:55:00Z', now, 'fr-FR')).toBe('il y a 5 minutes');
    expect(relativeTime('2026-11-19T12:00:00Z', now, 'en-US')).toBe('yesterday');
    expect(relativeTime(null, now, 'fr-FR')).toBe('');
  });

  it('turns a picked date into a day, from a Date or a Moment-like value', () => {
    expect(toIsoDay(new Date(2026, 10, 5))).toBe('2026-11-05');
    expect(toIsoDay({ toDate: () => new Date(2026, 0, 31) })).toBe('2026-01-31');
    expect(toIsoDay(null)).toBe('');
  });

  it('tones the status and the success rate', () => {
    expect(paymentTone('succeeded')).toBe('sp-pill--ok');
    expect(paymentTone('failed')).toBe('sp-pill--danger');
    expect(paymentTone('pending')).toBe('sp-pill--warn');
    expect(paymentTone('cancelled')).toBe('');
    expect(successTone(null)).toBe('');
    expect(successTone(95)).toBe('sp-pill--ok');
    expect(successTone(80)).toBe('sp-pill--warn');
    expect(successTone(50)).toBe('sp-pill--danger');
  });

  it('converts to minor units with the decimals of the currency', () => {
    expect(toMinor(5000, 'XOF', { XOF: 0 })).toBe(5000);
    expect(toMinor(12.5, 'GHS', { GHS: 2 })).toBe(1250);
  });
});

describe('paymentDateFormats', () => {
  it('writes the range like the rest of the app: day first in French, month first in English', () => {
    TestBed.configureTestingModule({
      providers: [...providePageToolbarTesting()], imports: [TranslateModule.forRoot()] });
    const translate = TestBed.inject(TranslateService);

    translate.use('fr');
    expect(TestBed.runInInjectionContext(paymentDateFormats).display.dateInput).toBe('DD/MM/YYYY');
    translate.use('en');
    expect(TestBed.runInInjectionContext(paymentDateFormats).display.dateInput).toBe('MM/DD/YYYY');
  });
});

describe('PaymentsComponent', () => {
  let fixture: ComponentFixture<PaymentsComponent>;
  let component: PaymentsComponent;
  let api: jasmine.SpyObj<PaymentsService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let clipboard: jasmine.SpyObj<Clipboard>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => Array.from(fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`));

  /** Shows a tab and lets the page draw it. */
  const show = (id: string): void => {
    component.tabs.selectId(id);
    fixture.detectChanges();
  };

  const create = (): void => {
    fixture = TestBed.createComponent(PaymentsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<PaymentsService>('PaymentsService', ['overview', 'list', 'detail', 'refresh', 'refund', 'test', 'collected']);
    api.collected.and.resolveTo({ data: { totals: { XOF: 15000 }, partial: false }, error: null });
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.overview.and.resolveTo({ data: overview(), error: null });
    api.list.and.resolveTo({ data: page(), error: null });
    api.detail.and.resolveTo({ data: detail(), error: null });
    api.refresh.and.resolveTo({ data: detail({ status: 'succeeded' }), error: null });
    api.refund.and.resolveTo({ data: detail({ status: 'refunded' }), error: null });
    api.test.and.resolveTo({ data: detail({ status: 'pending' }), error: null });

    await TestBed.configureTestingModule({
      imports: [PaymentsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideNativeDateAdapter(),
        provideRouter([]),
        { provide: PaymentsService, useValue: api },
        { provide: Clipboard, useValue: clipboard },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('shows a card per provider and the payments', fakeAsync(() => {
    create();

    expect(element('provider-wave')).not.toBeNull();
    expect(element('provider-orange_money')).not.toBeNull();
    expect(element('provider-wave')!.querySelector('[data-testid="provider-mode"]')!.textContent).toContain('studio_payments.mode.test');
    expect(element('provider-mtn_momo')!.querySelector('[data-testid="provider-mode"]')!.textContent).toContain('studio_payments.mode.production');
    expect(element('provider-wave')!.querySelector('[data-testid="provider-rate"]')!.textContent).toContain('91.7');
    expect(element('provider-orange_money')!.querySelector('[data-testid="provider-rate"]')).toBeNull();
    expect(Array.from(element('provider-wave')!.querySelectorAll('.pm-chip')).map((chip) => chip.textContent?.trim())).toEqual(['XOF']);
  }));

  it('adds up the 24 hours in tiles: payments, success rate, collected amount per currency, pending', fakeAsync(() => {
    create();

    expect(element('kpi-count')!.textContent).toContain('24');
    // 11 ended at 91.7 % and 11 ended at 50 %: (10.087 + 5.5) / 22 = 70.8 %
    expect(component.kpis().rate).toBeGreaterThan(70.7);
    expect(component.kpis().rate).toBeLessThan(71);
    expect(element('kpi-rate')!.textContent).toContain(' %');
    expect(element('kpi-pending')!.textContent).toContain('3');
    expect(element('kpi-amount-XOF')!.textContent?.replace(/\D/g, '')).toBe('15000');
    expect(api.collected).toHaveBeenCalled();
  }));

  it('lists the payments with amounts written for the currency, the reference and the masked number', fakeAsync(() => {
    create();
    show('payments');

    const expected = formatAmount(5000, 'XOF', { XOF: 0, GHS: 2 }, 'en-US');
    expect(all('payment-amount').map((cell) => cell.textContent?.trim())).toEqual([expected, expected]);
    expect(expected).not.toContain('.00');
    expect(element('payment-p1')!.textContent).toContain('PABC123');
    expect(element('payment-p1')!.querySelector('[data-testid="payment-row-phone"]')!.textContent).toContain('+22*********42');
    expect(element('payments-filters')!.classList).toContain('sp-bar');
  }));

  it('copies the webhook URL and says so', fakeAsync(() => {
    create();

    expect(element('provider-wave')!.querySelector('[data-testid="provider-webhook-url"]')!.textContent).toContain('/api/payments/webhooks/wave');
    (element('copy-wave') as HTMLButtonElement).click();

    expect(clipboard.copy).toHaveBeenCalledWith('https://api.example.com/api/payments/webhooks/wave');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_payments.copied');
  }));

  it('links a provider that is not configured to the Paiements tab of the Configuration', fakeAsync(() => {
    const open = overview();
    open.providers[1] = { ...open.providers[1], configured: false };
    api.overview.and.resolveTo({ data: open, error: null });
    create();

    const state = element('provider-orange_money')!.querySelector('[data-testid="provider-state"]') as HTMLAnchorElement;
    expect(state.tagName).toBe('A');
    expect(state.getAttribute('href')).toContain('/index/studio/configuration?tab=payments');
    expect(element('provider-wave')!.querySelector('[data-testid="provider-state"]')!.tagName).toBe('SPAN');
  }));

  it('shows the tab named in the URL (?tab=payments)', fakeAsync(() => {
    create();
    void TestBed.inject(Router).navigateByUrl('/?tab=payments');
    tick();
    fixture.detectChanges();

    expect(component.tabs.active()).toBe('payments');
    expect(element('payments-table')).not.toBeNull();
    expect(element('tab-payments')?.getAttribute('aria-selected')).toBe('true');
  }));

  it('keeps the tab in the URL and opens the one asked', fakeAsync(() => {
    create();
    const router = TestBed.inject(Router);

    expect(component.tabs.active()).toBe('overview');
    show('payments');
    tick();
    expect(router.url).toContain('tab=payments');
    expect(element('payments-table')).not.toBeNull();
    expect(element('payments-providers')).toBeNull();
  }));

  it('filters by a date range, sends nothing until both ends are picked, and opens the amounts on request', fakeAsync(() => {
    create();
    show('payments');
    expect(element('payments-more')).toBeNull();

    component.range.setValue({ start: new Date(2026, 10, 1), end: null });
    component.applyRange();
    flushMicrotasks();
    expect(api.list).not.toHaveBeenCalledWith(jasmine.objectContaining({ from: '2026-11-01' }));

    component.range.setValue({ start: new Date(2026, 10, 1), end: new Date(2026, 10, 20) });
    component.applyRange();
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith(jasmine.objectContaining({ from: '2026-11-01', to: '2026-11-20', page: 1 }));

    (element('payments-more-filters') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element('payments-more')).not.toBeNull();
    expect(element('payments-filter-min')).not.toBeNull();
    // A native date input is gone: the range uses the date picker of the app.
    expect((element('payments-filter-from') as HTMLInputElement).type).not.toBe('date');

    component.resetFilters();
    expect(component.range.value).toEqual({ start: null, end: null });
  }));

  it('shows an illustrated empty state', fakeAsync(() => {
    api.list.and.resolveTo({ data: { items: [], meta: { page: 1, last_page: 1, total: 0, per_page: 25 } }, error: null });
    create();
    show('payments');

    expect(element('payments-empty')!.querySelector('mat-icon')).not.toBeNull();
    expect(element('payments-table')).toBeNull();
  }));

  it('filters by status and provider and resets', fakeAsync(() => {
    create();

    component.setFilter({ status: 'failed' });
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith(jasmine.objectContaining({ status: 'failed', page: 1 }));

    component.setFilter({ provider: 'wave' });
    component.goTo(2);
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith(jasmine.objectContaining({ provider: 'wave', page: 2 }));

    component.resetFilters();
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith(EMPTY_PAYMENT_FILTERS);
  }));

  it('opens the drawer with the timeline, refreshes and refunds a Wave payment', fakeAsync(() => {
    create();
    show('payments');

    (element('payment-p1') as HTMLElement).click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.detail).toHaveBeenCalledWith('p1');
    expect(element('payment-drawer')).not.toBeNull();
    expect(all('payment-timeline').length).toBe(1);
    expect(element('payment-timeline')!.querySelectorAll('li').length).toBe(2);
    expect(element('payment-phone')!.textContent).toContain('+22*********42');
    expect(element('payment-refund')).not.toBeNull();
    expect(element('payment-refresh')).toBeNull();

    (element('payment-refund') as HTMLElement).click();
    flushMicrotasks();
    fixture.detectChanges();
    expect(api.refund).toHaveBeenCalledWith('p1');
    expect(component.selected()?.status).toBe('refunded');
    expect(element('payment-refund')).toBeNull();

    (element('payment-close') as HTMLElement).click();
    fixture.detectChanges();
    expect(element('payment-drawer')).toBeNull();
  }));

  it('offers no refund for a provider that cannot', fakeAsync(() => {
    api.detail.and.resolveTo({ data: detail({ provider: 'orange_money' }), error: null });
    create();
    show('payments');

    (element('payment-p1') as HTMLElement).click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('payment-refund')).toBeNull();
  }));

  it('refreshes a pending payment', fakeAsync(() => {
    api.detail.and.resolveTo({ data: detail({ status: 'pending', paid_at: null }), error: null });
    create();
    show('payments');

    (element('payment-p1') as HTMLElement).click();
    flushMicrotasks();
    fixture.detectChanges();
    (element('payment-refresh') as HTMLElement).click();
    flushMicrotasks();

    expect(api.refresh).toHaveBeenCalledWith('p1');
  }));

  it('offers the test payment for a provider in test mode only', fakeAsync(() => {
    create();
    show('test');

    expect(component.testable().map((item) => item.provider)).toEqual(['wave', 'orange_money']);
    expect(element('payments-test-send')).not.toBeNull();
    expect((element('payments-test-send') as HTMLButtonElement).disabled).toBeTrue();

    component.testAmount.set('500');
    fixture.detectChanges();
    expect((element('payments-test-send') as HTMLButtonElement).disabled).toBeFalse();

    component.sendTest();
    flushMicrotasks();
    expect(api.test).toHaveBeenCalledWith({ provider: 'wave', amount: 500, currency: 'XOF', phone: '' }, { XOF: 0, GHS: 2 });
    expect(snackbar.open).toHaveBeenCalled();
  }));

  it('hides the test form when every provider is in production', fakeAsync(() => {
    const production = overview();
    production.providers = production.providers.map((item) => ({ ...item, mode: 'production' as const }));
    api.overview.and.resolveTo({ data: production, error: null });
    create();

    expect(component.tabIds()).toEqual(['overview', 'payments']);
    expect(element('payments-test-send')).toBeNull();
  }));

  it('shows the load error', fakeAsync(() => {
    api.overview.and.resolveTo({ data: null, error: { message: 'down', status: 500, code: null } as never });
    create();

    expect(element('payments-error')).not.toBeNull();
  }));
});
