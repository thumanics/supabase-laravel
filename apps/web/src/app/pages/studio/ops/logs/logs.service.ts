import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { DataClient } from 'src/app/core/data-client';
import { CronJobRun, CronService } from '../cron/cron.service';
import { EMPTY_PAGE, OPS_API_URL, OpsError, OpsPage, OpsResult, runOps, toParams } from '../ops-http';
import { DeliveryStatus, WebhookDelivery, WebhooksService } from '../webhooks/webhooks.service';

/** The three journals the page unifies. */
export const LOG_SOURCES = ['activity', 'webhook', 'cron'] as const;
export type LogSource = (typeof LOG_SOURCES)[number];

/** Statuses a source can be filtered by (the activity journal has none). */
export const LOG_STATUSES: Readonly<Record<LogSource, readonly string[]>> = {
  activity: [],
  webhook: ['pending', 'succeeded', 'failed'],
  cron: ['running', 'succeeded', 'failed']
};

/** One line of the unified journal, whatever its source. */
export interface LogEntry {
  source: LogSource;
  id: number;
  /** ISO date-time of the event. */
  at: string;
  /** What happened: description, "INSERT notes", "manual run". */
  title: string;
  /** Event of the activity journal, status of a delivery or of a run. */
  status: string | null;
  /** Who did it (activity journal only). */
  actor: string | null;
  durationMs: number | null;
  /** The row as the API sent it, for the detail dialog. */
  raw: ActivityLogRow | WebhookDelivery | CronJobRun;
}

/** A row of GET /api/activity-logs (`ActivityLogResource`). */
export interface ActivityLogRow {
  id: number;
  log_name: string | null;
  description: string;
  event: string | null;
  subject_id: number | null;
  subject_type: string | null;
  causer_id: number | null;
  /** First name of the author (the resource names it `causer_type`). */
  causer_type: string | null;
  properties: unknown;
  created_at: string;
  updated_at: string;
}

interface ActivityLogResponse {
  data: ActivityLogRow[];
  pagination?: { total?: number; per_page?: number; current_page?: number };
}

export interface LogFilters {
  source: LogSource;
  /** Webhook or scheduled job whose history is read (webhook / cron sources). */
  parentId?: number | null;
  /** ISO date-times. */
  from?: string | null;
  to?: string | null;
  /** Author (activity journal, administrators only). */
  userId?: number | null;
  /** Event name (activity) or status (webhook, cron). */
  status?: string | null;
  search?: string | null;
  page?: number;
  perPage?: number;
}

export interface LogUser {
  id: number;
  name: string;
  email: string | null;
}

export function activityEntry(row: ActivityLogRow): LogEntry {
  return {
    source: 'activity',
    id: row.id,
    at: row.created_at,
    title: row.description,
    status: row.event,
    actor: row.causer_type,
    durationMs: null,
    raw: row
  };
}

export function deliveryEntry(row: WebhookDelivery): LogEntry {
  return {
    source: 'webhook',
    id: row.id,
    at: row.created_at,
    title: `${row.type} ${row.table}${row.response_status === null ? '' : ` → HTTP ${row.response_status}`}`,
    status: row.status,
    actor: null,
    durationMs: row.duration_ms,
    raw: row
  };
}

export function runEntry(row: CronJobRun): LogEntry {
  return {
    source: 'cron',
    id: row.id,
    at: row.started_at,
    title: row.error ?? row.trigger,
    status: row.status,
    actor: null,
    durationMs: row.duration_ms,
    raw: row
  };
}

function mapPage<T>(result: OpsResult<OpsPage<T>>, map: (row: T) => LogEntry): OpsResult<OpsPage<LogEntry>> {
  return result.data === null
    ? { data: null, error: result.error }
    : { data: { ...result.data, items: result.data.items.map(map) }, error: null };
}

/**
 * The unified journal of the studio: the activity log
 * (GET /api/activity-logs), the deliveries of a webhook and the runs of a
 * scheduled job, read page by page with the same filters and mapped to one
 * `LogEntry` shape.
 */
@Injectable({ providedIn: 'root' })
export class LogsService {
  private readonly http = inject(HttpClient);
  private readonly api = inject(OPS_API_URL);
  private readonly data = inject(DataClient);
  private readonly webhooks = inject(WebhooksService);
  private readonly cron = inject(CronService);

  async list(filters: LogFilters): Promise<OpsResult<OpsPage<LogEntry>>> {
    const page = filters.page ?? 1;
    const perPage = filters.perPage ?? 25;

    switch (filters.source) {
      case 'activity':
        return this.activity(filters, page, perPage);
      case 'webhook':
        if (!filters.parentId) {
          return { data: EMPTY_PAGE, error: null };
        }
        return mapPage(
          await this.webhooks.deliveries(filters.parentId, {
            status: (filters.status as DeliveryStatus | null | undefined) ?? null,
            from: filters.from,
            to: filters.to,
            page,
            per_page: perPage
          }),
          deliveryEntry
        );
      case 'cron':
        if (!filters.parentId) {
          return { data: EMPTY_PAGE, error: null };
        }
        return mapPage(
          await this.cron.runs(filters.parentId, {
            status: filters.status,
            from: filters.from,
            to: filters.to,
            page,
            per_page: perPage
          }),
          runEntry
        );
    }
  }

  /** The accounts offered by the "user" filter, read through /rest/v1 (RLS). */
  async users(): Promise<OpsResult<LogUser[]>> {
    const { data, error } = await firstValueFrom(
      this.data.from('users').select('id,first_name,last_name,email').order('first_name').limit(200)
    );
    if (error) {
      return { data: null, error: new OpsError(error.message, 0, error.code) };
    }
    return {
      data: (data ?? []).map((user) => ({
        id: user.id,
        name: `${user.first_name} ${user.last_name}`.trim(),
        email: user.email
      })),
      error: null
    };
  }

  private activity(filters: LogFilters, page: number, perPage: number): Promise<OpsResult<OpsPage<LogEntry>>> {
    // The API applies the period only when both bounds are given.
    const from = filters.from ?? (filters.to ? '1970-01-01T00:00:00.000Z' : null);
    const to = filters.to ?? (filters.from ? new Date().toISOString() : null);

    return runOps(
      this.http.get<ActivityLogResponse>(`${this.api}/activity-logs`, {
        params: toParams({
          page,
          per_page: perPage,
          date_debut: from,
          date_fin: to,
          causer_id: filters.userId,
          event: filters.status,
          search: filters.search
        })
      }),
      (body) => ({
        items: (body.data ?? []).map(activityEntry),
        total: body.pagination?.total ?? body.data?.length ?? 0,
        page: body.pagination?.current_page ?? page,
        perPage: body.pagination?.per_page ?? perPage
      })
    );
  }
}
