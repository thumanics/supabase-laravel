import {
  AlertSeverity,
  AlertStatus,
  AlertType,
  AssetStatus,
  AssetType,
  CurrencyCode,
  Granularity,
  ImportStatus,
  MetricName,
  ReportPeriod,
  ReportStatus
} from './assets.constants';

export interface Portfolio {
  id: number;
  name: string;
  slug: string;
  description?: string | null;
  manager?: string | null;
  currency?: CurrencyCode | string | null;
  is_active?: boolean;
  assets_count?: number;
  created_by?: number | string | null;
  created_at?: string | null;
  updated_at?: string | null;
  deleted_at?: string | null;
}

/** Payload sent to POST/PATCH /api/portfolios. */
export interface PortfolioWriteModel {
  name: string;
  description?: string | null;
  manager?: string | null;
  currency?: string | null;
  is_active?: boolean;
}

export interface AssetPortfolioRef {
  id: number;
  name: string;
  slug: string;
  currency?: string | null;
}

export interface Asset {
  id: number;
  portfolio_id: number;
  name: string;
  slug: string;
  reference?: string | null;
  type: AssetType | string;
  status: AssetStatus | string;
  operator?: string | null;
  country_id?: number | null;
  site?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  capacity_value?: number | null;
  /** Resolved value (own or inherited from the portfolio). */
  capacity_unit?: string | null;
  capacity_unit_inherited?: boolean;
  /** `Y-m-d` */
  commissioned_at?: string | null;
  expected_annual_production?: number | null;
  expected_annual_revenue?: number | null;
  /** Resolved value (own or inherited from the portfolio). */
  currency?: string | null;
  currency_inherited?: boolean;
  notes?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  deleted_at?: string | null;
  /**
   * Flat parent identity, sent on every row (sub-select), unlike `portfolio`
   * which the API only includes when the caller asks for the relation.
   */
  portfolio_name?: string | null;
  portfolio_slug?: string | null;
  portfolio?: AssetPortfolioRef | null;
}

/**
 * Payload sent to POST/PATCH /api/assets.
 * `capacity_unit` / `currency` must be sent as `null` to keep inheriting from
 * the portfolio.
 */
export interface AssetWriteModel {
  portfolio_id: number | null;
  name: string;
  reference?: string | null;
  type: string;
  status: string;
  operator?: string | null;
  country_id?: number | null;
  site?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  capacity_value?: number | null;
  capacity_unit?: string | null;
  commissioned_at?: string | null;
  expected_annual_production?: number | null;
  expected_annual_revenue?: number | null;
  currency?: string | null;
  notes?: string | null;
}

/** Shape used by the create/update Formly form (adds the inheritance toggles). */
export interface AssetFormModel extends AssetWriteModel {
  capacity_unit_inherited: boolean;
  currency_inherited: boolean;
}

export interface PortfolioOverview {
  portfolio: Portfolio;
  assets_total: number;
  assets_by_status: Record<string, number>;
  assets_by_type: Record<string, number>;
  capacity_by_unit: Record<string, number>;
  expected_annual_production: number | null;
  expected_annual_revenue: number | null;
  currency: string | null;
}

export interface SeriesPoint {
  period: string;
  value: number | null;
  expected: number | null;
}

export interface SeriesTotals {
  value: number | null;
  expected: number | null;
  achievement_rate: number | null;
}

export interface MetricSeriesAsset {
  id: number;
  name: string;
  unit?: string | null;
}

export interface MetricSeries {
  asset: MetricSeriesAsset;
  metric: MetricName | string;
  granularity: Granularity | string;
  points: SeriesPoint[];
  totals: SeriesTotals;
}

export interface MetricImportError {
  line?: number | string | null;
  column?: string | null;
  message?: string | null;
}

export interface MetricImport {
  id: number;
  asset_id: number;
  filename?: string | null;
  source?: string | null;
  status: ImportStatus | string;
  rows_total?: number | null;
  rows_imported?: number | null;
  rows_updated?: number | null;
  rows_rejected?: number | null;
  errors?: MetricImportError[] | null;
  started_at?: string | null;
  finished_at?: string | null;
}

/** `{message, data:{…}}` envelope. */
export interface SingleEnvelope<T> {
  message?: string;
  data: T;
}

/** `{message, data:[…], meta:{…}}` envelope. */
export interface ListEnvelope<T> {
  message?: string;
  data: T[];
  meta?: {
    current_page?: number;
    per_page?: number;
    total?: number;
    /** Orion sends it; reference lists page until they reach it. */
    last_page?: number;
  };
}

// ---------------------------------------------------------------- lot 3 --

/**
 * One alert as the dashboards read it. `asset_name` / `portfolio_name` are flat
 * scalars the API adds by sub-select, so a row always carries the identity of
 * what it is about even when the relations were not requested — the same
 * pattern as `Asset.portfolio_name`.
 */
export interface AssetAlert {
  id: number;
  asset_id: number;
  portfolio_id: number;
  type: AlertType | string;
  metric: MetricName | string | null;
  severity: AlertSeverity | string;
  status: AlertStatus | string;
  achievement_rate: number | null;
  realised: number | null;
  expected: number | null;
  /** `Y-m-d` */
  window_start: string | null;
  window_end: string | null;
  days_covered: number;
  last_measured_on: string | null;
  details?: Record<string, unknown> | null;
  raised_at?: string | null;
  last_evaluated_at?: string | null;
  acknowledged_at?: string | null;
  acknowledged_by?: number | null;
  resolved_at?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  asset_name?: string | null;
  asset_slug?: string | null;
  portfolio_name?: string | null;
  portfolio_slug?: string | null;
}

export interface AlertCounts {
  open: number;
  warning: number;
  critical: number;
}

export interface PerformanceAssetRow {
  id: number;
  name: string;
  slug: string;
  status: AssetStatus | string;
  value: number | null;
  expected: number | null;
  achievement_rate: number | null;
  /** Worst open alert on that asset, or null when it carries none. */
  severity: AlertSeverity | string | null;
  last_measured_on: string | null;
}

/** `GET /api/portfolios/{slug}/performance`. */
export interface PortfolioPerformance {
  portfolio: {
    id: number;
    name: string;
    slug: string;
    currency: string | null;
  };
  metric: MetricName | string;
  granularity: Granularity | string;
  /** `Y-m-d`, echoed back so the screen shows the range it actually got. */
  from: string;
  to: string;
  unit: string | null;
  aggregation: string;
  totals: SeriesTotals;
  points: SeriesPoint[];
  assets: PerformanceAssetRow[];
  alerts: AlertCounts;
}

// ---------------------------------------------------------------- lot 4 --

export interface ReportSummaryPeriod {
  type: ReportPeriod | string;
  label: string;
  kind_label: string;
  start: string;
  end: string;
  days: number;
}

export interface ReportSummaryMetric {
  metric: MetricName | string;
  label: string;
  unit: string | null;
  aggregation: string;
  value: number | null;
  expected: number | null;
  achievement_rate: number | null;
  points: SeriesPoint[];
}

export interface ReportSummaryAsset {
  id: number;
  name: string;
  reference: string | null;
  type: AssetType | string;
  status: AssetStatus | string;
  capacity_value: number | null;
  capacity_unit: string | null;
  value: number | null;
  expected: number | null;
  achievement_rate: number | null;
  measurements: number;
  last_measurement_on: string | null;
}

export interface ReportDataQuality {
  assets_total: number;
  assets_expected_to_report: number;
  assets_reporting: number;
  assets_silent: number;
  measurements_total: number;
  imports: {
    count: number;
    last_import_at: string | null;
  };
}

/**
 * Computed once when the report is generated and stored on the row, so the PDF,
 * this screen and any later re-render agree forever even as new measurements
 * arrive. Never recompute it client side.
 */
export interface ReportSummary {
  portfolio: {
    id: number;
    name: string;
    slug: string;
    manager: string | null;
    currency: string | null;
  };
  period: ReportSummaryPeriod;
  primary_metric: MetricName | string;
  metrics: ReportSummaryMetric[];
  assets: ReportSummaryAsset[];
  alerts: AlertCounts;
  data_quality: ReportDataQuality;
  generated_at: string;
}

export interface PortfolioReport {
  id: number;
  portfolio_id: number;
  title: string;
  period: ReportPeriod | string;
  period_start: string;
  period_end: string;
  status: ReportStatus | string;
  summary: ReportSummary | null;
  filename: string | null;
  file_size: number | null;
  has_file: boolean;
  /** Absolute, authorised URL. The file is on a private disk, never public. */
  download_url: string | null;
  error: string | null;
  generated_by?: number | null;
  started_at?: string | null;
  finished_at?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  deleted_at?: string | null;
}

/** Payload sent to POST /api/portfolios/{slug}/reports. */
export interface PortfolioReportWriteModel {
  period: string;
  reference_date?: string | null;
  period_start?: string | null;
  period_end?: string | null;
  title?: string | null;
}
