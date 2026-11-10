import { HttpErrorResponse, HttpParams } from '@angular/common/http';
import { InjectionToken } from '@angular/core';
import { EmptyError, Observable, firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';

/**
 * Shared plumbing of the studio "ops" services (auth settings, journal,
 * jobs, cron, webhooks). No core client covers these admin endpoints, so
 * each service talks to them with HttpClient (interceptors: cookie session,
 * CSRF) and, like the core clients, resolves to `{ data, error }` instead
 * of throwing.
 */
export const OPS_API_URL = new InjectionToken<string>('OPS_API_URL', {
  providedIn: 'root',
  factory: () => environment.apiUrl.replace(/\/+$/, '')
});

export class OpsError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string,
    /** Laravel validation messages, keyed by field. */
    readonly details: Record<string, string[]> | null = null
  ) {
    super(message);
    this.name = 'OpsError';
  }
}

export interface OpsResult<T> {
  data: T | null;
  error: OpsError | null;
}

/** One page of a Laravel paginated resource collection. */
export interface OpsPage<T> {
  items: T[];
  total: number;
  page: number;
  perPage: number;
}

/** `{data: [...], meta: {...}}` as `JsonResource::collection(paginate())` answers. */
export interface LaravelPage<T> {
  data: T[];
  meta?: { total?: number; current_page?: number; per_page?: number };
}

export const EMPTY_PAGE: OpsPage<never> = { items: [], total: 0, page: 1, perPage: 25 };

interface ErrorBody {
  message?: unknown;
  code?: unknown;
  error?: unknown;
  errors?: unknown;
  reauthentication_required?: unknown;
}

function isFieldErrors(value: unknown): value is Record<string, string[]> {
  return (
    typeof value === 'object' &&
    value !== null &&
    Object.values(value).every((messages) => Array.isArray(messages))
  );
}

/**
 * One error shape for every answer: `{message, code}` (packages/auth),
 * `{error, message}` (packages/cron), `{message, errors}` (validation).
 */
export function toOpsError(error: unknown): OpsError {
  if (error instanceof OpsError) {
    return error;
  }
  if (error instanceof EmptyError) {
    // The error interceptor swallowed the response (expired session).
    return new OpsError('The session is no longer usable.', 401, 'session_expired');
  }
  if (!(error instanceof HttpErrorResponse)) {
    return new OpsError(String(error), 0, 'unknown');
  }

  const body: ErrorBody =
    typeof error.error === 'object' && error.error !== null ? (error.error as ErrorBody) : {};
  const details = isFieldErrors(body.errors) ? body.errors : null;
  const message = typeof body.message === 'string' && body.message !== '' ? body.message : error.message;

  let code = 'http_error';
  if (typeof body.code === 'string' && body.code !== '') {
    code = body.code;
  } else if (typeof body.error === 'string' && body.error !== '') {
    code = body.error;
  } else if (error.status === 403 && body.reauthentication_required === true) {
    // `auth.reauth`: the action needs the password (or a factor) proven recently.
    code = 'reauthentication_required';
  } else if (error.status === 422 && details !== null) {
    code = 'validation_failed';
  } else if (error.status === 403) {
    code = 'forbidden';
  } else if (error.status === 409) {
    code = 'conflict';
  } else if (error.status === 0) {
    code = 'network_error';
  }

  return new OpsError(message, error.status, code, details);
}

/** Resolve an HTTP call to `{ data, error }`; never rejects. */
export async function runOps<T, R = T>(
  request: Observable<T>,
  map?: (value: T) => R
): Promise<OpsResult<R>> {
  try {
    const value = await firstValueFrom(request);
    return { data: map ? map(value) : (value as unknown as R), error: null };
  } catch (error) {
    return { data: null, error: toOpsError(error) };
  }
}

/** Query string from a filter object: empty, null and undefined values are left out. */
export function toParams(
  filters: Readonly<Record<string, string | number | boolean | null | undefined>>
): HttpParams {
  let params = new HttpParams();
  for (const [key, value] of Object.entries(filters)) {
    if (value === null || value === undefined || value === '') {
      continue;
    }
    params = params.set(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
  }
  return params;
}

export function toPage<T>(body: LaravelPage<T>): OpsPage<T> {
  const items = Array.isArray(body.data) ? body.data : [];
  return {
    items,
    total: body.meta?.total ?? items.length,
    page: body.meta?.current_page ?? 1,
    perPage: body.meta?.per_page ?? items.length
  };
}

/** ISO date-time of a date picker value (start or end of the day), or null. */
export function dayBoundary(value: unknown, end = false): string | null {
  if (value === null || value === undefined || value === '') {
    return null;
  }
  const source =
    typeof value === 'object' && typeof (value as { toDate?: unknown }).toDate === 'function'
      ? (value as { toDate: () => Date }).toDate()
      : value;
  const date = new Date(source as string | number | Date);
  if (Number.isNaN(date.getTime())) {
    return null;
  }
  if (end) {
    date.setHours(23, 59, 59, 999);
  } else {
    date.setHours(0, 0, 0, 0);
  }
  return date.toISOString();
}

const STATUS_TONES: Readonly<Record<string, string>> = {
  succeeded: 'bg-green-100 text-green-800',
  finished: 'bg-green-100 text-green-800',
  failed: 'bg-red-100 text-red-800',
  pending: 'bg-amber-100 text-amber-800',
  queued: 'bg-amber-100 text-amber-800',
  retrying: 'bg-amber-100 text-amber-800',
  running: 'bg-blue-100 text-blue-800',
  executing: 'bg-blue-100 text-blue-800'
};

/** Tailwind classes of a status badge (grey for an unknown status). */
export function statusTone(status: string | null | undefined): string {
  return STATUS_TONES[status ?? ''] ?? 'bg-gray-100 text-gray-700';
}

/** Last segment of a class name: `App\Jobs\SendReport` → `SendReport`. */
export function shortClass(name: string | null | undefined): string {
  const value = name ?? '';
  return value.slice(value.lastIndexOf('\\') + 1) || '—';
}

/** "1.2 s" / "340 ms" / "—". */
export function formatDuration(ms: number | null | undefined): string {
  if (ms === null || ms === undefined) {
    return '—';
  }
  if (ms < 1000) {
    return `${ms} ms`;
  }
  if (ms < 60_000) {
    return `${(ms / 1000).toFixed(1)} s`;
  }
  return `${Math.floor(ms / 60_000)} min ${Math.round((ms % 60_000) / 1000)} s`;
}

/** `trackBy` of the tables: a reloaded page keeps the rows whose id did not change. */
export function trackById(_index: number, row: { id: number }): number {
  return row.id;
}
