import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type SmsStatus = 'queued' | 'sent' | 'delivered' | 'failed';
export type SmsPurpose = 'otp' | 'alert' | 'test' | 'other';

export const SMS_STATUSES: readonly SmsStatus[] = ['queued', 'sent', 'delivered', 'failed'];
export const SMS_PURPOSES: readonly SmsPurpose[] = ['otp', 'alert', 'test', 'other'];

/** One provider, as `GET /api/studio/sms` describes it (App\Services\Sms\SmsHealth). */
export interface SmsProviderStatus {
  name: string;
  configured: boolean;
  /** Place in the order the providers are tried (1 first), null when it is not in the order. */
  position: number | null;
  /** Only asked of the Android gateway: null for the others. */
  reachable: boolean | null;
  /** False when the gateway answers but refuses the credentials. */
  authorized: boolean | null;
  gateway_status: 'pass' | 'warn' | 'fail' | null;
  device_last_seen: string | null;
  device_online: boolean | null;
  last_success_at: string | null;
  last_failure_at: string | null;
  last_error: string | null;
  sent_24h: number;
  delivered_24h: number;
  failed_24h: number;
  /** Percent of the messages judged in the last 24 hours that failed. */
  failure_rate_24h: number | null;
}

export interface SmsOverview {
  checked_at: string;
  providers: SmsProviderStatus[];
  totals: { sent: number; delivered: number; failed: number; queued: number };
  meta: {
    order: string[];
    purposes: SmsPurpose[];
    statuses: SmsStatus[];
    webhook_url: string;
    webhook_configured: boolean;
    retention_days: number;
    global_hourly_cap: number;
    sms_enabled: boolean;
  };
}

/** A row of the log: the number is already masked by the API (`+33*******78`). */
export interface SmsMessageRow {
  id: string;
  provider: string;
  recipient: string;
  purpose: SmsPurpose;
  status: SmsStatus;
  body: string | null;
  error: string | null;
  attempts: number;
  created_at: string | null;
  sent_at: string | null;
  delivered_at: string | null;
  failed_at: string | null;
}

export interface SmsMessagesPage {
  items: SmsMessageRow[];
  meta: { page: number; last_page: number; total: number; per_page: number };
}

export interface SmsFilters {
  status: SmsStatus | '';
  purpose: SmsPurpose | '';
  from: string;
  to: string;
  page: number;
}

export const EMPTY_SMS_FILTERS: SmsFilters = { status: '', purpose: '', from: '', to: '', page: 1 };

export interface SmsTestResult {
  ok: boolean;
  status: SmsStatus;
  provider: string | null;
  error: string | null;
}

export interface SmsWebhookResult {
  events: string[];
  url: string;
  key_generated: boolean;
  key_pushed: boolean;
  /** Only when the phone has to be given the key by hand: shown once, never again. */
  signing_key: string | null;
}

/** Tone of the status pill. */
export function smsStatusTone(status: SmsStatus): string {
  return status === 'delivered' ? 'sp-pill--ok' : status === 'failed' ? 'sp-pill--danger' : status === 'sent' ? 'sp-pill--info' : '';
}

/** Tone of the failure rate: amber from 10 %, red from 30 %. */
export function failureTone(rate: number | null): string {
  return rate === null ? '' : rate >= 30 ? 'sp-pill--danger' : rate >= 10 ? 'sp-pill--warn' : 'sp-pill--ok';
}

/**
 * `/api/studio/sms` (administrators). Sending a test message and registering
 * the webhook need a recent authentication: when the API answers
 * `reauthentication_required` the password is asked once and the call is
 * retried (ReauthService). No number is ever held here but the masked ones.
 */
@Injectable({ providedIn: 'root' })
export class SmsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/sms`;

  overview(fresh = false): Promise<OpsResult<SmsOverview>> {
    const params = fresh ? new HttpParams().set('fresh', '1') : undefined;
    return runOps(this.http.get<{ data: SmsOverview }>(this.base, { params }), (body) => body.data);
  }

  messages(filters: SmsFilters): Promise<OpsResult<SmsMessagesPage>> {
    let params = new HttpParams();
    for (const key of ['status', 'purpose', 'from', 'to'] as const) {
      if (filters[key]) {
        params = params.set(key, filters[key]);
      }
    }
    if (filters.page > 1) {
      params = params.set('page', filters.page);
    }
    return runOps(this.http.get<{ data: SmsMessagesPage }>(`${this.base}/messages`, { params }), (body) => body.data);
  }

  /** Sends a test message to the number typed (international format). */
  sendTest(phone: string): Promise<OpsResult<SmsTestResult>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: SmsTestResult }>(`${this.base}/test`, { phone }), (body) => body.data));
  }

  /** Registers the delivery reports (webhooks) on the Android gateway. */
  registerWebhook(rotate = false): Promise<OpsResult<SmsWebhookResult>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: SmsWebhookResult }>(`${this.base}/webhook/register`, { rotate }), (body) => body.data)
    );
  }
}
