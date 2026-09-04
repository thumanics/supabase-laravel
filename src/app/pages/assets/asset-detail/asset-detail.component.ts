import { CommonModule } from '@angular/common';
import { Component, OnInit } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import {
  ApexOptions,
  VexChartComponent
} from '@vex/components/vex-chart/vex-chart.component';

import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';

import { AssetsApiService } from '../assets-api.service';
import {
  GRANULARITIES,
  METRICS,
  SERIES_COLORS,
  achievementClass,
  assetStatusLabel,
  assetTypeLabel,
  metricLabel
} from '../assets.constants';
import { Asset, MetricSeries } from '../assets.models';
import {
  capacityLabel,
  defaultRange,
  formatAmount,
  formatNumber,
  toYmd
} from '../assets.utils';
import { AssetStatusChipComponent } from '../shared/status-chip.component';
import { MetricImportDialogComponent } from './metric-import-dialog/metric-import-dialog.component';

const SNACKBAR_DURATION = 3000;

@Component({
  selector: 'vex-asset-detail',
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
    AssetStatusChipComponent
  ],
  templateUrl: './asset-detail.component.html',
  styleUrl: './asset-detail.component.scss'
})
export class AssetDetailComponent implements OnInit {
  readonly metrics = METRICS;
  readonly granularities = GRANULARITIES;
  readonly metricLabel = metricLabel;
  readonly assetTypeLabel = assetTypeLabel;
  readonly assetStatusLabel = assetStatusLabel;
  readonly formatNumber = formatNumber;
  readonly canManage: boolean;

  assetId = '';
  asset: Asset | null = null;
  loading = true;
  loadFailed = false;

  // --- measurements panel -------------------------------------------------
  metric: string = 'production';
  granularity: string = 'month';
  from: Date | null = null;
  to: Date | null = null;

  series: MetricSeries | null = null;
  seriesLoading = false;
  /** Lot 2 may not be deployed: the panel degrades instead of breaking. */
  seriesUnavailable = false;
  view: 'chart' | 'table' = 'chart';

  chartSeries: ApexAxisChartSeries = [];
  chartOptions: ApexOptions = {};

  constructor(
    private readonly route: ActivatedRoute,
    private readonly assetsApi: AssetsApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly translate: TranslateService,
    private readonly authService: AuthService
  ) {
    this.canManage = this.authService.getRolesNames().includes(Authority.ADMIN);
    const range = defaultRange();
    this.from = range.from;
    this.to = range.to;
  }

  ngOnInit(): void {
    this.route.paramMap.subscribe((params) => {
      this.assetId = params.get('id') ?? '';
      this.loadAsset();
    });
  }

  private loadAsset(): void {
    if (!this.assetId) {
      return;
    }
    this.loading = true;
    this.loadFailed = false;

    this.assetsApi.getAsset(this.assetId).subscribe({
      next: (res) => {
        this.asset = res?.data ?? null;
        this.loading = false;
        this.loadSeries();
      },
      error: () => {
        this.asset = null;
        this.loadFailed = true;
        this.loading = false;
      }
    });
  }

  reload(): void {
    this.loadAsset();
  }

  // --- identity card ------------------------------------------------------

  get capacity(): string {
    return capacityLabel(this.asset);
  }

  get coordinates(): string {
    const latitude = this.asset?.latitude;
    const longitude = this.asset?.longitude;
    if (
      latitude === null ||
      latitude === undefined ||
      longitude === null ||
      longitude === undefined
    ) {
      return '—';
    }
    return `${Number(latitude).toFixed(5)}, ${Number(longitude).toFixed(5)}`;
  }

  get expectedProduction(): string {
    const value = formatNumber(this.asset?.expected_annual_production);
    if (value === '—') {
      return value;
    }
    return this.asset?.capacity_unit
      ? `${value} ${this.asset.capacity_unit}`
      : value;
  }

  get expectedRevenue(): string {
    return formatAmount(
      this.asset?.expected_annual_revenue,
      this.asset?.currency
    );
  }

  // --- measurements -------------------------------------------------------

  loadSeries(): void {
    if (!this.assetId) {
      return;
    }

    this.seriesLoading = true;
    this.seriesUnavailable = false;

    this.assetsApi
      .getSeries(this.assetId, {
        metric: this.metric,
        granularity: this.granularity,
        from: toYmd(this.from),
        to: toYmd(this.to)
      })
      .subscribe({
        next: (res) => {
          this.series = res?.data ?? null;
          this.buildChart();
          this.seriesLoading = false;
        },
        error: () => {
          this.series = null;
          this.chartSeries = [];
          this.seriesUnavailable = true;
          this.seriesLoading = false;
        }
      });
  }

  private buildChart(): void {
    const points = this.series?.points ?? [];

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
        name: this.translate.instant('assets.measurements.realised'),
        data: points.map((point) => Number(point.value ?? 0))
      },
      {
        name: this.translate.instant('assets.measurements.expected'),
        data: points.map((point) => Number(point.expected ?? 0))
      }
    ];
  }

  get achievementRate(): number | null {
    const rate = this.series?.totals?.achievement_rate;
    return rate === null || rate === undefined ? null : Number(rate);
  }

  get achievementLabel(): string {
    const rate = this.achievementRate;
    return rate === null ? '—' : `${formatNumber(rate)} %`;
  }

  get achievementClass(): string {
    return achievementClass(this.achievementRate);
  }

  get seriesUnit(): string {
    return this.series?.asset?.unit ?? this.asset?.capacity_unit ?? '';
  }

  openImportDialog(): void {
    if (!this.canManage || !this.asset) {
      return;
    }

    this.dialog
      .open(MetricImportDialogComponent, {
        width: '760px',
        data: {
          assetId: this.asset.id,
          assetName: this.asset.name,
          defaultUnit: this.asset.capacity_unit
        }
      })
      .afterClosed()
      .subscribe((imported) => {
        if (imported) {
          this.snackbar.open(
            this.translate.instant('assets.messages.import_completed'),
            this.translate.instant('global.close'),
            { duration: SNACKBAR_DURATION }
          );
          this.loadSeries();
        }
      });
  }
}
