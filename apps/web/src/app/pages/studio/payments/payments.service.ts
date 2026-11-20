import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type PaymentStatus = 'pending' | 'succeeded' | 'failed' | 'cancelled' | 'expired' | 'refunding' | 'refunded';
export type PaymentProviderName = 'wave' | 'orange_money' | 'mtn_momo';

export const PAYMENT_STATUSES: readonly PaymentStatus[] = ['pending', 'succeeded', 'failed', 'cancelled', 'expired', 'refunding', 'refunded'];
export const PAYMENT_PROVIDERS: readonly PaymentProviderName[] = ['wave', 'orange_money', 'mtn_momo'];

/** One provider card, as `GET /api/studio/payments` describes it (App\Http\Controllers\Studio\PaymentsController). */
export interface PaymentProviderCard {
  provider: PaymentProviderName;
  mode: 'test' | 'production';
  enabled: boolean;
  configured: boolean;
  currencies: string[];
  requires_phone: boolean;
  supports_refund: boolean;
  webhook_url: string;
  last_webhook_at: string | null;
  count_24h: number;
  pending_24h: number;
  /** Percent of the payments ended in the last 24 hours that succeeded. */
  success_rate_24h: number | null;
}

export interface PaymentsOverview {
  providers: PaymentProviderCard[];
  meta: { statuses: PaymentStatus[]; ttl_minutes: number; currencies: string[]; exponents: Record<string, number> };
}

/** A payment: the number is masked by the API, no token, no secret. */
export interface PaymentRow {
  id: string;
  provider: PaymentProviderName;
  status: PaymentStatus;
  /** Minor units of the currency. */
  amount: number;
  currency: string;
  amount_display: string;
  description: string | null;
  reference: string;
  phone: string | null;
  failure_reason: string | null;
  created_at: string | null;
  paid_at: string | null;
  last_checked_at: string | null;
  provider_status: string | null;
  user: { id: number; name: string } | null;
}

export interface PaymentEventRow {
  id: number;
  type: string;
  signature: string | null;
  from_status: PaymentStatus | null;
  to_status: PaymentStatus | null;
  provider_status: string | null;
  note: string | null;
  created_at: string | null;
}

export interface PaymentDetail extends PaymentRow {
  provider_reference: string | null;
  events: PaymentEventRow[];
}

export interface PaymentsPage {
  items: PaymentRow[];
  meta: { page: number; last_page: number; total: number; per_page: number };
}

export interface PaymentFilters {
  status: PaymentStatus | '';
  provider: PaymentProviderName | '';
  from: string;
  to: string;
  /** Minor units, as stored. */
  min_amount: string;
  max_amount: string;
  page: number;
}

export const EMPTY_PAYMENT_FILTERS: PaymentFilters = { status: '', provider: '', from: '', to: '', min_amount: '', max_amount: '', page: 1 };

export interface PaymentTestInput {
  provider: PaymentProviderName;
  /** Major units as typed. */
  amount: number;
  currency: string;
  phone: string;
}

/** Pages read to add up the 24 hours: 25 payments each. */
const MAX_COLLECTED_PAGES = 8;

/** Decimals of a currency (XOF 0, GHS 2); the API sends the table. */
export function exponentOf(currency: string, table: Record<string, number> | undefined): number {
  return table?.[currency] ?? 2;
}

/**
 * An amount in minor units written for the locale with its currency: XOF has no
 * decimals ("5 000 F CFA"), GHS has two. A currency the platform does not know
 * is written as a number followed by its code.
 */
export function formatAmount(minor: number, currency: string, table: Record<string, number> | undefined, locale: string): string {
  const exponent = exponentOf(currency, table);
  const major = minor / 10 ** exponent;
  try {
    return new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: exponent, maximumFractionDigits: exponent }).format(major);
  } catch {
    return `${major.toFixed(exponent)} ${currency}`;
  }
}

/** "il y a 5 minutes", "hier": how long ago a date is, in the locale; "" when the date is not valid. */
export function relativeTime(iso: string | null, now: number, locale: string): string {
  const time = iso ? Date.parse(iso) : NaN;
  if (Number.isNaN(time)) {
    return '';
  }
  const seconds = Math.round((time - now) / 1000);
  const units: readonly [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60]
  ];
  const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
  for (const [unit, size] of units) {
    if (Math.abs(seconds) >= size) {
      return format.format(Math.trunc(seconds / size), unit);
    }
  }
  return format.format(seconds, 'second');
}

/** `YYYY-MM-DD` of a date picker value (a Date, or a Moment of the Moment adapter), in local time. */
export function toIsoDay(value: unknown): string {
  const date = value && typeof (value as { toDate?: unknown }).toDate === 'function' ? (value as { toDate(): Date }).toDate() : value;
  if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
    return '';
  }
  const pad = (n: number): string => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** What the succeeded payments of the last 24 hours add up to, per currency (minor units). */
export interface CollectedTotals {
  totals: Record<string, number>;
  /** More payments than the pages read: the amounts are a lower bound. */
  partial: boolean;
}

/** Minor units of an amount typed in major units. */
export function toMinor(major: number, currency: string, table: Record<string, number> | undefined): number {
  return Math.round(major * 10 ** exponentOf(currency, table));
}

/** Tone of the status pill. */
export function paymentTone(status: PaymentStatus): string {
  switch (status) {
    case 'succeeded':
      return 'sp-pill--ok';
    case 'failed':
    case 'expired':
      return 'sp-pill--danger';
    case 'pending':
    case 'refunding':
      return 'sp-pill--warn';
    case 'refunded':
      return 'sp-pill--info';
    default:
      return '';
  }
}

/** Tone of the success rate: red under 70 %, amber under 90 %. */
export function successTone(rate: number | null): string {
  return rate === null ? '' : rate < 70 ? 'sp-pill--danger' : rate < 90 ? 'sp-pill--warn' : 'sp-pill--ok';
}

/**
 * `/api/studio/payments` (administrators). A refund and a test payment need a
 * recent authentication: when the API answers `reauthentication_required` the
 * password is asked once and the call retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class PaymentsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/payments`;

  overview(): Promise<OpsResult<PaymentsOverview>> {
    return runOps(this.http.get<{ data: PaymentsOverview }>(this.base), (body) => body.data);
  }

  list(filters: PaymentFilters): Promise<OpsResult<PaymentsPage>> {
    let params = new HttpParams();
    for (const key of ['status', 'provider', 'from'] as const) {
      if (filters[key]) {
        params = params.set(key, filters[key]);
      }
    }
    if (filters.to) {
      // A day picked as the end of a range includes that whole day.
      params = params.set('to', /^\d{4}-\d{2}-\d{2}$/.test(filters.to) ? `${filters.to} 23:59:59` : filters.to);
    }
    for (const key of ['min_amount', 'max_amount'] as const) {
      if (/^\d{1,15}$/.test(filters[key])) {
        params = params.set(key, filters[key]);
      }
    }
    if (filters.page > 1) {
      params = params.set('page', filters.page);
    }
    return runOps(this.http.get<{ data: PaymentsPage }>(`${this.base}/items`, { params }), (body) => body.data);
  }

  /**
   * Amounts collected over the last 24 hours: the overview carries counts only,
   * so the succeeded payments since yesterday are read page by page (the
   * newest first) until one is older than 24 hours, at most `MAX_PAGES` pages.
   */
  async collected(since: Date, now = Date.now()): Promise<OpsResult<CollectedTotals>> {
    const totals: Record<string, number> = {};
    const filters: PaymentFilters = { ...EMPTY_PAYMENT_FILTERS, status: 'succeeded', from: toIsoDay(since) };
    for (let page = 1; page <= MAX_COLLECTED_PAGES; page++) {
      const { data, error } = await this.list({ ...filters, page });
      if (error || !data) {
        return { data: null, error };
      }
      let reachedOlder = false;
      for (const row of data.items) {
        const at = Date.parse(row.paid_at ?? row.created_at ?? '');
        if (!Number.isNaN(at) && at >= now - 24 * 3_600_000) {
          totals[row.currency] = (totals[row.currency] ?? 0) + row.amount;
        } else if (!Number.isNaN(at)) {
          reachedOlder = true;
        }
      }
      if (reachedOlder || page >= data.meta.last_page) {
        return { data: { totals, partial: false }, error: null };
      }
    }
    return { data: { totals, partial: true }, error: null };
  }

  detail(id: string): Promise<OpsResult<PaymentDetail>> {
    return runOps(this.http.get<{ data: PaymentDetail }>(`${this.base}/${id}`), (body) => body.data);
  }

  refresh(id: string): Promise<OpsResult<PaymentDetail>> {
    return runOps(this.http.post<{ data: PaymentDetail }>(`${this.base}/${id}/refresh`, {}), (body) => body.data);
  }

  refund(id: string): Promise<OpsResult<PaymentDetail>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: PaymentDetail }>(`${this.base}/${id}/refund`, {}), (body) => body.data));
  }

  test(input: PaymentTestInput, exponents: Record<string, number> | undefined): Promise<OpsResult<PaymentDetail>> {
    const body = {
      provider: input.provider,
      amount: toMinor(input.amount, input.currency, exponents),
      currency: input.currency,
      phone: input.phone.trim() === '' ? null : input.phone.trim()
    };
    return this.reauth.run(() => runOps(this.http.post<{ data: PaymentDetail }>(`${this.base}/test`, body), (res) => res.data));
  }
}
