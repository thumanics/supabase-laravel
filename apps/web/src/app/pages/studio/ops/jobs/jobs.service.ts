import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { LaravelPage, OPS_API_URL, OpsPage, OpsResult, runOps, toPage, toParams } from '../ops-http';

export const JOB_STATUSES = ['queued', 'executing', 'finished', 'failed', 'retrying'] as const;
export type JobStatusName = (typeof JOB_STATUSES)[number];

/** One row of the job history (`App\Http\Resources\JobStatusResource`). */
export interface JobHistoryEntry {
  id: number;
  uuid: string | null;
  job_id: string | null;
  type: string;
  queue: string | null;
  connection: string | null;
  status: JobStatusName;
  attempts: number;
  progress_now: number | null;
  progress_max: number | null;
  started_at: string | null;
  finished_at: string | null;
  duration_ms: number | null;
  error: string | null;
  payload: Record<string, unknown> | null;
  output: unknown;
  user?: { id: number; name: string; email: string } | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface JobHistoryFilters {
  status?: JobStatusName | null;
  queue?: string | null;
  type?: string | null;
  user_id?: number | null;
  from?: string | null;
  to?: string | null;
  page?: number;
  per_page?: number;
}

/** Horizon dashboard, served by the API host next to `/api`. */
export function horizonUrl(apiUrl: string): string {
  return apiUrl.replace(/\/api\/?$/, '') + '/horizon';
}

/** /api/admin/jobs: the history of every queued job (administrators only). */
@Injectable({ providedIn: 'root' })
export class JobsService {
  private readonly http = inject(HttpClient);
  private readonly api = inject(OPS_API_URL);
  private readonly url = `${this.api}/admin/jobs`;

  readonly horizonUrl = horizonUrl(this.api);

  list(filters: JobHistoryFilters = {}): Promise<OpsResult<OpsPage<JobHistoryEntry>>> {
    return runOps(
      this.http.get<LaravelPage<JobHistoryEntry>>(this.url, { params: toParams({ ...filters }) }),
      toPage
    );
  }

  get(id: number): Promise<OpsResult<JobHistoryEntry>> {
    return runOps(this.http.get<{ data: JobHistoryEntry }>(`${this.url}/${id}`), (body) => body.data);
  }

  /** Pushes a failed job back onto its queue (409 when it cannot be retried). */
  retry(id: number): Promise<OpsResult<JobHistoryEntry>> {
    return runOps(
      this.http.post<{ data: JobHistoryEntry }>(`${this.url}/${id}/retry`, {}),
      (body) => body.data
    );
  }
}
