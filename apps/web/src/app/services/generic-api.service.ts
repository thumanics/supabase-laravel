// src/app/services/generic-api.service.ts
import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, map, of, throwError } from 'rxjs';
import { environment } from 'src/environments/environment';
import { ResponseGenericApi } from '../interfaces/responseGenericApi';
import { isOfflineFailure } from '../core/offline/offline-errors';

// Constants for filter keys
const FILTER_KEY_PREFIX = 'filter[';
const FILTER_KEY_ROLES = 'roles';
const FILTER_KEY_ROLE = 'role';
const FILTER_KEY_CATEGORY_ID = 'category_id';
const HTTP_METHOD_PATCH = 'PATCH';
const BATCH_ENDPOINT_SUFFIX = '/batch/';

/**
 * Generic API service for CRUD operations
 * Provides standardized methods for interacting with RESTful APIs
 */
@Injectable({
  providedIn: 'root'
})
export class GenericApiService {
  private readonly http = inject(HttpClient);

  private readonly apiUrl = environment.apiUrl;

  /**
   * Get paginated list of resources with optional filters
   */
  getAll<T>(
    resourcePath: string,
    page: number,
    perPage: number,
    filters: { [key: string]: any } = {}
  ): Observable<ResponseGenericApi<T[]> | null> {
    const url = `${this.apiUrl}/${resourcePath}`;
    // `per_page` is kept for legacy endpoints; `limit` is the Orion convention
    // used by Orion-powered resources (consultancy_listings, scraping_sessions, ...).
    let params = new HttpParams()
      .set('page', page.toString())
      .set('per_page', perPage.toString())
      .set('limit', perPage.toString());

    params = this.applyFilters(params, filters);

    return this.http.get<ResponseGenericApi<T[]>>(url, { params }).pipe(
      map((response) => this.withPagination(response)),
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Orion answers with Laravel's `meta` block, while the shared list
   * (`GenericResourceListComponent`) reads `pagination`. Without this bridge a
   * list silently falls back to `total = data.length`: one page, dead paginator,
   * no error anywhere. Normalising here fixes every Orion-backed screen at once
   * and leaves endpoints that already send `pagination` untouched.
   */
  private withPagination<T>(
    response: ResponseGenericApi<T> | null
  ): ResponseGenericApi<T> | null {
    if (!response || response.pagination) {
      return response;
    }

    const meta = (response as { meta?: Record<string, unknown> }).meta;

    if (!meta || typeof meta !== 'object') {
      return response;
    }

    const { current_page, per_page, total } = meta as {
      current_page?: number;
      per_page?: number;
      total?: number;
    };

    if (current_page === undefined && per_page === undefined && total === undefined) {
      return response;
    }

    return {
      ...response,
      pagination: {
        current_page: Number(current_page ?? 1),
        per_page: Number(per_page ?? 0),
        total: Number(total ?? 0)
      }
    } as ResponseGenericApi<T>;
  }

  /**
   * Get all resources without pagination
   */
  getAlls<T>(resourcePath: string): Observable<ResponseGenericApi<T[]> | null> {
    const url = `${this.apiUrl}/${resourcePath}`;
    const params = new HttpParams();

    return this.http.get<ResponseGenericApi<T[]>>(url, { params }).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Search resources by term with optional filters
   * Uses Laravel Orion search endpoint with filters in request body
   */
  search<T>(
    resourcePath: string,
    term: string,
    filters: { [key: string]: any } = {},
    page: number = 1,
    perPage: number = 15
  ): Observable<ResponseGenericApi<T[]> | null> {
    const url = `${this.apiUrl}/${resourcePath}/search`;

    // Orion paginates POST /search through the query string (?page=&limit=) —
    // the search term + filters travel in the body. Omitting these (the old
    // behaviour) made every filtered tab stick on page 1 at the controller's
    // default limit, so pagination was dead and the page size was wrong.
    const params = new HttpParams()
      .set('page', page.toString())
      .set('limit', perPage.toString());

    // Build Orion-compatible filters array
    const orionFilters: Array<{ field: string; operator: string; value: any }> = [];

    for (const key in filters) {
      if (
        Object.prototype.hasOwnProperty.call(filters, key) &&
        filters[key] !== null &&
        filters[key] !== undefined
      ) {
        orionFilters.push({
          field: key,
          operator: '=',
          value: filters[key]
        });
      }
    }

    // Orion expects filters in the request body for POST /search
    const payload: any = {
      search: {
        value: term ? term.trim() : ''
      }
    };

    // Add filters to payload if any
    if (orionFilters.length > 0) {
      payload.filters = orionFilters;
    }

    return this.http
      .post<ResponseGenericApi<T[]>>(url, payload, { params })
      .pipe(
        map((response) => this.withPagination(response)),
        catchError((err) => {
          // Server unreachable: the list says "not available offline"
          // (an empty answer would read as "there is nothing").
          if (isOfflineFailure(err)) {
            return throwError(() => err);
          }
          return of(null);
        })
      );
  }

  /**
   * Search resources using GET request with search parameter
   * Used for custom endpoints that don't follow Orion's POST /search pattern
   */
  searchViaGet<T>(
    resourcePath: string,
    term: string,
    page: number = 1,
    perPage: number = 15,
    filters: { [key: string]: any } = {}
  ): Observable<ResponseGenericApi<T[]> | null> {
    const url = `${this.apiUrl}/${resourcePath}`;
    let params = new HttpParams()
      .set('page', page.toString())
      .set('per_page', perPage.toString())
      .set('limit', perPage.toString());

    // Add search term if provided
    if (term && term.trim()) {
      params = params.set('search', term.trim());
    }

    // Apply additional filters
    params = this.applyFilters(params, filters);

    return this.http.get<ResponseGenericApi<T[]>>(url, { params }).pipe(
      map((response) => this.withPagination(response)),
      catchError((err) => {
        // Server unreachable: the list says "not available offline"
        // (an empty answer would read as "there is nothing").
        if (isOfflineFailure(err)) {
          return throwError(() => err);
        }
        return of(null);
      })
    );
  }

  /**
   * Create a new resource
   */
  create<T>(
    resourcePath: string,
    data: FormData
  ): Observable<ResponseGenericApi<T> | null> {
    const url = `${this.apiUrl}/${resourcePath}`;
    return this.http.post<ResponseGenericApi<T>>(url, data).pipe(
      catchError((_err) => {
        return of(null);
      })
    );
  }

  /**
   * Update an existing resource
   */
  update<T>(
    resourcePath: string,
    slug: string,
    data: FormData
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    data.append('_method', HTTP_METHOD_PATCH);

    return this.http.post<ResponseGenericApi<T>>(url, data).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Delete a resource by slug
   */
  delete(
    resourcePath: string,
    slug: string
  ): Observable<ResponseGenericApi | null> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    return this.http.delete<ResponseGenericApi>(url).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Delete multiple resources by slugs
   */
  deleteAll(
    resourcePath: string,
    slugs: string[]
  ): Observable<ResponseGenericApi | null> {
    const url = `${this.apiUrl}/${resourcePath}${BATCH_ENDPOINT_SUFFIX}`;
    return this.http
      .delete<ResponseGenericApi>(url, {
        body: { resources: slugs }
      })
      .pipe(
        catchError((err) => {
          return throwError(() => err);
        })
      );
  }

  /**
   * Get a single resource by slug
   */
  getOne<T>(
    resourcePath: string,
    slug: string
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    return this.http.get<ResponseGenericApi<T>>(url).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Update a file for a resource
   */
  updateFile<T>(
    resourcePath: string,
    slug: string,
    data: FormData
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    return this.http.post<ResponseGenericApi<T>>(url, data).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Get all resources (simple response without pagination metadata)
   */
  getAllSimple<T>(resourcePath: string): Observable<T | null> {
    const url = `${this.apiUrl}/${resourcePath}`;
    return this.http.get<T>(url).pipe(
      catchError((err) => {
        return throwError(() => err);
      })
    );
  }

  /**
   * Create a resource with JSON payload
   */
  createJson<T>(
    resourcePath: string,
    data: object
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}`;
    return this.http
      .post<ResponseGenericApi<T>>(url, data)
      .pipe(catchError((err) => throwError(() => err)));
  }

  /**
   * Update a resource with JSON payload
   */
  updateJson<T>(
    resourcePath: string,
    slug: string,
    data: object
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    return this.http
      .put<ResponseGenericApi<T>>(url, data)
      .pipe(catchError((err) => throwError(() => err)));
  }

  /**
   * Partially update a resource with JSON payload (PATCH)
   */
  patchJson<T>(
    resourcePath: string,
    slug: string,
    data: object
  ): Observable<ResponseGenericApi<T>> {
    const url = `${this.apiUrl}/${resourcePath}/${slug}`;
    return this.http
      .patch<ResponseGenericApi<T>>(url, data)
      .pipe(catchError((err) => throwError(() => err)));
  }

  /**
   * Generic POST request to any endpoint
   */
  post<T>(endpoint: string, data: object = {}): Observable<T> {
    const url = `${this.apiUrl}/${endpoint}`;
    return this.http.post<T>(url, data).pipe(
      catchError((err) => throwError(() => err))
    );
  }

  /**
   * Apply filters to HTTP params
   * Handles special cases for 'roles' and 'category_id'
   * Uses Laravel Orion filter format for GET requests (array notation)
   */
  private applyFilters(
    params: HttpParams,
    filters: { [key: string]: any }
  ): HttpParams {
    let filterIndex = 0;

    for (const key in filters) {
      if (
        Object.prototype.hasOwnProperty.call(filters, key) &&
        filters[key] !== null &&
        filters[key] !== undefined
      ) {
        if (key === FILTER_KEY_ROLES) {
          params = params.set(FILTER_KEY_ROLE, filters[key]);
        } else if (key === FILTER_KEY_CATEGORY_ID) {
          params = params.set(FILTER_KEY_CATEGORY_ID, filters[key]);
        } else {
          // CAREFUL — this notation only works on SOME endpoints.
          //
          // Laravel Orion applies `filters` ONLY on `POST /{resource}/search`.
          // On the plain `GET /{resource}` index it accepts these parameters
          // and silently ignores them: the request answers 200 with the whole
          // unfiltered page. Verified against the live API — `GET /users` and
          // `GET /users?filters[0][field]=is_blocked...` both return the same
          // 20 rows, while `POST /users/search` with that filter returns 14.
          // So for an Orion resource, `search()` above is the working path and
          // `getAll()` is not.
          //
          // It is left as-is because a custom controller reading
          // `$request->input('filters')` — `ModuleRecordController` is one —
          // does receive them from the query string, and the runtime module
          // engine depends on exactly that. Fixing this blindly for every
          // caller would break the modules.
          //
          // filters[0][field]=ges_type_acte_id&filters[0][operator]==&filters[0][value]=1
          params = params.set(`filters[${filterIndex}][field]`, key);
          params = params.set(`filters[${filterIndex}][operator]`, '=');
          params = params.set(`filters[${filterIndex}][value]`, filters[key]);
          filterIndex++;
        }
      }
    }

    return params;
  }
}
