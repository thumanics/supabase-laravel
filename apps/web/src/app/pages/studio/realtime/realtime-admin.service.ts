import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export const REALTIME_EVENTS = ['insert', 'update', 'delete'] as const;
export type RealtimeEvent = (typeof REALTIME_EVENTS)[number];
export type RealtimeVisibility = 'row' | 'table';

/** A published table (`PublicationResource` of packages/realtime). */
export interface RealtimePublication {
  table: string;
  events: RealtimeEvent[];
  visibility: RealtimeVisibility;
  /** Columns the outbox never stores. */
  hidden: string[];
  /** `config` = declared in config/realtime.php (read-only), `database` = created here. */
  source: 'config' | 'database';
  read_only: boolean;
  table_exists: boolean;
  /** Events the installed trigger captures; null when there is no trigger. */
  trigger_events: RealtimeEvent[] | null;
  /** Distinct users with a live subscription to the table. */
  subscribers: number;
}

export interface RealtimePublications {
  items: RealtimePublication[];
  enabled: boolean;
  /** Tables that can still be published. */
  publishable: string[];
  /** Rooms the default authorizer admits (names or `*` patterns). */
  rooms: string[];
}

export interface RealtimePublicationInput {
  table: string;
  events: RealtimeEvent[];
  visibility: RealtimeVisibility;
  hidden: string[];
}

export interface OutboxFailure {
  id: number;
  table: string;
  operation: string;
  attempts: number;
  /** Left aside after `max_attempts`. */
  abandoned: boolean;
  last_error: string;
  created_at: string;
}

export interface OutboxStats {
  pending: number;
  failed: number;
  published: number;
  oldest_pending_at: string | null;
  max_attempts: number;
  failures: OutboxFailure[];
  /** Messages sent with realtime.send(), kept for the replay (counters only). */
  broadcasts?: BroadcastStats;
}

export interface BroadcastStats {
  stored: number;
  pending: number;
  failed: number;
  retention_days: number;
  max_replay_limit: number;
}

/** `GET /api/studio/realtime-key`: what a stock supabase-js client needs. */
export interface RealtimeKey {
  /** False while the project has no tenant or the realtime server has no secret. */
  enabled: boolean;
  tenant: string | null;
  anon_key: string | null;
  api_url: string;
  websocket_url: string;
}

interface PublicationsBody {
  data: RealtimePublication[];
  meta?: { enabled?: boolean; publishable?: string[]; rooms?: string[] };
}

/**
 * /realtime/v1/admin (packages/realtime): the published tables, the
 * equivalent of the `supabase_realtime` publication
 * (https://supabase.com/docs/guides/realtime/postgres-changes), and the
 * state of the outbox. Administrators only.
 */
@Injectable({ providedIn: 'root' })
export class RealtimeAdminService {
  private readonly http = inject(HttpClient);
  private readonly apiUrl = inject(OPS_API_URL);
  private readonly url = `${this.apiUrl.replace(/\/api$/, '')}/realtime/v1/admin`;

  publications(): Promise<OpsResult<RealtimePublications>> {
    return runOps(this.http.get<PublicationsBody>(`${this.url}/publications`), (body) => ({
      items: Array.isArray(body.data) ? body.data : [],
      enabled: body.meta?.enabled ?? true,
      publishable: body.meta?.publishable ?? [],
      rooms: body.meta?.rooms ?? []
    }));
  }

  publish(input: RealtimePublicationInput): Promise<OpsResult<RealtimePublication>> {
    return runOps(
      this.http.post<{ data: RealtimePublication }>(`${this.url}/publications`, input),
      (body) => body.data
    );
  }

  unpublish(table: string): Promise<OpsResult<true>> {
    return runOps(
      this.http.delete<unknown>(`${this.url}/publications/${encodeURIComponent(table)}`),
      () => true as const
    );
  }

  key(): Promise<OpsResult<RealtimeKey>> {
    return runOps(this.http.get<{ data: RealtimeKey }>(`${this.apiUrl}/studio/realtime-key`), (body) => body.data);
  }

  outbox(): Promise<OpsResult<OutboxStats>> {
    return runOps(this.http.get<{ data: OutboxStats }>(`${this.url}/outbox/stats`), (body) => body.data);
  }
}

/** "a, b ,c" → ['a', 'b', 'c'] (no empty name, no duplicate). */
export function parseColumns(value: string | null | undefined): string[] {
  const names = (value ?? '')
    .split(',')
    .map((name) => name.trim())
    .filter((name) => name !== '');
  return [...new Set(names)];
}
