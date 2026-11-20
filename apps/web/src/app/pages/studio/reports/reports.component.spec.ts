import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, importProvidersFrom, input } from '@angular/core';
import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { ApexOptions, VexChartComponent } from '@vex/components/vex-chart/vex-chart.component';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { REPORTS_REFRESH_MS, ReportsComponent } from './reports.component';
import {
  CHART_ACCENT,
  ReportsData,
  ReportsService,
  TrafficPoint,
  cacheTone,
  errorTone,
  formatCount,
  formatMs,
  formatPercent,
  formatRatio,
  lineChartOptions,
  toPoints
} from './reports.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

/** The real chart draws with ApexCharts: the page only has to hand it its options and series. */
@Component({ selector: 'vex-chart', template: '', standalone: true })
class StubChartComponent {
  readonly options = input<ApexOptions>({});
  readonly series = input<unknown[]>([]);
}

const point = (minute: number, overrides: Partial<TrafficPoint> = {}): TrafficPoint => ({
  t: `2026-11-19T10:${String(minute).padStart(2, '0')}:00Z`,
  requests: 10 * minute,
  errors_4xx: 1,
  errors_5xx: minute === 2 ? 3 : 0,
  p50_ms: 18.3,
  p95_ms: minute === 1 ? null : 750,
  avg_ms: 40,
  ...overrides
});

const report = (overrides: Partial<ReportsData> = {}): ReportsData => ({
  period: '24h',
  generated_at: '2026-11-19T10:05:00Z',
  traffic: {
    available: true,
    reason: null,
    enabled: true,
    granularity: 'hour',
    since: '2026-11-18T11:00:00Z',
    totals: {
      requests: 12500,
      requests_per_minute: 8.68,
      status: { '2xx': 11000, '3xx': 0, '4xx': 1250, '5xx': 250 },
      error_rate_4xx: 10,
      error_rate_5xx: 2,
      avg_ms: 40,
      p50_ms: 18.3,
      p95_ms: 750
    },
    series: [point(0), point(1), point(2)],
    top: {
      by_count: [
        { route: 'documents.index', requests: 9000, errors_4xx: 10, errors_5xx: 0, avg_ms: 12, p95_ms: 80 },
        { route: 'api/studio/{any}', requests: 100, errors_4xx: 0, errors_5xx: 2, avg_ms: 900, p95_ms: 1800 }
      ],
      by_p95: [{ route: 'api/studio/{any}', requests: 100, errors_4xx: 0, errors_5xx: 2, avg_ms: 900, p95_ms: 1800 }],
      errors_5xx: []
    }
  },
  database: {
    overview: {
      available: true,
      reason: null,
      size_bytes: 52428800,
      connections: 12,
      max_connections: 100,
      connections_percent: 12,
      cache_hit_ratio: 0.9975,
      transactions_committed: 123456,
      transactions_rolled_back: 12,
      deadlocks: 0,
      temp_bytes: 2048,
      temp_files: 1,
      stats_reset: null
    },
    tables: {
      available: true,
      reason: null,
      items: [{ schema: 'public', table: 'documents', total_bytes: 1048576, table_bytes: 524288, index_bytes: 262144, toast_bytes: 262144, row_estimate: 4200 }]
    },
    statements: {
      available: false,
      reason: 'extension_missing',
      hint: 'create extension pg_stat_statements;',
      items: []
    }
  },
  jobs: {
    failed: { available: true, reason: null, total: 3, queues: [{ queue: 'mail', failed: 3 }] },
    pending: { available: true, reason: null, driver: 'redis', total: 7, queues: [{ queue: 'default', pending: 7, reserved: null }] },
    realtime: { available: true, reason: null, pending: 2, failed: 1, published: 40, oldest_pending_at: null, max_attempts: 5 },
    storage: { available: true, reason: null, items: [{ bucket: 'avatars', objects: 12, bytes: 2097152 }] }
  },
  ...overrides
});

describe('ReportsService', () => {
  const setup = (): { http: HttpTestingController; service: ReportsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(ReportsService) };
  };

  it('asks for the period and unwraps the data', async () => {
    const { http, service } = setup();

    const pending = service.load('7d');
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/reports');
    expect(request.request.method).toBe('GET');
    expect(request.request.params.get('period')).toBe('7d');
    request.flush({ data: report({ period: '7d' }) });

    expect((await pending).data?.period).toBe('7d');
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    const { http, service } = setup();

    const pending = service.load('1h');
    http.expectOne((req) => req.url.endsWith('/studio/reports')).flush({ message: 'No.' }, { status: 403, statusText: 'Forbidden' });

    expect((await pending).error?.code).toBe('forbidden');
  });
});

describe('report helpers', () => {
  it('turns the series into timestamped points, with gaps', () => {
    expect(toPoints([point(0), point(1)], (p) => p.p95_ms)).toEqual([
      { x: Date.parse('2026-11-19T10:00:00Z'), y: 750 },
      { x: Date.parse('2026-11-19T10:01:00Z'), y: null }
    ]);
  });

  it('formats durations, percentages and counts', () => {
    expect(formatMs(null)).toBe('—');
    expect(formatMs(18.34)).toBe('18.3 ms');
    expect(formatMs(250)).toBe('250 ms');
    expect(formatMs(1800)).toBe('1.80 s');
    expect(formatPercent(2, 2)).toBe('2.00 %');
    expect(formatPercent(null)).toBe('—');
    expect(formatRatio(0.9975)).toBe('99.75 %');
    expect(formatRatio(null)).toBe('—');
    expect(formatCount(950)).toBe('950');
    expect(formatCount(12500)).toBe('12.5 k');
    expect(formatCount(2_500_000)).toBe('2.5 M');
    expect(formatCount(undefined)).toBe('—');
  });

  it('tones the error rates and the cache', () => {
    expect(errorTone(0, 0.5, 2)).toBe('sp-pill--ok');
    expect(errorTone(1, 0.5, 2)).toBe('sp-pill--warn');
    expect(errorTone(5, 0.5, 2)).toBe('sp-pill--danger');
    expect(errorTone(null, 0.5, 2)).toBe('');
    expect(cacheTone(0.999)).toBe('sp-pill--ok');
    expect(cacheTone(0.95)).toBe('sp-pill--warn');
    expect(cacheTone(0.5)).toBe('sp-pill--danger');
  });

  it('draws thin lines with one accent, one value axis and a tooltip, in both schemes', () => {
    const light = lineChartOptions({ dark: false, unit: 'minute', colors: [CHART_ACCENT], format: (value) => `${value}!` });
    const dark = lineChartOptions({ dark: true, unit: 'hour', colors: [CHART_ACCENT, '#9CA3AF'], format: (value) => `${value}` });

    expect(light.colors).toEqual([CHART_ACCENT]);
    expect(light.stroke?.width).toBeLessThanOrEqual(2);
    expect(Array.isArray(light.yaxis)).toBeFalse();
    expect(light.tooltip?.x?.format).toBe('HH:mm');
    expect(light.legend?.show).toBeFalse();
    expect(light.theme?.mode).toBe('light');
    expect(dark.theme?.mode).toBe('dark');
    expect(dark.tooltip?.theme).toBe('dark');
    expect(dark.tooltip?.x?.format).toBe('dd MMM HH:mm');
    expect(dark.legend?.show).toBeTrue();
    expect(dark.grid?.borderColor).not.toBe(light.grid?.borderColor);
  });
});

describe('ReportsComponent', () => {
  let fixture: ComponentFixture<ReportsComponent>;
  let component: ReportsComponent;
  let api: jasmine.SpyObj<ReportsService>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => Array.from(fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`));

  const create = (): void => {
    fixture = TestBed.createComponent(ReportsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  const hide = (hidden: boolean): void => {
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<ReportsService>('ReportsService', ['load']);
    api.load.and.resolveTo({ data: report(), error: null });

    await TestBed.configureTestingModule({
      imports: [ReportsComponent],
      providers: [
        ...providePageToolbarTesting(),importProvidersFrom(TranslateModule.forRoot()), provideNoopAnimations(), { provide: ReportsService, useValue: api }]
    })
      .overrideComponent(ReportsComponent, { remove: { imports: [VexChartComponent] }, add: { imports: [StubChartComponent] } })
      .compileComponents();
  });

  afterEach(() => {
    delete (document as unknown as Record<string, unknown>)['hidden'];
  });

  it('loads the last 24 hours and shows the tiles of the traffic', fakeAsync(() => {
    create();

    expect(api.load).toHaveBeenCalledOnceWith('24h');
    expect(element('traffic-requests')?.textContent).toContain('12.5 k');
    expect(element('traffic-per-minute')?.textContent).toContain('8.68');
    expect(element('traffic-rate-4xx')?.textContent).toContain('10.00 %');
    expect(element('traffic-rate-5xx')?.classList).toContain('sp-pill--danger');
    expect(element('traffic-p50')?.textContent).toContain('18.3 ms');
    expect(element('traffic-p95')?.textContent).toContain('750 ms');
    expect(element('reports-period-24h')?.getAttribute('aria-pressed')).toBe('true');
  }));

  it('hands the three charts their series: requests, errors and latency, never two axes', fakeAsync(() => {
    create();

    const charts = fixture.nativeElement.querySelectorAll('vex-chart');
    expect(charts.length).toBe(3);
    expect(component.requestsSeries().length).toBe(1);
    expect(component.errorsSeries().length).toBe(2);
    expect(component.latencySeries().length).toBe(2);
    expect((component.requestsSeries()[0].data as unknown[]).length).toBe(3);
    expect(Array.isArray(component.latencyOptions().yaxis)).toBeFalse();
    expect(component.requestsOptions().theme?.mode).toBe('light');
  }));

  it('draws the charts for the dark scheme when the body is dark', fakeAsync(() => {
    document.body.classList.add('dark');
    try {
      create();
      expect(component.dark()).toBeTrue();
      expect(component.requestsOptions().theme?.mode).toBe('dark');
    } finally {
      document.body.classList.remove('dark');
      fixture.destroy();
    }
  }));

  it('lists the busiest, slowest and failing routes', fakeAsync(() => {
    create();

    expect(element('reports-top-count')?.textContent).toContain('documents.index');
    expect(element('reports-top-p95')?.textContent).toContain('1.80 s');
    expect(element('reports-top-5xx')?.textContent).toContain('studio_reports.traffic.no_routes');
    expect(all('reports-route-row').length).toBe(3);
  }));

  it('shows the database: tiles, biggest tables and the missing pg_stat_statements', fakeAsync(() => {
    create();

    expect(element('db-size')?.textContent).toContain('50 MB');
    expect(element('db-connections')?.textContent).toContain('12 / 100');
    expect(element('db-cache')?.textContent).toContain('99.75 %');
    expect(element('db-deadlocks')?.textContent).toContain('0');
    expect(all('reports-table-row').length).toBe(1);
    expect(element('reports-table-row')?.textContent).toContain('public.documents');
    expect(element('reports-statements-unavailable')?.textContent).toContain('studio_reports.reasons.extension_missing');
    expect(element('reports-statements-unavailable')?.textContent).toContain('create extension pg_stat_statements;');
  }));

  it('lists the slowest statements when pg_stat_statements is there', fakeAsync(() => {
    const base = report();
    api.load.and.resolveTo({
      data: {
        ...base,
        database: {
          ...base.database,
          statements: { available: true, reason: null, hint: null, items: [{ queryid: '1', calls: 40, mean_ms: 120.5, total_ms: 4820, query: 'select * from documents' }] }
        }
      },
      error: null
    });
    create();

    expect(all('reports-statement-row').length).toBe(1);
    expect(element('reports-statement-row')?.textContent).toContain('select * from documents');
    expect(element('reports-statements-unavailable')).toBeNull();
  }));

  it('shows the jobs, the realtime outbox and the buckets', fakeAsync(() => {
    create();

    expect(element('jobs-failed')?.textContent).toContain('3');
    expect(element('jobs-pending')?.textContent).toContain('7');
    expect(element('outbox-pending')?.textContent).toContain('2');
    expect(element('outbox-failed')?.textContent).toContain('1');
    expect(element('outbox-published')?.textContent).toContain('40');
    expect(element('reports-pending-queues')?.textContent).toContain('default');
    expect(element('reports-failed-queues')?.textContent).toContain('mail');
    expect(element('reports-buckets')?.textContent).toContain('2.0 MB');
  }));

  it('says when a block cannot be read, and when the recording is off', fakeAsync(() => {
    const base = report();
    api.load.and.resolveTo({
      data: {
        ...base,
        traffic: { available: true, reason: null, enabled: false },
        database: { ...base.database, overview: { available: false, reason: 'timeout' } },
        jobs: { ...base.jobs, realtime: { available: false, reason: 'unsupported' } }
      },
      error: null
    });
    create();

    expect(element('reports-traffic-disabled')).not.toBeNull();
    expect(element('reports-database-unavailable')?.textContent).toContain('studio_reports.reasons.timeout');
    expect(element('reports-realtime-unavailable')?.textContent).toContain('studio_reports.reasons.unsupported');
    expect(element('outbox-pending')?.textContent).toContain('—');
  }));

  it('says there is no traffic yet instead of drawing empty charts', fakeAsync(() => {
    const base = report();
    api.load.and.resolveTo({
      data: { ...base, traffic: { ...base.traffic, totals: { ...base.traffic.totals!, requests: 0 } } },
      error: null
    });
    create();

    expect(element('reports-traffic-empty')).not.toBeNull();
    expect(fixture.nativeElement.querySelectorAll('vex-chart').length).toBe(0);
  }));

  it('asks again when the period changes, once per change', fakeAsync(() => {
    create();

    element('reports-period-1h')?.click();
    flushMicrotasks();
    expect(api.load).toHaveBeenCalledWith('1h');
    fixture.detectChanges();
    expect(element('reports-period-1h')?.getAttribute('aria-pressed')).toBe('true');

    component.setPeriod('1h');
    component.setPeriod('7d');
    flushMicrotasks();
    expect(api.load.calls.allArgs().map((args) => args[0])).toEqual(['24h', '1h', '7d']);
  }));

  it('keeps the last report under an alert when a reload fails', fakeAsync(() => {
    create();
    api.load.and.resolveTo({ data: null, error: new OpsError('Down.', 500, 'http_error') });

    void component.load();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('reports-error')?.textContent).toContain('Down.');
    expect(element('traffic-requests')).not.toBeNull();
  }));

  it('does not reload by itself until the toggle is switched on', fakeAsync(() => {
    create();

    tick(REPORTS_REFRESH_MS * 3);
    expect(api.load).toHaveBeenCalledTimes(1);
    expect(component.autoRefresh()).toBeFalse();
  }));

  it('reloads every 30 seconds once the toggle is on, and stops when it is switched off', fakeAsync(() => {
    create();

    component.setAutoRefresh(true);
    tick(REPORTS_REFRESH_MS);
    expect(api.load).toHaveBeenCalledTimes(2);
    tick(REPORTS_REFRESH_MS);
    expect(api.load).toHaveBeenCalledTimes(3);

    component.setAutoRefresh(false);
    tick(REPORTS_REFRESH_MS * 3);
    expect(api.load).toHaveBeenCalledTimes(3);
  }));

  it('does not reload while the tab is hidden, and reloads when it is shown again', fakeAsync(() => {
    create();
    component.setAutoRefresh(true);
    hide(true);

    tick(REPORTS_REFRESH_MS * 3);
    expect(api.load).toHaveBeenCalledTimes(1);

    hide(false);
    document.dispatchEvent(new Event('visibilitychange'));
    flushMicrotasks();
    expect(api.load).toHaveBeenCalledTimes(2);

    discardPeriodicTasks();
  }));

  it('does not return to the tab with a reload when the toggle is off', fakeAsync(() => {
    create();

    document.dispatchEvent(new Event('visibilitychange'));
    flushMicrotasks();

    expect(api.load).toHaveBeenCalledTimes(1);
  }));

  it('does not start a reload while one is running', fakeAsync(() => {
    api.load.and.returnValue(new Promise(() => undefined));
    create();
    component.setAutoRefresh(true);

    tick(REPORTS_REFRESH_MS * 2);
    expect(api.load).toHaveBeenCalledTimes(1);

    discardPeriodicTasks();
  }));

  it('clears its timer and its listeners when the page is left', fakeAsync(() => {
    create();
    component.setAutoRefresh(true);

    fixture.destroy();
    tick(REPORTS_REFRESH_MS * 3);
    document.dispatchEvent(new Event('visibilitychange'));
    flushMicrotasks();

    expect(api.load).toHaveBeenCalledTimes(1);
  }));
});
