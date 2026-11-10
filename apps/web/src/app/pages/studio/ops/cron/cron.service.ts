import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { LaravelPage, OPS_API_URL, OpsPage, OpsResult, runOps, toPage, toParams } from '../ops-http';

export type CronJobType = 'command' | 'job';
export const CRON_RUN_STATUSES = ['running', 'succeeded', 'failed'] as const;
export type CronRunStatus = (typeof CRON_RUN_STATUSES)[number] | string;

/** A scheduled job (`SupabaseLaravel\Cron\Http\Resources\CronJobResource`). */
export interface CronJob {
  id: number;
  name: string;
  description: string | null;
  schedule: string;
  timezone: string | null;
  type: CronJobType;
  target: string;
  arguments: Record<string, unknown> | unknown[] | null;
  active: boolean;
  last_run_at: string | null;
  last_status: CronRunStatus | null;
  last_output: string | null;
  next_run_at: string | null;
  created_by: number | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface CronJobInput {
  name: string;
  description?: string | null;
  schedule: string;
  timezone?: string | null;
  type: CronJobType;
  target: string;
  arguments?: Record<string, unknown> | null;
  active?: boolean;
}

export interface CronJobRun {
  id: number;
  cron_job_id: number;
  status: CronRunStatus;
  trigger: string;
  started_at: string;
  finished_at: string | null;
  duration_ms: number | null;
  exit_code: number | null;
  output: string | null;
  error: string | null;
}

export interface CronAllowList {
  commands: string[];
  jobs: string[];
}

export interface CronPreview {
  schedule: string;
  timezone: string;
  /** ISO 8601, UTC, oldest first. */
  next_runs: string[];
}

export interface CronJobFilters {
  active?: boolean | null;
  type?: CronJobType | null;
  last_status?: string | null;
  search?: string | null;
  page?: number;
  per_page?: number;
}

export interface CronRunFilters {
  status?: string | null;
  from?: string | null;
  to?: string | null;
  page?: number;
  per_page?: number;
}

/**
 * Five fields (minute hour day month weekday) or a macro (`@daily`...):
 * the cheap client-side check before the API explains the expression.
 */
export const CRON_EXPRESSION_PATTERN =
  /^(@(yearly|annually|monthly|weekly|daily|midnight|hourly)|(\S+\s+){4}\S+)$/i;

export function looksLikeCronExpression(value: string | null | undefined): boolean {
  return CRON_EXPRESSION_PATTERN.test((value ?? '').trim());
}

/**
 * An ISO date-time written in an IANA timezone ("mar. 11 nov. 2026, 02:30").
 * Falls back to the browser's timezone when the name is unknown to it.
 */
export function formatInTimezone(iso: string, timezone: string | null, locale?: string): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return iso;
  }
  const options: Intl.DateTimeFormatOptions = {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23'
  };
  try {
    return new Intl.DateTimeFormat(locale || undefined, { ...options, timeZone: timezone ?? undefined }).format(date);
  } catch {
    return new Intl.DateTimeFormat(undefined, options).format(date);
  }
}

/**
 * /api/cron (packages/cron, the pg_cron equivalent of Supabase Cron,
 * https://supabase.com/docs/guides/cron): jobs, allow list, run now, runs
 * and the preview of an expression. Administrators only.
 */
@Injectable({ providedIn: 'root' })
export class CronService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/cron`;

  list(filters: CronJobFilters = {}): Promise<OpsResult<OpsPage<CronJob>>> {
    return runOps(
      this.http.get<LaravelPage<CronJob>>(`${this.url}/jobs`, { params: toParams({ ...filters }) }),
      toPage
    );
  }

  create(input: CronJobInput): Promise<OpsResult<CronJob>> {
    return runOps(this.http.post<{ data: CronJob }>(`${this.url}/jobs`, input), (body) => body.data);
  }

  update(id: number, input: Partial<CronJobInput>): Promise<OpsResult<CronJob>> {
    return runOps(this.http.put<{ data: CronJob }>(`${this.url}/jobs/${id}`, input), (body) => body.data);
  }

  remove(id: number): Promise<OpsResult<true>> {
    return runOps(this.http.delete<unknown>(`${this.url}/jobs/${id}`), () => true as const);
  }

  /** Run now, outside the schedule: queued, the run shows up in `runs()`. */
  runNow(id: number): Promise<OpsResult<CronJob>> {
    return runOps(this.http.post<{ data: CronJob }>(`${this.url}/jobs/${id}/run`, {}), (body) => body.data);
  }

  runs(id: number, filters: CronRunFilters = {}): Promise<OpsResult<OpsPage<CronJobRun>>> {
    return runOps(
      this.http.get<LaravelPage<CronJobRun>>(`${this.url}/jobs/${id}/runs`, { params: toParams({ ...filters }) }),
      toPage
    );
  }

  allowList(): Promise<OpsResult<CronAllowList>> {
    return runOps(this.http.get<CronAllowList>(`${this.url}/allow-list`));
  }

  /** The next runs of an expression, computed by the API (nothing is stored). */
  preview(schedule: string, timezone?: string | null, count = 5): Promise<OpsResult<CronPreview>> {
    const body: Record<string, unknown> = { schedule: schedule.trim(), count };
    if (timezone) {
      body['timezone'] = timezone;
    }
    return runOps(this.http.post<{ data: CronPreview }>(`${this.url}/preview`, body), (answer) => answer.data);
  }
}
