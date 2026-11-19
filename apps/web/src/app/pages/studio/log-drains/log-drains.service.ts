import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type LogDrainType = 'http' | 'loki' | 'sentry' | 's3';
export type LogDrainSource = 'application' | 'activity' | 'auth';
export type LogLevel = 'debug' | 'info' | 'notice' | 'warning' | 'error' | 'critical' | 'alert' | 'emergency';
export type LokiAuth = 'none' | 'basic' | 'bearer';

export const LOG_DRAIN_TYPES: readonly LogDrainType[] = ['http', 'loki', 'sentry', 's3'];
export const LOG_DRAIN_SOURCES: readonly LogDrainSource[] = ['application', 'activity', 'auth'];
export const LOG_LEVELS: readonly LogLevel[] = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
/** Sentry only takes errors. */
export const SENTRY_LEVELS: readonly LogLevel[] = ['error', 'critical', 'alert', 'emergency'];

/** The names of the secrets of each type: written, never read back. */
export const SECRET_NAMES: Record<LogDrainType, readonly string[]> = {
  http: ['header_value'],
  loki: ['password', 'token'],
  sentry: ['dsn'],
  s3: ['key', 'secret']
};

export type DrainState = 'disabled' | 'idle' | 'ok' | 'failing';

/** What is not secret. Keys depend on the type (see the API request). */
export interface LogDrainSettings {
  url?: string;
  header_name?: string;
  auth?: LokiAuth;
  username?: string;
  tenant_id?: string;
  endpoint?: string;
  region?: string;
  bucket?: string;
  path_style?: boolean;
}

export interface LogDrainStatus {
  state: DrainState;
  last_attempt_at: string | null;
  last_success_at: string | null;
  next_attempt_at: string | null;
  last_error: string | null;
  consecutive_failures: number;
  delivered_total: number;
  dropped_total: number;
  backlog: number;
}

export interface LogDrain {
  id: number;
  name: string;
  type: LogDrainType;
  enabled: boolean;
  sources: LogDrainSource[];
  min_level: LogLevel;
  settings: LogDrainSettings;
  /** Names of the secrets that are set: the values are never sent by the API. */
  secrets_configured: string[];
  status: LogDrainStatus;
  created_at: string | null;
  updated_at: string | null;
}

export interface LogDrainsMeta {
  enabled: boolean;
  types: LogDrainType[];
  sources: LogDrainSource[];
  levels: LogLevel[];
  allow_private_networks: boolean;
  buffer: { events: number; max: number; newest_id: number };
}

export interface LogDrainsList {
  items: LogDrain[];
  meta: LogDrainsMeta;
}

/** Body of a creation; on an update every field is optional and the type is left out. */
export interface LogDrainInput {
  name: string;
  type: LogDrainType;
  enabled: boolean;
  sources: LogDrainSource[];
  min_level: LogLevel;
  settings: LogDrainSettings;
  /** Only the secrets typed: an empty one keeps the stored value. */
  secrets: Record<string, string>;
}

export type LogDrainChanges = Partial<Omit<LogDrainInput, 'type'>> & { clear_secrets?: string[] };

export interface TestResult {
  ok: boolean;
  message: string;
}

/** Tone of the state pill. */
export function drainTone(state: DrainState): string {
  return state === 'ok' ? 'sp-pill--ok' : state === 'failing' ? 'sp-pill--danger' : '';
}

/** The place a drain ships to, for the list (no secret in it). */
export function drainTarget(drain: LogDrain): string {
  const s = drain.settings;
  switch (drain.type) {
    case 's3':
      return `${s.endpoint ? s.endpoint + ' · ' : ''}${s.bucket ?? ''}`;
    case 'sentry':
      return '';
    default:
      return s.url ?? '';
  }
}

/**
 * `/api/studio/log-drains` (administrators): destinations the logs, the
 * activity log and the sign-in audit trail are exported to. The writes and
 * the test need a recent authentication: when the API answers
 * `reauthentication_required` the password is asked once and the call is
 * retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class LogDrainsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/log-drains`;

  list(): Promise<OpsResult<LogDrainsList>> {
    return runOps(this.http.get<{ data: LogDrainsList }>(this.base), (body) => body.data);
  }

  create(input: LogDrainInput): Promise<OpsResult<LogDrain>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: LogDrain }>(this.base, input), (body) => body.data));
  }

  update(id: number, changes: LogDrainChanges): Promise<OpsResult<LogDrain>> {
    return this.reauth.run(() =>
      runOps(this.http.put<{ data: LogDrain }>(`${this.base}/${id}`, changes), (body) => body.data)
    );
  }

  remove(id: number): Promise<OpsResult<null>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/${id}`), () => null));
  }

  /** Sends one test event to the stored destination. */
  test(id: number): Promise<OpsResult<TestResult>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: TestResult }>(`${this.base}/${id}/test`, {}), (body) => body.data)
    );
  }
}
