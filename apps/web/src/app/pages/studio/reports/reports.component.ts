import { DOCUMENT, DatePipe, NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { VexChartComponent } from '@vex/components/vex-chart/vex-chart.component';
import { formatBytes } from '../storage/file-size.pipe';
import { OpsError } from '../ops/ops-http';
import {
  CHART_ACCENT,
  CHART_NEUTRAL,
  REPORT_PERIODS,
  ReportPeriod,
  ReportsData,
  ReportsService,
  cacheTone,
  errorTone,
  formatCount,
  formatMs,
  formatPercent,
  formatRatio,
  lineChartOptions,
  toPoints
} from './reports.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** The report reloads itself this often while the toggle is on and the tab visible. */
export const REPORTS_REFRESH_MS = 30_000;

/**
 * Studio › Reports: the health of the installation, with a period (1 h,
 * 24 h, 7 days): the traffic of the API (requests, errors, latency, the
 * busiest, the slowest and the failing routes), the database (size, tables,
 * connections, cache, transactions, statements) and the jobs, the realtime
 * outbox and the storage buckets. Each block says when it could not be read.
 *
 * "Refresh every 30 s" is off until asked for; its timer lives only as long as
 * the toggle is on and the page is open, and nothing is requested while the
 * browser tab is hidden (a return to the tab reloads at once).
 */
@Component({
  selector: 'vex-studio-reports',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,DatePipe, NgTemplateOutlet, MatButtonModule, MatProgressBarModule, MatSlideToggleModule, TranslateModule, VexChartComponent],
  templateUrl: './reports.component.html',
  styles: `
    .rp-bar {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;
      padding: 0 24px;
    }

    .rp-section {
      display: flex;
      flex-direction: column;
      gap: 12px;
      padding: 0 24px;
    }

    .rp-section__title {
      font-size: 14px;
      font-weight: 600;
      margin: 0;
    }

    .rp-tiles {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    @media (min-width: 720px) {
      .rp-tiles {
        grid-template-columns: repeat(4, minmax(0, 1fr));
      }
    }

    @media (min-width: 1200px) {
      .rp-tiles {
        grid-template-columns: repeat(6, minmax(0, 1fr));
      }
    }

    .rp-stat {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      display: flex;
      flex-direction: column;
      gap: 4px;
      min-width: 0;
      padding: 10px 14px;
    }

    .rp-stat__value {
      font-size: 18px;
      font-weight: 600;
    }

    .rp-charts,
    .rp-tables {
      display: grid;
      gap: 12px;
      grid-template-columns: minmax(0, 1fr);
    }

    @media (min-width: 1200px) {
      .rp-charts {
        grid-template-columns: repeat(3, minmax(0, 1fr));
      }

      .rp-tables--two {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }

      .rp-tables--three {
        grid-template-columns: repeat(3, minmax(0, 1fr));
      }
    }

    .rp-card {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      min-width: 0;
      padding: 12px 14px;
    }

    .rp-card__title {
      font-size: 13px;
      font-weight: 600;
      margin: 0 0 8px;
    }

    .rp-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      overflow-wrap: anywhere;
    }

    .rp-num {
      text-align: right;
      white-space: nowrap;
    }

    .rp-sql {
      display: block;
      max-width: 520px;
      overflow-wrap: anywhere;
      white-space: normal;
    }
  `
})
export class ReportsComponent implements OnInit {
  private readonly api = inject(ReportsService);
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly periods = REPORT_PERIODS;
  protected readonly formatBytes = formatBytes;
  protected readonly formatMs = formatMs;
  protected readonly formatPercent = formatPercent;
  protected readonly formatRatio = formatRatio;
  protected readonly formatCount = formatCount;
  protected readonly errorTone = errorTone;
  protected readonly cacheTone = cacheTone;

  readonly report = signal<ReportsData | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly period = signal<ReportPeriod>('24h');
  readonly autoRefresh = signal(false);
  /** Follows the `dark` class of the body, so the charts are drawn for the scheme in use. */
  readonly dark = signal(false);

  private timer: ReturnType<typeof setInterval> | null = null;

  readonly traffic = computed(() => this.report()?.traffic ?? null);
  readonly unit = computed(() => this.traffic()?.granularity ?? 'hour');

  readonly requestsSeries = computed<ApexAxisChartSeries>(() => [
    { name: this.translate.instant('studio_reports.series.requests'), data: toPoints(this.traffic()?.series ?? [], (point) => point.requests) as never }
  ]);
  readonly errorsSeries = computed<ApexAxisChartSeries>(() => [
    { name: this.translate.instant('studio_reports.series.errors_5xx'), data: toPoints(this.traffic()?.series ?? [], (point) => point.errors_5xx) as never },
    { name: this.translate.instant('studio_reports.series.errors_4xx'), data: toPoints(this.traffic()?.series ?? [], (point) => point.errors_4xx) as never }
  ]);
  readonly latencySeries = computed<ApexAxisChartSeries>(() => [
    { name: this.translate.instant('studio_reports.series.p95'), data: toPoints(this.traffic()?.series ?? [], (point) => point.p95_ms) as never },
    { name: this.translate.instant('studio_reports.series.p50'), data: toPoints(this.traffic()?.series ?? [], (point) => point.p50_ms) as never }
  ]);

  readonly requestsOptions = computed(() =>
    lineChartOptions({ dark: this.dark(), unit: this.unit(), colors: [CHART_ACCENT], format: (value) => formatCount(value) })
  );
  readonly errorsOptions = computed(() =>
    lineChartOptions({ dark: this.dark(), unit: this.unit(), colors: [CHART_ACCENT, CHART_NEUTRAL], format: (value) => formatCount(value) })
  );
  readonly latencyOptions = computed(() =>
    lineChartOptions({ dark: this.dark(), unit: this.unit(), colors: [CHART_ACCENT, CHART_NEUTRAL], format: (value) => formatMs(value) })
  );

  ngOnInit(): void {
    this.readScheme();
    const observer = new MutationObserver(() => this.readScheme());
    observer.observe(this.document.body, { attributes: true, attributeFilter: ['class'] });

    const onVisible = (): void => {
      if (this.autoRefresh() && !this.document.hidden && !this.loading()) {
        void this.load();
      }
    };
    this.document.addEventListener('visibilitychange', onVisible);
    this.destroyRef.onDestroy(() => {
      observer.disconnect();
      this.stopTimer();
      this.document.removeEventListener('visibilitychange', onVisible);
    });

    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.load(this.period());
    this.error.set(error);
    // On failure the last report stays on screen, under the alert.
    if (data) {
      this.report.set(data);
    }
    this.loading.set(false);
  }

  setPeriod(period: ReportPeriod): void {
    if (this.period() !== period) {
      this.period.set(period);
      void this.load();
    }
  }

  setAutoRefresh(on: boolean): void {
    this.autoRefresh.set(on);
    this.stopTimer();
    if (on) {
      this.timer = setInterval(() => {
        // Nothing is asked of a hidden tab, nor while a reload is still running.
        if (!this.document.hidden && !this.loading()) {
          void this.load();
        }
      }, REPORTS_REFRESH_MS);
    }
  }

  private stopTimer(): void {
    if (this.timer !== null) {
      clearInterval(this.timer);
      this.timer = null;
    }
  }

  private readScheme(): void {
    this.dark.set(this.document.body.classList.contains('dark'));
  }
}
