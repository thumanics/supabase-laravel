import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { map } from 'rxjs/operators';
import { environment } from 'src/environments/environment';

/** Periods `GET /api/admin/dashboard` accepts for its daily series. */
export const DASHBOARD_PERIODS = [7, 30] as const;
export type DashboardPeriod = (typeof DASHBOARD_PERIODS)[number];

export type ServiceStatus = 'ok' | 'down' | 'disabled';
export type ServiceKey = 'database' | 'storage' | 'realtime' | 'queue' | 'mail';

export interface DashboardStats {
  users: number;
  exposed_tables: number;
  buckets: number;
  objects: number;
  /** Over the last seven days, whatever the period. */
  failed_jobs: number;
}

export interface DashboardLoginDay {
  /** `YYYY-MM-DD`. */
  date: string;
  count: number;
}

export interface DashboardService {
  key: ServiceKey;
  status: ServiceStatus;
  /** Driver or version, e.g. `PostgreSQL 17.6`. */
  detail: string | null;
}

export interface DashboardActivity {
  id: number;
  event: string | null;
  description: string;
  subject: string | null;
  causer: string | null;
  created_at: string | null;
}

/** Mirror of App\Http\Resources\DashboardResource. */
export interface DashboardData {
  days: DashboardPeriod;
  stats: DashboardStats;
  logins: DashboardLoginDay[];
  services: DashboardService[];
  recent_activity: DashboardActivity[];
}

/** Client of `GET /api/admin/dashboard` (administrators only). */
@Injectable({ providedIn: 'root' })
export class AdminDashboardService {
  private readonly http = inject(HttpClient);
  private readonly url = `${environment.apiUrl.replace(/\/+$/, '')}/admin/dashboard`;

  load(days: DashboardPeriod): Observable<DashboardData> {
    return this.http
      .get<{ data: DashboardData }>(this.url, {
        params: new HttpParams().set('days', days)
      })
      .pipe(map((response) => response.data));
  }
}
