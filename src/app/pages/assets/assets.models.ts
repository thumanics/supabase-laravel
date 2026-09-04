import {
  AssetStatus,
  AssetType,
  CurrencyCode,
  Granularity,
  ImportStatus,
  MetricName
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
