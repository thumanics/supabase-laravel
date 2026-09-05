import { CommonModule } from '@angular/common';
import { Component, OnInit } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSelectModule } from '@angular/material/select';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import {
  ApexOptions,
  VexChartComponent
} from '@vex/components/vex-chart/vex-chart.component';

import { AssetsApiService } from '../../assets-api.service';
import {
  GRANULARITIES,
  METRICS,
  SERIES_COLORS,
  achievementClass,
  alertSeverityLabel,
  assetStatusLabel,
  metricLabel,
  severityChipClass
} from '../../assets.constants';
import { PerformanceAssetRow, PortfolioPerformance } from '../../assets.models';
import {
  daysSince,
  defaultPerformanceRange,
  formatAmount,
  formatDay,
  formatNumber,
  toYmd
} from '../../assets.utils';
import { SemanticChipComponent } from '../../shared/semantic-chip.component';
import { AssetStatusChipComponent } from '../../shared/status-chip.component';

/**
 * Worst-first ordering of the per-asset table. A critical alert outranks a
 * warning, and both outrank an asset that carries none.
 */
const SEVERITY_RANK: Record<string, number> = { critical: 0, warning: 1 };
const NO_SEVERITY_RANK = 2;

/**
 * How long an asset may stay quiet before the table calls it silent.
 * An asset that reports monthly is legitimately silent for weeks, so the
 * threshold follows the granularity being read instead of a single number that
 * would either scream on every monthly asset or never fire on a daily one.
 */
const SILENT_THRESHOLD_DAYS: Record<string, number> = { day: 7, month: 45 };
const DEFAULT_SILENT_THRESHOLD_DAYS = SILENT_THRESHOLD_DAYS['month'];

/** The value the API sends in `unit` for the money metrics (revenue, opex). */
const CURRENCY_UNIT = 'currency';

@Component({
  selector: 'vex-portfolio-performance',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    RouterLink,
    MatButtonModule,
    MatButtonToggleModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressSpinnerModule,
    MatSelectModule,
    TranslateModule,
    VexChartComponent,
    AssetStatusChipComponent,
    SemanticChipComponent
  ],
  templateUrl: './portfolio-performance.component.html'
})
export class PortfolioPerformanceComponent implements OnInit {
  readonly metrics = METRICS;
  readonly granularities = GRANULARITIES;
  readonly metricLabel = metricLabel;
  readonly assetStatusLabel = assetStatusLabel;
  readonly achievementClass = achievementClass;
  readonly severityChipClass = severityChipClass;
  readonly alertSeverityLabel = alertSeverityLabel;
  readonly formatNumber = formatNumber;
  readonly formatDay = formatDay;

  slug = '';
  performance: PortfolioPerformance | null = null;
  loading = true;
  loadFailed = false;

  // --- filter bar ---------------------------------------------------------
  // These hold the *pending* selection: nothing is fetched until Apply. A date
  // range takes two edits, and firing on the first one would query an inverted
  // range and briefly show an empty screen for no reason.
  metric: string = 'production';
  granularity: string = 'month';
  from: Date | null = null;
  to: Date | null = null;

  /** Assets sorted worst-first; never the API array, which is left untouched. */
  rows: PerformanceAssetRow[] = [];

  chartSeries: ApexAxisChartSeries = [];
  chartOptions: ApexOptions = {};

  constructor(
    private readonly route: ActivatedRoute,
    private readonly assetsApi: AssetsApiService,
    private readonly translate: TranslateService
  ) {
    const range = defaultPerformanceRange();
    this.from = range.from;
    this.to = range.to;
  }

  ngOnInit(): void {
    this.route.paramMap.subscribe((params) => {
      this.slug = params.get('slug') ?? '';
      this.load();
    });
  }

  load(): void {
    if (!this.slug) {
      return;
    }

    this.loading = true;
    this.loadFailed = false;

    this.assetsApi
      .getPortfolioPerformance(this.slug, {
        metric: this.metric,
        granularity: this.granularity,
        from: toYmd(this.from),
        to: toYmd(this.to)
      })
      .subscribe({
        next: (res) => {
          this.performance = res?.data ?? null;
          this.rows = this.sortWorstFirst(this.performance?.assets ?? []);
          this.buildChart();
          this.loading = false;
        },
        error: () => {
          this.performance = null;
          this.rows = [];
          this.chartSeries = [];
          this.loadFailed = true;
          this.loading = false;
        }
      });
  }

  reload(): void {
    this.load();
  }

  // --- per-asset table ----------------------------------------------------

  /**
   * A fund opens this screen to find what is broken, not to read an
   * alphabetical list: alerts first (critical, then warning), then the lowest
   * achievement rate. An asset with no expected figure has a null rate — it
   * cannot underperform, so it sinks to the bottom instead of ranking as a 0
   * and pushing a genuinely failing asset off the top of the table.
   */
  private sortWorstFirst(rows: PerformanceAssetRow[]): PerformanceAssetRow[] {
    return [...rows].sort((a, b) => {
      const bySeverity =
        this.severityRank(a.severity) - this.severityRank(b.severity);
      if (bySeverity !== 0) {
        return bySeverity;
      }

      const rateA = a.achievement_rate;
      const rateB = b.achievement_rate;

      if (rateA !== null && rateB !== null && rateA !== rateB) {
        return rateA - rateB;
      }
      if (rateA === null && rateB !== null) {
        return 1;
      }
      if (rateB === null && rateA !== null) {
        return -1;
      }

      // Same severity and same (or no) rate: keep the order stable and readable.
      return a.name.localeCompare(b.name);
    });
  }

  private severityRank(severity: string | null | undefined): number {
    if (!severity) {
      return NO_SEVERITY_RANK;
    }
    return SEVERITY_RANK[severity] ?? NO_SEVERITY_RANK;
  }

  /**
   * Days since the last measurement, but only once it is old enough to matter —
   * null otherwise, so the template shows the hint on silent assets only.
   */
  silentDays(row: PerformanceAssetRow): number | null {
    const days = daysSince(row.last_measured_on);
    if (days === null) {
      return null;
    }

    const granularity = this.performance?.granularity ?? this.granularity;
    const threshold =
      SILENT_THRESHOLD_DAYS[granularity] ?? DEFAULT_SILENT_THRESHOLD_DAYS;

    return days > threshold ? days : null;
  }

  // --- units and formatting -----------------------------------------------

  get currency(): string | null {
    return this.performance?.portfolio?.currency ?? null;
  }

  /**
   * The money metrics (revenue, opex) are recognised from the `unit` the API
   * answers, never from a hardcoded list of metric names: a metric added server
   * side then formats correctly with no front-end change. Deployments that echo
   * the portfolio currency itself instead of the `currency` marker are read the
   * same way.
   */
  get isMonetary(): boolean {
    const unit = this.performance?.unit;
    if (!unit) {
      return false;
    }
    return unit === CURRENCY_UNIT || unit === this.currency;
  }

  /** Suffix printed after a raw figure. Money already carries its currency. */
  get unitSuffix(): string {
    if (this.isMonetary) {
      return '';
    }
    return this.performance?.unit ?? '';
  }

  formatValue(value: number | null | undefined): string {
    return this.isMonetary
      ? formatAmount(value, this.currency)
      : formatNumber(value);
  }

  /**
   * An em dash, never `0 %`: a null rate means nobody declared an expected
   * figure, and printing 0 % would accuse an operator of missing a target that
   * was never set.
   */
  achievementLabel(rate: number | null | undefined): string {
    return rate === null || rate === undefined
      ? '—'
      : `${formatNumber(rate)} %`;
  }

  // --- chart --------------------------------------------------------------

  get hasPoints(): boolean {
    return (this.performance?.points?.length ?? 0) > 0;
  }

  get hasAssets(): boolean {
    return this.rows.length > 0;
  }

  private buildChart(): void {
    const points = this.performance?.points ?? [];

    if (!points.length) {
      this.chartSeries = [];
      return;
    }

    this.chartOptions = {
      chart: {
        type: 'line',
        height: 320,
        fontFamily: 'inherit',
        toolbar: { show: false },
        animations: { enabled: false }
      },
      colors: SERIES_COLORS,
      dataLabels: { enabled: false },
      // Expected is the reference, not a measurement: thinner, dashed, grey.
      stroke: { width: [3, 2], curve: 'smooth', dashArray: [0, 6] },
      grid: { borderColor: 'rgba(0,0,0,0.08)', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'left' },
      markers: { size: 0, hover: { size: 4 } },
      xaxis: {
        categories: points.map((point) => point.period),
        tooltip: { enabled: false }
      },
      yaxis: {
        labels: {
          formatter: (value: number) => formatNumber(value)
        }
      },
      tooltip: { shared: true, intersect: false }
    };

    this.chartSeries = [
      {
        name: this.translate.instant('assets.performance.realised'),
        data: points.map((point) => Number(point.value ?? 0))
      },
      {
        name: this.translate.instant('assets.performance.expected'),
        data: points.map((point) => Number(point.expected ?? 0))
      }
    ];
  }
}
