import { Clipboard } from '@angular/cdk/clipboard';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { AdvisorComponent } from './advisor.component';
import {
  AdvisorFinding,
  AdvisorReport,
  AdvisorService,
  detailKey,
  filterFindings,
  findingKey,
  severityTone
} from './advisor.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const finding = (overrides: Partial<AdvisorFinding> = {}): AdvisorFinding => ({
  rule: 'rls_disabled',
  category: 'security',
  severity: 'critical',
  object: 'public.orders',
  params: { schema: 'public', table: 'orders', exposed: true },
  fix: 'alter table "public"."orders" enable row level security;',
  dismissed: false,
  ...overrides
});

const report = (overrides: Partial<AdvisorReport> = {}): AdvisorReport => ({
  checked_at: '2026-11-19T10:00:00Z',
  cached: false,
  rules: [
    { id: 'rls_disabled', category: 'security', available: true, reason: null, hint: null, count: 1 },
    { id: 'slow_statements', category: 'performance', available: false, reason: 'extension_missing', hint: 'Enable pg_stat_statements.', count: 0 }
  ],
  findings: [
    finding(),
    finding({
      rule: 'fk_without_index',
      category: 'performance',
      severity: 'warning',
      object: 'public.items#items_order_id_fkey',
      params: { table: 'items', columns: 'order_id', constraint: 'items_order_id_fkey' },
      fix: 'create index concurrently if not exists "items_order_id_idx" on "public"."items" (order_id);'
    }),
    finding({ rule: 'unused_index', category: 'performance', severity: 'info', object: 'public.old_idx', params: { index: 'old_idx', table: 'items' }, fix: null }),
    finding({ rule: 'rls_no_policy', severity: 'warning', object: 'public.locked', params: { table: 'locked' }, dismissed: true })
  ],
  summary: { critical: 1, warning: 1, info: 1, dismissed: 1 },
  ...overrides
});

describe('AdvisorService', () => {
  const setup = (): { http: HttpTestingController; service: AdvisorService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(AdvisorService) };
  };

  it('reads the report, and asks to analyse again with refresh=1', async () => {
    const { http, service } = setup();

    const first = service.report();
    http.expectOne((req) => req.url === 'http://api.test/api/studio/advisor' && !req.params.has('refresh')).flush({ data: report() });
    expect((await first).data).toEqual(report());

    const again = service.report(true);
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/advisor');
    expect(request.request.params.get('refresh')).toBe('1');
    request.flush({ data: report() });
    await again;
    http.verify();
  });

  it('hides and shows a finding again with the rule and the object', async () => {
    const { http, service } = setup();

    const hiding = service.dismiss('rls_disabled', 'public.orders');
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/advisor/dismissals' });
    expect(post.request.body).toEqual({ rule: 'rls_disabled', object: 'public.orders' });
    post.flush({ data: {} }, { status: 201, statusText: 'Created' });
    expect((await hiding).data).toBeTrue();

    const showing = service.restore('rls_disabled', 'public.orders');
    const del = http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/advisor/dismissals' });
    expect(del.request.body).toEqual({ rule: 'rls_disabled', object: 'public.orders' });
    del.flush({ data: {} });
    expect((await showing).data).toBeTrue();
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    const { http, service } = setup();

    const pending = service.dismiss('nope', 'x');
    http.expectOne((req) => req.url.endsWith('/dismissals')).flush({ message: 'Unknown rule.' }, { status: 422, statusText: 'Unprocessable' });

    const { data, error } = await pending;
    expect(data).toBeNull();
    expect(error?.status).toBe(422);
  });
});

describe('advisor helpers', () => {
  it('filters by view, category and severity', () => {
    const findings = report().findings;

    expect(filterFindings(findings, { view: 'open', category: 'all', severity: 'all' }).length).toBe(3);
    expect(filterFindings(findings, { view: 'dismissed', category: 'all', severity: 'all' }).map((f) => f.rule)).toEqual(['rls_no_policy']);
    expect(filterFindings(findings, { view: 'open', category: 'performance', severity: 'all' }).length).toBe(2);
    expect(filterFindings(findings, { view: 'open', category: 'performance', severity: 'info' }).map((f) => f.rule)).toEqual(['unused_index']);
    expect(filterFindings(findings, { view: 'open', category: 'security', severity: 'info' })).toEqual([]);
  });

  it('picks the text of a finding by rule and kind', () => {
    expect(detailKey(finding())).toBe('studio_advisor.rules.rls_disabled.detail');
    expect(detailKey(finding({ rule: 'dead_tuples', params: { kind: 'never' } }))).toBe('studio_advisor.rules.dead_tuples.detail_never');
    expect(findingKey(finding())).not.toBe(findingKey(finding({ object: 'public.other' })));
    expect(severityTone('critical')).toBe('sp-pill--danger');
    expect(severityTone('warning')).toBe('sp-pill--warn');
    expect(severityTone('info')).toBe('sp-pill--info');
  });
});

describe('AdvisorComponent', () => {
  let fixture: ComponentFixture<AdvisorComponent>;
  let component: AdvisorComponent;
  let api: jasmine.SpyObj<AdvisorService>;
  let clipboard: jasmine.SpyObj<Clipboard>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => Array.from(fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`));
  const rules = (): (string | null)[] => all('advisor-finding').map((card) => card.getAttribute('data-rule'));

  const create = (): void => {
    fixture = TestBed.createComponent(AdvisorComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<AdvisorService>('AdvisorService', ['report', 'dismiss', 'restore']);
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.report.and.resolveTo({ data: report(), error: null });
    api.dismiss.and.resolveTo({ data: true, error: null });
    api.restore.and.resolveTo({ data: true, error: null });
    clipboard.copy.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [AdvisorComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: AdvisorService, useValue: api },
        { provide: Clipboard, useValue: clipboard },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('lists the open findings with their counts and their fix as text', fakeAsync(() => {
    create();

    expect(rules()).toEqual(['rls_disabled', 'fk_without_index', 'unused_index']);
    expect(element('advisor-count-critical')?.textContent).toContain('1');
    expect(element('advisor-view-dismissed')?.textContent).toContain('(1)');
    expect(all('advisor-fix')[0].textContent).toContain('enable row level security');
    // A finding without fix shows no block, only the others do.
    expect(all('advisor-fix').length).toBe(2);
    expect(all('advisor-object')[1].textContent).toContain('items_order_id_fkey');
    expect(api.report).toHaveBeenCalledOnceWith(false);
  }));

  it('lists the rules that could not run with their reason and hint', fakeAsync(() => {
    create();

    const unavailable = element('advisor-unavailable-slow_statements');
    expect(unavailable?.textContent).toContain('studio_advisor.unavailable.reasons.extension_missing');
    expect(unavailable?.textContent).toContain('Enable pg_stat_statements.');
    expect(element('advisor-unavailable-rls_disabled')).toBeNull();
  }));

  it('analyses again, past the cache, when the button is pressed', fakeAsync(() => {
    create();

    element('advisor-rerun')?.click();
    flushMicrotasks();

    expect(api.report).toHaveBeenCalledTimes(2);
    expect(api.report.calls.mostRecent().args).toEqual([true]);
  }));

  it('narrows the list by category and severity', fakeAsync(() => {
    create();

    element('advisor-category-performance')?.click();
    fixture.detectChanges();
    expect(rules()).toEqual(['fk_without_index', 'unused_index']);

    element('advisor-severity-info')?.click();
    fixture.detectChanges();
    expect(rules()).toEqual(['unused_index']);

    element('advisor-category-security')?.click();
    fixture.detectChanges();
    expect(rules()).toEqual([]);
    expect(element('advisor-empty')).not.toBeNull();
  }));

  it('hides a finding, shows it under "hidden", and shows it again', fakeAsync(() => {
    create();

    all('advisor-toggle')[0].click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.dismiss).toHaveBeenCalledOnceWith('rls_disabled', 'public.orders');
    expect(rules()).toEqual(['fk_without_index', 'unused_index']);
    expect(element('advisor-count-critical')?.textContent).toContain('0');
    expect(element('advisor-view-dismissed')?.textContent).toContain('(2)');

    element('advisor-view-dismissed')?.click();
    fixture.detectChanges();
    expect(rules()).toEqual(['rls_disabled', 'rls_no_policy']);

    all('advisor-toggle')[0].click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.restore).toHaveBeenCalledOnceWith('rls_disabled', 'public.orders');
    expect(rules()).toEqual(['rls_no_policy']);
    element('advisor-view-open')?.click();
    fixture.detectChanges();
    expect(rules()).toEqual(['rls_disabled', 'fk_without_index', 'unused_index']);
    expect(element('advisor-count-critical')?.textContent).toContain('1');
  }));

  it('keeps the finding where it was when the API refuses', fakeAsync(() => {
    api.dismiss.and.resolveTo({ data: null, error: new OpsError('Unknown rule.', 422, 'validation_failed') });
    create();

    all('advisor-toggle')[0].click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(rules()).toEqual(['rls_disabled', 'fk_without_index', 'unused_index']);
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('Unknown rule.');
  }));

  it('copies the fix and never runs it', fakeAsync(() => {
    create();

    all('advisor-copy')[1].click();
    fixture.detectChanges();

    expect(clipboard.copy).toHaveBeenCalledOnceWith(report().findings[1].fix as string);
    expect(all('advisor-copy')[1].textContent).toContain('studio_advisor.copied');
    // The only calls to the API are the report: nothing posts SQL.
    expect(api.report).toHaveBeenCalledTimes(1);
    expect(api.dismiss).not.toHaveBeenCalled();
  }));

  it('shows an alert and the last report when a reload fails', fakeAsync(() => {
    create();
    api.report.and.resolveTo({ data: null, error: new OpsError('Down.', 500, 'http_error') });

    component.rerun();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('advisor-error')?.textContent).toContain('Down.');
    expect(rules().length).toBe(3);
  }));
});
