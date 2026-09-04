import { Asset } from './assets.models';

/**
 * Material's Moment adapter hands back a Moment; a hand-typed value can be a
 * `Date` or an ISO string. The API only ever accepts `Y-m-d`.
 */
export function toYmd(value: unknown): string | null {
  if (value === null || value === undefined || value === '') {
    return null;
  }

  const candidate = value as { format?: (pattern: string) => string };
  if (typeof candidate.format === 'function') {
    return candidate.format('YYYY-MM-DD');
  }

  const date = value instanceof Date ? value : new Date(value as string);
  if (Number.isNaN(date.getTime())) {
    return typeof value === 'string' ? value : null;
  }

  const month = `${date.getMonth() + 1}`.padStart(2, '0');
  const day = `${date.getDate()}`.padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

/** Empty strings coming out of Formly inputs must reach the API as `null`. */
export function nullIfBlank(value: unknown): string | null {
  if (value === null || value === undefined) {
    return null;
  }
  const text = `${value}`.trim();
  return text.length ? text : null;
}

/** Formly number inputs yield `''` when cleared — the API wants `null`. */
export function toNumberOrNull(value: unknown): number | null {
  if (value === null || value === undefined || value === '') {
    return null;
  }
  const parsed = Number(value);
  return Number.isNaN(parsed) ? null : parsed;
}

/** `120 MWh` — the resolved capacity of an asset, or an em dash. */
export function capacityLabel(asset: Asset | null | undefined): string {
  if (!asset || asset.capacity_value === null || asset.capacity_value === undefined) {
    return '—';
  }
  const unit = asset.capacity_unit ? ` ${asset.capacity_unit}` : '';
  return `${formatNumber(asset.capacity_value)}${unit}`;
}

/** Locale-agnostic grouping, at most two decimals, tabular friendly. */
export function formatNumber(value: number | null | undefined): string {
  if (value === null || value === undefined || Number.isNaN(value)) {
    return '—';
  }
  return new Intl.NumberFormat('fr-FR', {
    maximumFractionDigits: 2
  }).format(value);
}

export function formatAmount(
  value: number | null | undefined,
  currency: string | null | undefined
): string {
  const amount = formatNumber(value);
  if (amount === '—') {
    return amount;
  }
  return currency ? `${amount} ${currency}` : amount;
}

/** Turns `{operational: 2, planned: 1}` into a sorted, renderable array. */
export function breakdownEntries(
  breakdown: Record<string, number> | null | undefined
): { key: string; value: number }[] {
  if (!breakdown) {
    return [];
  }
  return Object.keys(breakdown)
    .map((key) => ({ key, value: Number(breakdown[key] ?? 0) }))
    .sort((a, b) => b.value - a.value);
}

/** Default range for the measurements panel: the last 12 months. */
export function defaultRange(): { from: Date; to: Date } {
  const to = new Date();
  const from = new Date(to.getFullYear(), to.getMonth() - 11, 1);
  return { from, to };
}
