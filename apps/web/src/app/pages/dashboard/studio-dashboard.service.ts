import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { map } from 'rxjs/operators';
import { environment } from 'src/environments/environment';

/** Periods `GET /api/studio/dashboard` accepts. */
export type StudioPeriod = '24h' | '7d' | '30d';

/** A block the API could not compute: the rest of the answer is intact. */
export interface BlockUnavailable {
  available: false;
}

export type Block<T> = (T & { available: true }) | BlockUnavailable;

export type FeatureState = 'all' | 'admins' | 'off';

export interface AlertsBlock {
  rules: number;
  firing: number;
  pending: number;
  most_severe: { name: string; severity: 'info' | 'warning' | 'critical'; since: string | null } | null;
}

export interface TrafficBlock {
  enabled: boolean;
  /** The traffic report keeps 24 h and 7 d: a 30 d period is read over 7 d. */
  covers: '24h' | '7d';
  requests: number;
  error_rate_5xx: number;
  p95_ms: number | null;
  series: number[];
}

export interface PaymentsBlock {
  collected: { currency: string; amount: number; payments: number; exponent: number }[];
  total: number;
  success_rate: number | null;
  pending: number;
}

export interface AccountingBlock {
  drafts: number;
  last_closed_period: {
    year: number | null;
    number: number;
    starts_on: string;
    ends_on: string;
    closed_at: string | null;
  } | null;
}

export interface SmsBlock {
  sent: number;
  delivered: number;
  failed: number;
  queued: number;
  gateways: { name: string; reachable: boolean | null; device_online: boolean | null }[];
  gateway_offline_minutes: number | null;
}

export interface BackupsBlock {
  last_at: string | null;
  age_hours: number | null;
  stale: boolean;
  threshold_hours: number;
}

export interface AdvisorBlock {
  cached: boolean;
  critical: number | null;
  warning: number | null;
  info: number | null;
  checked_at: string | null;
}

export interface DatabaseBlock {
  size_bytes: number;
  connections: number;
  max_connections: number;
  connections_percent: number | null;
}

export interface SyncBlock {
  accounts: number;
  mutations: number;
  rejected: number;
}

export interface MaintenanceBlock {
  active: boolean;
  pending: boolean;
  until: string | null;
  scheduled_at: string | null;
}

/** Mirror of App\Actions\Dashboard\BuildStudioDashboard: a block is absent when its brick is off. */
export interface StudioDashboard {
  period: StudioPeriod;
  generated_at: string;
  features: Record<string, FeatureState>;
  alerts?: Block<AlertsBlock>;
  traffic?: Block<TrafficBlock>;
  payments?: Block<PaymentsBlock>;
  accounting?: Block<AccountingBlock>;
  sms?: Block<SmsBlock>;
  backups?: Block<BackupsBlock>;
  advisor?: Block<AdvisorBlock>;
  database?: Block<DatabaseBlock>;
  sync?: Block<SyncBlock>;
  maintenance?: Block<MaintenanceBlock>;
}

/** Client of `GET /api/studio/dashboard` (administrators only). */
@Injectable({ providedIn: 'root' })
export class StudioDashboardService {
  private readonly http = inject(HttpClient);
  private readonly url = `${environment.apiUrl.replace(/\/+$/, '')}/studio/dashboard`;

  load(period: StudioPeriod): Observable<StudioDashboard> {
    return this.http
      .get<{ data: StudioDashboard }>(this.url, { params: new HttpParams().set('period', period) })
      .pipe(map((response) => response.data));
  }
}
