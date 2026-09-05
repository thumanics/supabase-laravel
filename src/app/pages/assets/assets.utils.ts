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
  if (
    !asset ||
    asset.capacity_value === null ||
    asset.capacity_value === undefined
  ) {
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

/** `32,2 ko` — the weight of a generated report. */
export function formatFileSize(bytes: number | null | undefined): string {
  if (bytes === null || bytes === undefined || Number.isNaN(bytes)) {
    return '—';
  }
  if (bytes < 1024) {
    return `${bytes} o`;
  }
  const units = ['ko', 'Mo', 'Go'];
  let value = bytes / 1024;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit++;
  }
  return `${formatNumber(Math.round(value * 10) / 10)} ${units[unit]}`;
}

/** `2026-03-31` -> `31/03/2026`. Never reformats what it cannot parse. */
export function formatDay(value: string | null | undefined): string {
  if (!value) {
    return '—';
  }
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : value;
}

/** Whole days between a `Y-m-d` day and today, or null when unparsable. */
export function daysSince(value: string | null | undefined): number | null {
  if (!value) {
    return null;
  }
  const then = new Date(`${value.slice(0, 10)}T00:00:00`);
  if (Number.isNaN(then.getTime())) {
    return null;
  }
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  return Math.round((today.getTime() - then.getTime()) / 86400000);
}

/**
 * Hands a downloaded blob to the user.
 *
 * The report file sits on a private disk behind an authorised route, so it
 * cannot be reached with a plain `<a href>`: the browser sends no session and
 * gets a 401. It is fetched through HttpClient and released here, and the
 * object URL is revoked so the blob is not held for the life of the tab.
 */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  // Give the browser a tick to start the download before dropping the blob.
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** The default range of the performance screen: the last 6 full months. */
export function defaultPerformanceRange(): { from: Date; to: Date } {
  const to = new Date();
  const from = new Date(to.getFullYear(), to.getMonth() - 5, 1);
  return { from, to };
}
