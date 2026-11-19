import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ApexOptions } from '@vex/components/vex-chart/vex-chart.component';
import { OPS_API_URL, OpsResult, runOps, toParams } from '../ops/ops-http';

export type ReportPeriod = '1h' | '24h' | '7d';

export const REPORT_PERIODS: readonly ReportPeriod[] = ['1h', '24h', '7d'];

/** Every block of the report says whether it could be read, and why not. */
export interface ReportBlock {
  available: boolean;
  reason: string | null;
}

export interface TrafficTotals {
  requests: number;
  requests_per_minute: number;
  status: Record<'2xx' | '3xx' | '4xx' | '5xx', number>;
  error_rate_4xx: number;
  error_rate_5xx: number;
  avg_ms: number | null;
  p50_ms: number | null;
  p95_ms: number | null;
}

export interface TrafficPoint {
  /** Start of the minute / hour, ISO 8601 UTC. */
  t: string;
  requests: number;
  errors_4xx: number;
  errors_5xx: number;
  p50_ms: number | null;
  p95_ms: number | null;
  avg_ms: number | null;
}

export interface RouteStat {
  route: string;
  requests: number;
  errors_4xx: number;
  errors_5xx: number;
  avg_ms: number | null;
  p95_ms: number | null;
}

export interface TrafficBlock extends ReportBlock {
  /** False when STUDIO_METRICS_ENABLED switched the recording off. */
  enabled: boolean;
  granularity?: 'minute' | 'hour';
  since?: string;
  totals?: TrafficTotals;
  series?: TrafficPoint[];
  top?: { by_count: RouteStat[]; by_p95: RouteStat[]; errors_5xx: RouteStat[] };
}

export interface DatabaseOverview extends ReportBlock {
  size_bytes?: number;
  connections?: number;
  max_connections?: number;
  connections_percent?: number | null;
  /** 0..1, null before any block was read. */
  cache_hit_ratio?: number | null;
  transactions_committed?: number;
  transactions_rolled_back?: number;
  deadlocks?: number;
  temp_bytes?: number;
  temp_files?: number;
  stats_reset?: string | null;
}

export interface TableStat {
  schema: string;
  table: string;
  total_bytes: number;
  table_bytes: number;
  index_bytes: number;
  toast_bytes: number;
  row_estimate: number;
}

export interface StatementStat {
  queryid: string;
  calls: number;
  mean_ms: number;
  total_ms: number;
  query: string;
}

export interface DatabaseBlock {
  overview: DatabaseOverview;
  tables: ReportBlock & { items: TableStat[] };
  statements: ReportBlock & { hint?: string | null; items: StatementStat[] };
}

export interface QueueFailures {
  queue: string;
  failed: number;
}

export interface QueuePending {
  queue: string;
  pending: number;
  reserved: number | null;
}

export interface BucketStat {
  bucket: string;
  objects: number;
  bytes: number;
}

export interface JobsBlock {
  failed: ReportBlock & { total: number; queues: QueueFailures[] };
  pending: ReportBlock & { driver?: string; total: number; queues: QueuePending[] };
  realtime: ReportBlock & {
    pending?: number;
    failed?: number;
    published?: number;
    oldest_pending_at?: string | null;
    max_attempts?: number;
  };
  storage: ReportBlock & { items: BucketStat[] };
}

export interface ReportsData {
  period: ReportPeriod;
  generated_at: string;
  traffic: TrafficBlock;
  database: DatabaseBlock;
  jobs: JobsBlock;
}

/** `[timestamp, value]` points of one chart series; a null value is a gap. */
export function toPoints(points: readonly TrafficPoint[], pick: (point: TrafficPoint) => number | null): { x: number; y: number | null }[] {
  return points.map((point) => ({ x: Date.parse(point.t), y: pick(point) }));
}

export function formatMs(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) {
    return '—';
  }
  return value >= 1000 ? `${(value / 1000).toFixed(2)} s` : `${value >= 100 ? Math.round(value) : value.toFixed(1)} ms`;
}

export function formatPercent(value: number | null | undefined, digits = 1): string {
  return value === null || value === undefined || !Number.isFinite(value) ? '—' : `${value.toFixed(digits)} %`;
}

/** A ratio of 0..1 as a percentage. */
export function formatRatio(value: number | null | undefined): string {
  return value === null || value === undefined ? '—' : formatPercent(value * 100, 2);
}

/** 12345 → `12.3 k`, 2 500 000 → `2.5 M`. */
export function formatCount(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) {
    return '—';
  }
  if (value >= 1_000_000) {
    return `${(value / 1_000_000).toFixed(1)} M`;
  }
  return value >= 10_000 ? `${(value / 1000).toFixed(1)} k` : String(Math.round(value));
}

/** The tone of a rate of errors, or of the cache: `sp-pill` modifiers. */
export function errorTone(percent: number | null | undefined, warnAt: number, dangerAt: number): string {
  if (percent === null || percent === undefined) {
    return '';
  }
  return percent >= dangerAt ? 'sp-pill--danger' : percent >= warnAt ? 'sp-pill--warn' : 'sp-pill--ok';
}

export function cacheTone(ratio: number | null | undefined): string {
  if (ratio === null || ratio === undefined) {
    return '';
  }
  return ratio < 0.9 ? 'sp-pill--danger' : ratio < 0.99 ? 'sp-pill--warn' : 'sp-pill--ok';
}

export const CHART_ACCENT = '#4F46E5';
export const CHART_NEUTRAL = '#9CA3AF';

export interface ChartStyle {
  dark: boolean;
  unit: 'minute' | 'hour';
  colors: string[];
  height?: number;
  format: (value: number) => string;
}

/**
 * Thin lines, a single accent (indigo) and a neutral grey for the second
 * series, one value axis, a tooltip on hover; the text and the grid follow
 * the light / dark scheme. The series are given apart (VexChartComponent).
 */
export function lineChartOptions(style: ChartStyle): ApexOptions {
  const text = style.dark ? '#A3A3A3' : '#6B6B6B';
  const grid = style.dark ? '#2E2E2E' : '#E5E5E5';
  const axis = { style: { colors: text, fontSize: '11px', fontFamily: 'inherit' } };

  return {
    chart: {
      type: 'line',
      height: style.height ?? 200,
      background: 'transparent',
      fontFamily: 'inherit',
      parentHeightOffset: 0,
      toolbar: { show: false },
      zoom: { enabled: false },
      animations: { enabled: false }
    },
    theme: { mode: style.dark ? 'dark' : 'light' },
    colors: style.colors,
    stroke: { width: 1.5, curve: 'straight' },
    markers: { size: 0, hover: { size: 3 } },
    dataLabels: { enabled: false },
    legend: { show: style.colors.length > 1, position: 'top', horizontalAlign: 'left', labels: { colors: text }, markers: { width: 8, height: 8, radius: 4 } },
    grid: { borderColor: grid, strokeDashArray: 0, xaxis: { lines: { show: false } }, padding: { left: 4, right: 8 } },
    xaxis: {
      type: 'datetime',
      labels: { datetimeUTC: false, ...axis },
      axisBorder: { show: false },
      axisTicks: { show: false },
      tooltip: { enabled: false }
    },
    yaxis: {
      min: 0,
      forceNiceScale: true,
      labels: { formatter: (value: number) => style.format(value), ...axis }
    },
    tooltip: {
      theme: style.dark ? 'dark' : 'light',
      shared: true,
      intersect: false,
      x: { format: style.unit === 'minute' ? 'HH:mm' : 'dd MMM HH:mm' },
      y: { formatter: (value: number) => style.format(value) }
    },
    noData: { text: '' }
  };
}

/**
 * `/api/studio/reports` (administrators): API traffic, database, jobs and
 * realtime health in one answer. Nothing here changes anything.
 */
@Injectable({ providedIn: 'root' })
export class ReportsService {
  private readonly http = inject(HttpClient);
  private readonly base = `${inject(OPS_API_URL)}/studio/reports`;

  load(period: ReportPeriod): Promise<OpsResult<ReportsData>> {
    return runOps(this.http.get<{ data: ReportsData }>(this.base, { params: toParams({ period }) }), (body) => body.data);
  }
}
