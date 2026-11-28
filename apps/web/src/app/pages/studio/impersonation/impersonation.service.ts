import { HttpClient, HttpContext } from '@angular/common/http';
import { SILENT_REQUEST } from 'src/app/core/loading/request-loading.interceptor';
import { Injectable, InjectionToken, inject, signal } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** `impersonation` of `GET /api/authenticate`: who the administrator is viewing the application as. */
export interface ImpersonationState {
  active: boolean;
  user: { id: number; first_name: string | null; last_name: string | null; email: string } | null;
  expires_at: string | null;
  started_at: string | null;
}

export interface ImpersonationPerson {
  id: number;
  name: string;
  email: string;
}

/** One row of the history (`GET /api/studio/impersonation?user_id=`). */
export interface ImpersonationRecord {
  id: number;
  user: ImpersonationPerson | null;
  admin: ImpersonationPerson | null;
  reason: string;
  started_at: string;
  expires_at: string;
  ended_at: string | null;
  end_reason: string | null;
  ip: string | null;
}

export const NO_IMPERSONATION: ImpersonationState = { active: false, user: null, expires_at: null, started_at: null };

export const IMPERSONATION_MIN_MINUTES = 1;
export const IMPERSONATION_MAX_MINUTES = 60;
export const IMPERSONATION_DEFAULT_MINUTES = 15;

/**
 * What the page does once a session starts or ends: a full load, so that nothing of the other
 * account (profile, menus, caches) survives in the application. Replaced in specs.
 */
export const IMPERSONATION_RELOAD = new InjectionToken<(url: string) => void>('IMPERSONATION_RELOAD', {
  providedIn: 'root',
  factory: () => (url: string) => window.location.assign(url)
});

/**
 * Studio › Voir en tant que. The administrator keeps his own session: the API runs the requests
 * as the account while the session lasts (App\Services\Impersonation). The state comes from
 * `/api/authenticate`; the API decides everything (expiry, refusals), this only follows.
 */
@Injectable({ providedIn: 'root' })
export class ImpersonationService {
  private readonly http = inject(HttpClient);
  private readonly api = inject(OPS_API_URL);
  private readonly reload = inject(IMPERSONATION_RELOAD);

  readonly state = signal<ImpersonationState>(NO_IMPERSONATION);

  /** Did the last `refresh()` fail? The banner slows its pace down on it. */
  refreshFailed = false;

  /** Reads the state again; returns it. A failed read leaves the last known state. */
  async refresh(): Promise<ImpersonationState> {
    const { data } = await runOps(this.http.get<{ impersonation?: Partial<ImpersonationState> | null }>(`${this.api}/authenticate`, { context: new HttpContext().set(SILENT_REQUEST, true) }));
    this.refreshFailed = !data;
    if (data) {
      const next = data.impersonation?.active ? { ...NO_IMPERSONATION, ...data.impersonation } : NO_IMPERSONATION;
      this.state.set(next);
    }
    return this.state();
  }

  async start(userId: number, reason: string, minutes: number): Promise<OpsResult<{ data: ImpersonationRecord }>> {
    const result = await runOps(this.http.post<{ data: ImpersonationRecord }>(`${this.api}/studio/impersonation`, { user_id: userId, reason, minutes }));
    if (result.data) {
      this.reload('/index');
    }
    return result;
  }

  /** Ends the session; the administrator is back on his own account, on the users list. */
  async end(): Promise<OpsResult<unknown>> {
    const result = await runOps(this.http.delete(`${this.api}/studio/impersonation`));
    if (!result.error || result.error.status === 404) {
      this.state.set(NO_IMPERSONATION);
      this.reload('/index/users');
    }
    return result;
  }

  async history(userId: number): Promise<OpsResult<ImpersonationRecord[]>> {
    return runOps(this.http.get<{ data: ImpersonationRecord[] }>(`${this.api}/studio/impersonation`, { params: { user_id: String(userId) } }), (body) => body.data ?? []);
  }

  /** The reload after a session ended on its own (expiry seen by the banner). */
  leave(): void {
    this.reload('/index/users');
  }
}
