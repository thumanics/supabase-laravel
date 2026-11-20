import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ApplicationRef } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNativeDateAdapter } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL } from '../ops/ops-http';
import { AccountingComponent } from './accounting.component';
import { AccountingMeta, AccountingService, EMPTY_ENTRY_FILTERS, EntriesPage, EntryDetail, describeError, entryTone, formatMinor } from './accounting.service';
import { TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const BASE = 'http://api.test/api/studio/accounting';

const meta = (): AccountingMeta => ({
  settings: {
    fiscal_start_month: 1,
    default_currency: 'XOF',
    csv_separator: ';',
    csv_decimal: ',',
    csv_date_format: 'd/m/Y',
    payments: { enabled: true, journal: 'MM', credit_account: '411', fee_account: '631', treasury: { wave: '5511' } }
  },
  currencies: { XOF: 0, EUR: 2 },
  journals: [
    { id: 1, code: 'VT', label: 'Journal des ventes', type: 'sales', active: true },
    { id: 4, code: 'MM', label: 'Journal de mobile money', type: 'mobile_money', active: true }
  ],
  journal_types: ['sales', 'purchases', 'bank', 'cash', 'mobile_money', 'misc'],
  account_types: ['heading', 'general'],
  providers: ['wave', 'orange_money', 'mtn_momo'],
  separators: [';', ',', '\t', '|'],
  decimals: [',', '.'],
  date_formats: ['d/m/Y', 'Y-m-d', 'Ymd']
});

const entries = (): EntriesPage => ({
  items: [
    { id: 7, reference: 'MM-2026-000001', number: 1, journal: { code: 'MM', label: 'Journal de mobile money' }, entry_date: '2026-11-20', label: 'Paiement Wave P1', piece_ref: 'P1', currency: 'XOF', status: 'validated', source_type: 'payment', source_id: 'x', source_kind: 'payment', reverses_entry_id: null, total: 125000 },
    { id: 8, reference: null, number: null, journal: { code: 'VT', label: 'Journal des ventes' }, entry_date: '2026-11-19', label: 'Facture F-1', piece_ref: null, currency: 'XOF', status: 'draft', source_type: null, source_id: null, source_kind: null, reverses_entry_id: null, total: 5000 }
  ],
  meta: { page: 1, last_page: 1, total: 2, per_page: 25 }
});

const detail = (id: number, status: 'draft' | 'validated'): EntryDetail => ({
  ...entries().items.find((e) => e.id === id)!,
  status,
  reversed_by: null,
  lines: [
    { line_no: 1, account: '5511', account_label: 'Monnaie électronique : Wave', label: null, debit: 125000, credit: 0, currency: 'XOF', third_party: null },
    { line_no: 2, account: '411', account_label: 'Clients', label: null, debit: 0, credit: 125000, currency: 'XOF', third_party: null }
  ]
});

describe('accounting helpers', () => {
  it('writes minor units with the decimals of the currency, integer arithmetic only', () => {
    expect(formatMinor(1250000, 'XOF', { XOF: 0 })).toBe('1 250 000');
    expect(formatMinor(125050, 'EUR', { EUR: 2 })).toBe('1 250,50');
    expect(formatMinor(5, 'EUR', { EUR: 2 })).toBe('0,05');
    expect(formatMinor(-4200, 'XOF', { XOF: 0 })).toBe('-4 200');
  });

  it('tones the status', () => {
    expect(entryTone('validated')).toBe('sp-pill--ok');
    expect(entryTone('draft')).toBe('sp-pill--warn');
  });

  it('says a refusal of the engine in words, else keeps the API message', () => {
    const translate = { instant: (key: string) => (key === 'studio_accounting.errors.unbalanced' ? 'Déséquilibrée' : key) } as unknown as TranslateService;
    expect(describeError(translate, new OpsError('raw', 422, 'unbalanced'))).toBe('Déséquilibrée');
    expect(describeError(translate, new OpsError('raw message', 422, 'other'))).toBe('raw message');
  });
});

describe('AccountingService', () => {
  const setup = (): { http: HttpTestingController; service: AccountingService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(AccountingService) };
  };

  it('sends only the entry filters that are set', async () => {
    const { http, service } = setup();

    const pending = service.entries({ ...EMPTY_ENTRY_FILTERS, status: 'draft', journal: 'VT', q: 'facture', page: 3 });
    const request = http.expectOne((req) => req.url === `${BASE}/entries`);
    expect(request.request.params.get('status')).toBe('draft');
    expect(request.request.params.get('journal')).toBe('VT');
    expect(request.request.params.get('q')).toBe('facture');
    expect(request.request.params.has('from')).toBeFalse();
    expect(request.request.params.get('page')).toBe('3');
    request.flush({ data: entries() });
    expect((await pending).data?.items.length).toBe(2);
    http.verify();
  });

  it('asks the signed export link with the filters set, drafts as a boolean', async () => {
    const { http, service } = setup();

    const pending = service.exportLink({ report: 'balance', format: 'pdf', from: '2026-01-01', to: '', journal: '', currency: 'XOF', include_drafts: false });
    const request = http.expectOne({ method: 'POST', url: `${BASE}/exports/link` });
    expect(request.request.body).toEqual({ report: 'balance', format: 'pdf', include_drafts: false, from: '2026-01-01', currency: 'XOF' });
    request.flush({ data: { url: 'http://api.test/api/accounting/exports/download?signature=x', expires_at: '2026-11-20T10:01:00Z' } });
    expect((await pending).data?.url).toContain('signature=');
    http.verify();
  });

  it('keeps the refusal code of a validation', async () => {
    const { http, service } = setup();

    const pending = service.validate(8);
    http.expectOne({ method: 'POST', url: `${BASE}/entries/8/validate` }).flush({ message: 'Closed.', code: 'period_closed' }, { status: 422, statusText: 'Unprocessable' });
    const result = await pending;
    expect(result.error?.code).toBe('period_closed');
    http.verify();
  });
});

describe('AccountingComponent', () => {
  let fixture: ComponentFixture<AccountingComponent>;
  let http: HttpTestingController;

  const settle = async (): Promise<void> => {
    for (let i = 0; i < 4; i++) {
      fixture.detectChanges();
      TestBed.inject(ApplicationRef).tick();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve, 0));
    }
  };

  const flushAll = async (): Promise<void> => {
    http.expectOne({ method: 'GET', url: `${BASE}/meta` }).flush({ data: meta() });
    await settle();
    http.expectOne((req) => req.url === `${BASE}/entries`).flush({ data: entries() });
    await settle();
  };

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [AccountingComponent, TranslateModule.forRoot()],
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), provideNoopAnimations(), provideNativeDateAdapter(), provideRouter([]), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    }).compileComponents();
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(AccountingComponent);
    fixture.detectChanges();
  });

  it('loads the settings, then the entries, in tabs', async () => {
    await flushAll();
    const root: HTMLElement = fixture.nativeElement;

    expect(root.querySelector('[data-testid="accounting-tabs"]')).not.toBeNull();
    expect(root.querySelectorAll('[data-testid="accounting-tabs"] a[mat-tab-link]').length).toBe(6);
    expect(root.querySelector('[data-testid="entry-7"]')?.textContent).toContain('MM-2026-000001');
    expect(root.querySelector('[data-testid="entry-7"]')?.textContent).toMatch(/125\D?000/);
    expect(root.querySelector('[data-testid="entry-8"]')?.textContent).toContain('—');
  });

  it('shows the tab named in the URL (?tab=accounts)', async () => {
    await flushAll();
    await TestBed.inject(Router).navigateByUrl('/?tab=accounts');
    fixture.detectChanges();
    const root: HTMLElement = fixture.nativeElement;

    expect(fixture.componentInstance.tabs.active()).toBe('accounts');
    expect(root.querySelector('[data-testid="tab-accounts"]')?.getAttribute('aria-selected')).toBe('true');
    expect(root.querySelector('[data-testid="entries-filters"]')).toBeNull();
  });

  it('opens a draft, validates it and reloads the list', async () => {
    await flushAll();
    const root: HTMLElement = fixture.nativeElement;

    (root.querySelector('[data-testid="entry-8"]') as HTMLElement).click();
    http.expectOne({ method: 'GET', url: `${BASE}/entries/8` }).flush({ data: detail(8, 'draft') });
    await settle();

    expect(root.querySelector('[data-testid="entry-drawer"]')).not.toBeNull();
    expect(root.querySelectorAll('[data-testid="entry-lines"] tbody tr').length).toBe(2);
    expect(root.querySelector('[data-testid="entry-reverse"]')).toBeNull();

    (root.querySelector('[data-testid="entry-validate"]') as HTMLElement).click();
    http.expectOne({ method: 'POST', url: `${BASE}/entries/8/validate` }).flush({ data: detail(8, 'validated') });
    await settle();
    http.expectOne((req) => req.url === `${BASE}/entries`).flush({ data: entries() });
    await settle();

    expect(root.querySelector('[data-testid="entry-drawer"]')).toBeNull();
  });

  it('offers the contre-passation for a validated entry only', async () => {
    await flushAll();
    const root: HTMLElement = fixture.nativeElement;

    (root.querySelector('[data-testid="entry-7"]') as HTMLElement).click();
    http.expectOne({ method: 'GET', url: `${BASE}/entries/7` }).flush({ data: detail(7, 'validated') });
    await settle();

    expect(root.querySelector('[data-testid="entry-validate"]')).toBeNull();
    expect(root.querySelector('[data-testid="entry-reverse"]')).not.toBeNull();
  });

  it('filters the entries by status', async () => {
    await flushAll();

    fixture.debugElement.query((el) => el.name === 'vex-accounting-entries').componentInstance.setFilter({ status: 'draft' });
    const request = http.expectOne((req) => req.url === `${BASE}/entries`);
    expect(request.request.params.get('status')).toBe('draft');
    request.flush({ data: entries() });
    await fixture.whenStable();
  });

  afterEach(() => TestBed.inject(MatDialog).closeAll());

  const overlay = (testid: string): HTMLInputElement => document.querySelector(`[data-testid="${testid}"]`) as HTMLInputElement;
  const type = (testid: string, value: string): void => {
    const input = overlay(testid);
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  const openTab = async (id: string): Promise<void> => {
    fixture.componentInstance.tabs.selectId(id);
    await settle();
  };
  const emptyPage = { data: { items: [], meta: { page: 1, last_page: 1, total: 0, per_page: 25 } } };

  it('keeps the active tab in the URL, with the stable keys', async () => {
    await flushAll();
    const router = TestBed.inject(Router);

    expect(fixture.componentInstance.tabs.active()).toBe('entries');
    await openTab('accounts');
    expect(router.url).toContain('tab=accounts');
    http.expectOne((req) => req.url === `${BASE}/accounts`).flush({ data: { items: [] } });
    await settle();
    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="accounts-table"]')).not.toBeNull();
    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="entries-table"]')).toBeNull();
  });

  it('opens the tab asked by ?tab=', async () => {
    await TestBed.inject(Router).navigate([], { queryParams: { tab: 'exports' } });
    http.expectOne({ method: 'GET', url: `${BASE}/meta` }).flush({ data: meta() });
    await settle();
    const root: HTMLElement = fixture.nativeElement;

    expect(fixture.componentInstance.tabs.active()).toBe('exports');
    expect(root.querySelector('[data-testid="export-download"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="export-csv-separator"]')?.textContent).toContain(';');
    expect(root.querySelector('[data-testid="export-csv-settings"]')?.getAttribute('href')).toContain('tab=rules');
    expect(root.querySelector('[data-testid="export-format-csv"]')).not.toBeNull();
    http.expectNone((req) => req.url === `${BASE}/entries`);
  });

  it('explains where entries come from when there are none, with links to the rules and the payments', async () => {
    http.expectOne({ method: 'GET', url: `${BASE}/meta` }).flush({ data: meta() });
    await settle();
    http.expectOne((req) => req.url === `${BASE}/entries`).flush(emptyPage);
    await settle();
    const root: HTMLElement = fixture.nativeElement;

    expect(root.querySelector('[data-testid="entries-empty"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="entries-empty-rules"]')?.getAttribute('href')).toContain('tab=rules');
    expect(root.querySelector('[data-testid="entries-empty-payments"]')?.getAttribute('href')).toBe('/index/studio/payments');
  });

  it('offers a reset instead of the links when a filter hides every entry', async () => {
    await flushAll();
    fixture.debugElement.query((el) => el.name === 'vex-accounting-entries').componentInstance.setFilter({ status: 'draft' });
    http.expectOne((req) => req.url === `${BASE}/entries`).flush(emptyPage);
    await settle();
    const root: HTMLElement = fixture.nativeElement;

    expect(root.querySelector('[data-testid="entries-empty-reset"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="entries-empty-rules"]')).toBeNull();
  });

  it('adds an account in a dialog, then reloads the list', async () => {
    await flushAll();
    await openTab('accounts');
    http.expectOne((req) => req.url === `${BASE}/accounts`).flush({ data: { items: [] } });
    await settle();
    const root: HTMLElement = fixture.nativeElement;
    expect(root.querySelector('[data-testid="account-new-number"]')).toBeNull();

    (root.querySelector('[data-testid="account-new"]') as HTMLElement).click();
    await settle();
    expect(overlay('account-add').disabled).toBeTrue();
    type('account-new-number', '5511');
    type('account-new-label', 'Wave');
    await settle();
    expect(overlay('account-add').disabled).toBeFalse();

    overlay('account-add').click();
    const post = http.expectOne({ method: 'POST', url: `${BASE}/accounts` });
    expect(post.request.body).toEqual({ number: '5511', label: 'Wave', label_en: null, label_pt: null });
    post.flush({ data: { id: 1, number: '5511', label: 'Wave', label_en: null, label_pt: null, class: 5, type: 'general', active: true } });
    await settle();
    http.expectOne((req) => req.url === `${BASE}/accounts`).flush({ data: { items: [] } });
    await settle();
    expect(document.querySelector('[data-testid="account-dialog-title"]')).toBeNull();
  });

  it('edits a journal in a dialog, the code stays read-only', async () => {
    await flushAll();
    await openTab('journals');
    const root: HTMLElement = fixture.nativeElement;
    expect(root.querySelector('[data-testid="journal-new-code"]')).toBeNull();

    (root.querySelector('[data-testid="journal-edit-VT"]') as HTMLElement).click();
    await settle();
    expect(overlay('journal-new-code').readOnly).toBeTrue();
    expect(overlay('journal-new-label').value).toBe('Journal des ventes');
    type('journal-new-label', 'Ventes');
    await settle();
    overlay('journal-add').click();
    const put = http.expectOne({ method: 'PUT', url: `${BASE}/journals/1` });
    expect(put.request.body).toEqual({ label: 'Ventes', type: 'sales', active: true });
    put.flush({ data: { id: 1, code: 'VT', label: 'Ventes', type: 'sales', active: true } });
    await settle();
    http.expectOne({ method: 'GET', url: `${BASE}/meta` }).flush({ data: meta() });
    await settle();
  });
});
