import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps, toParams } from '../ops/ops-http';

/** Which sessions the list keeps (a filter of the page, asked of the API). */
export type SessionFilter = 'all' | 'active' | 'idle_in_transaction' | 'blocked';

export const SESSION_FILTERS: readonly SessionFilter[] = ['all', 'active', 'idle_in_transaction', 'blocked'];

/** Why a session may not be stopped from here (the API decides, the page only says it). */
export type ProtectedReason =
  | 'own_backend'
  | 'non_client_backend'
  | 'protected_application'
  | 'protected_role'
  | 'superuser';

export type ConnectionAction = 'cancel' | 'terminate';

/** One row of pg_stat_activity. */
export interface ConnectionItem {
  pid: number;
  user: string | null;
  application_name: string | null;
  client_addr: string | null;
  state: string | null;
  wait_event_type: string | null;
  wait_event: string | null;
  backend_type: string | null;
  query_start: string | null;
  /** Seconds since the query started. */
  query_seconds: number | null;
  /** Seconds since the state last changed. */
  state_seconds: number | null;
  xact_seconds: number | null;
  /** At most 2000 characters. */
  query: string | null;
  blocked: boolean;
  blocked_by: number[];
  ssl: boolean | null;
  ssl_version: string | null;
  is_self: boolean;
  is_superuser: boolean;
  protected_reason: ProtectedReason | null;
}

export interface ConnectionsSummary {
  total: number;
  active: number;
  idle: number;
  idle_in_transaction: number;
  waiting: number;
  max_connections: number;
  usage_percent: number | null;
  longest_transaction_seconds: number | null;
}

/** Why the sessions could not be read: a short code, never the message of the driver. */
export type ConnectionsReason = 'insufficient_privilege' | 'timeout' | 'unsupported' | 'unreachable' | 'error';

export interface ConnectionsReport {
  available: boolean;
  reason: ConnectionsReason | null;
  checked_at: string;
  summary: ConnectionsSummary | null;
  /** application_name of the sessions, for the filter. */
  applications: string[];
  items: ConnectionItem[];
  meta?: { allow_superuser_kill: boolean; max_rows: number };
}

export interface SignalResult {
  pid: number;
  action: ConnectionAction;
  signalled: boolean;
}

/** The query of a session, shortened for a cell. */
export function shortQuery(query: string | null | undefined, max = 160): string {
  const text = (query ?? '').replace(/\s+/g, ' ').trim();
  return text.length > max ? `${text.slice(0, max)}…` : text;
}

/** Tone of the state pill: idle in a transaction holds locks, so it is the one to look at. */
export function stateTone(state: string | null | undefined): string {
  if (state === 'active') {
    return 'sp-pill--ok';
  }
  if (state?.startsWith('idle in transaction')) {
    return 'sp-pill--warn';
  }
  return '';
}

/** Tone of the usage of max_connections: amber from 70 %, red from 90 %. */
export function usageTone(percent: number | null | undefined): string {
  if (percent === null || percent === undefined) {
    return '';
  }
  return percent >= 90 ? 'sp-pill--danger' : percent >= 70 ? 'sp-pill--warn' : 'sp-pill--ok';
}

/**
 * `/api/studio/connections` (administrators): the sessions of the database
 * and the two actions on one of them. Each action needs a recent
 * authentication: when the API answers `reauthentication_required` the
 * password is asked once and the action is retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class ConnectionsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/connections`;

  list(filter: SessionFilter = 'all', application = ''): Promise<OpsResult<ConnectionsReport>> {
    const params = toParams({ state: filter === 'all' ? null : filter, application });
    return runOps(this.http.get<{ data: ConnectionsReport }>(this.base, { params }), (body) => body.data);
  }

  /** Stops the running query; the connection stays. */
  cancel(pid: number): Promise<OpsResult<SignalResult>> {
    return this.signal(pid, 'cancel');
  }

  /** Closes the connection. */
  terminate(pid: number): Promise<OpsResult<SignalResult>> {
    return this.signal(pid, 'terminate');
  }

  private signal(pid: number, action: ConnectionAction): Promise<OpsResult<SignalResult>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: SignalResult }>(`${this.base}/${pid}/${action}`, {}), (body) => body.data)
    );
  }
}
