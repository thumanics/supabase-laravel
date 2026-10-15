import {
  HttpClient,
  HttpErrorResponse,
  HttpHeaders,
  HttpResponse
} from '@angular/common/http';
import { Injectable, InjectionToken, inject } from '@angular/core';
import { Observable, catchError, map, of } from 'rxjs';
import { environment } from 'src/environments/environment';
import { parseContentRange } from './query-string';
import { RestQueryBuilder } from './rest-query-builder';
import { RestError, RestRequest, RestResponse } from './rest-types';

/**
 * Base URL of the Data API. Defaults to the API origin of
 * `environment.apiUrl` (`http://host/api` → `http://host/rest/v1`).
 */
export const DATA_API_URL = new InjectionToken<string>('DATA_API_URL', {
  providedIn: 'root',
  factory: () => `${environment.apiUrl.replace(/\/api\/?$/, '')}/rest/v1`
});

/**
 * Typed client of /rest/v1, mirroring supabase-js:
 *
 * ```ts
 * this.db.from<User>('users')
 *   .select('id,first_name,roles(name)', { count: 'exact' })
 *   .eq('is_blocked', false)
 *   .order('last_name')
 *   .range(0, 9)
 *   .subscribe(({ data, error, count }) => ...);
 * ```
 *
 * Requests go through HttpClient, hence through the app's interceptors
 * (session cookie, XSRF token, language).
 */
@Injectable({ providedIn: 'root' })
export class DataClient {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = inject(DATA_API_URL);

  from<T = Record<string, unknown>>(table: string): RestQueryBuilder<T> {
    return new RestQueryBuilder<T>(table, (request) => this.send(request));
  }

  private send(request: RestRequest): Observable<RestResponse<unknown>> {
    const url = `${this.baseUrl}/${encodeURIComponent(request.table)}${
      request.query ? `?${request.query}` : ''
    }`;

    return this.http
      .request<unknown>(request.method, url, {
        body: request.body,
        headers: new HttpHeaders(request.headers),
        observe: 'response',
        withCredentials: true
      })
      .pipe(
        map(
          (response: HttpResponse<unknown>): RestResponse<unknown> => ({
            data: response.body ?? null,
            error: null,
            count: parseContentRange(response.headers.get('Content-Range')),
            status: response.status
          })
        ),
        catchError((error: HttpErrorResponse) =>
          of<RestResponse<unknown>>({
            data: null,
            error: toRestError(error),
            count: null,
            status: error.status
          })
        )
      );
  }
}

function toRestError(error: HttpErrorResponse): RestError {
  const body: unknown = error.error;
  if (isRestError(body)) {
    return body;
  }
  return {
    code: `PT${error.status}`,
    message: error.message,
    details: null,
    hint: null
  };
}

function isRestError(value: unknown): value is RestError {
  return (
    typeof value === 'object' &&
    value !== null &&
    typeof (value as Record<string, unknown>)['code'] === 'string' &&
    typeof (value as Record<string, unknown>)['message'] === 'string'
  );
}
