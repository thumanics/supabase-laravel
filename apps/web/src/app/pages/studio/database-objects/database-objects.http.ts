import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsError, OpsResult, runOps, toParams } from '../ops/ops-http';

/** The answer of a list: the rows and what the API says about the screen. */
export interface ObjectsBody<T, M> {
  data: T[];
  meta: M & { writable: boolean };
}

/** What a write answers: the statement that ran. */
export interface StatementResult {
  data: { statement: string };
}

/**
 * The calls of Studio › Database (roles, extensions, functions, triggers):
 * reads are plain, every write needs a recent authentication, so it goes
 * through ReauthService (the password is asked once and the write retried).
 */
@Injectable({ providedIn: 'root' })
export class DatabaseObjectsHttp {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio`;

  list<T, M>(path: string, filters: Record<string, string | number | boolean | null | undefined> = {}): Promise<OpsResult<ObjectsBody<T, M>>> {
    return runOps(this.http.get<ObjectsBody<T, M>>(`${this.base}/${path}`, { params: toParams(filters) }));
  }

  show<T>(path: string): Promise<OpsResult<T>> {
    return runOps(this.http.get<{ data: T }>(`${this.base}/${path}`), (body) => body.data);
  }

  post(path: string, body: unknown): Promise<OpsResult<StatementResult>> {
    return this.reauth.run(() => runOps(this.http.post<StatementResult>(`${this.base}/${path}`, body)));
  }

  put(path: string, body: unknown): Promise<OpsResult<StatementResult>> {
    return this.reauth.run(() => runOps(this.http.put<StatementResult>(`${this.base}/${path}`, body)));
  }

  patch(path: string, body: unknown): Promise<OpsResult<StatementResult>> {
    return this.reauth.run(() => runOps(this.http.patch<StatementResult>(`${this.base}/${path}`, body)));
  }

  delete(path: string): Promise<OpsResult<StatementResult>> {
    return this.reauth.run(() => runOps(this.http.delete<StatementResult>(`${this.base}/${path}`)));
  }
}

/** The text an error is shown with: a refused re-authentication has its own key, the rest says what the API said. */
export function failureText(error: OpsError, translate: (key: string) => string): string {
  if (error.code === 'reauthentication_required') {
    return translate('studio_database.errors.reauthentication_required');
  }
  const fields = error.details ? Object.values(error.details).flat() : [];
  return fields.length > 0 ? fields.join(' ') : error.message;
}
