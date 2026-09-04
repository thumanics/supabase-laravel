/**
 * Enumerations mirrored from the SMART backend contract.
 * Do NOT invent values here — they are validated server side.
 */

export const ASSET_TYPES = [
  'battery_storage',
  'solar',
  'wind',
  'hydro',
  'thermal',
  'datacenter',
  'grid',
  'other'
] as const;
export type AssetType = (typeof ASSET_TYPES)[number];

export const ASSET_STATUSES = [
  'planned',
  'construction',
  'commissioning',
  'operational',
  'maintenance',
  'decommissioned'
] as const;
export type AssetStatus = (typeof ASSET_STATUSES)[number];

export const CURRENCIES = ['XOF', 'EUR', 'USD'] as const;
export type CurrencyCode = (typeof CURRENCIES)[number];

export const METRICS = [
  'production',
  'consumption',
  'availability',
  'revenue',
  'opex',
  'downtime'
] as const;
export type MetricName = (typeof METRICS)[number];

export const GRANULARITIES = ['day', 'month'] as const;
export type Granularity = (typeof GRANULARITIES)[number];

export const IMPORT_STATUSES = [
  'pending',
  'processing',
  'completed',
  'failed'
] as const;
export type ImportStatus = (typeof IMPORT_STATUSES)[number];

/** Common capacity units — free text is still accepted by the API. */
export const CAPACITY_UNIT_SUGGESTIONS = [
  'MW',
  'MWh',
  'kW',
  'kWh',
  'GW',
  'GWh'
];

export const I18N_NS = 'assets';

export function assetTypeLabel(type: string | null | undefined): string {
  return type ? `${I18N_NS}.types.${type}` : '';
}

export function assetStatusLabel(status: string | null | undefined): string {
  return status ? `${I18N_NS}.statuses.${status}` : '';
}

export function metricLabel(metric: string | null | undefined): string {
  return metric ? `${I18N_NS}.metrics.${metric}` : '';
}

export function importStatusLabel(status: string | null | undefined): string {
  return status ? `${I18N_NS}.import.statuses.${status}` : '';
}

/**
 * Semantic colouring of an asset status.
 * operational = green, maintenance = amber, planned/construction/commissioning
 * = neutral, decommissioned = grey.
 */
export type StatusTone = 'good' | 'warn' | 'neutral' | 'muted';

const STATUS_TONES: Record<string, StatusTone> = {
  operational: 'good',
  maintenance: 'warn',
  planned: 'neutral',
  construction: 'neutral',
  commissioning: 'neutral',
  decommissioned: 'muted'
};

export function statusTone(status: string | null | undefined): StatusTone {
  return (status && STATUS_TONES[status]) || 'muted';
}

const TONE_CLASSES: Record<StatusTone, string> = {
  good: 'bg-green-100 text-green-800 border border-green-300',
  warn: 'bg-amber-100 text-amber-800 border border-amber-300',
  neutral: 'bg-slate-100 text-slate-700 border border-slate-300',
  muted: 'bg-gray-100 text-gray-500 border border-gray-300'
};

export function statusChipClass(status: string | null | undefined): string {
  return TONE_CLASSES[statusTone(status)];
}

/**
 * Same colouring, shaped for a `badge` column of the shared table: it wants a
 * plain value -> classes map, not a function.
 */
export function statusBadgeClasses(): Record<string, string> {
  return Object.fromEntries(
    ASSET_STATUSES.map((status) => [status, statusChipClass(status)])
  );
}

/** Value -> translation key map for a `badge` column. */
export function statusBadgeLabels(): Record<string, string> {
  return Object.fromEntries(
    ASSET_STATUSES.map((status) => [status, assetStatusLabel(status)])
  );
}

/**
 * Achievement rate colouring: >= 95% good, 80–95% warning, < 80% critical.
 * Semantic colours, deliberately distinct from the app accent.
 */
export type AchievementTone = 'good' | 'warn' | 'critical' | 'unknown';

export function achievementTone(
  rate: number | null | undefined
): AchievementTone {
  if (rate === null || rate === undefined || Number.isNaN(rate)) {
    return 'unknown';
  }
  if (rate >= 95) {
    return 'good';
  }
  if (rate >= 80) {
    return 'warn';
  }
  return 'critical';
}

const ACHIEVEMENT_CLASSES: Record<AchievementTone, string> = {
  good: 'text-emerald-700',
  warn: 'text-amber-700',
  critical: 'text-rose-700',
  unknown: 'text-gray-500'
};

export function achievementClass(rate: number | null | undefined): string {
  return ACHIEVEMENT_CLASSES[achievementTone(rate)];
}

/** Apex series colours: realised (accent-free blue-green) vs expected (grey). */
export const SERIES_COLORS = ['#0ea5e9', '#94a3b8'];
