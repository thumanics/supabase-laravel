import { inject, Injectable } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { catchError, map, Observable, of, switchMap } from 'rxjs';

import { GenericApiService } from 'src/app/services/generic-api.service';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import {
  ModuleDefinition,
  ModuleDefinitionInput
} from 'src/app/core/modules/module.model';
import { ModuleRegistryService } from 'src/app/core/modules/module-registry.service';

/** Orion resource backing the module definitions. */
export const MODULES_RESOURCE = 'modules';

/** Normalised shape of a Laravel 422 response. */
export interface ModuleValidationError {
  /** Top level message (`{message: '...'}`). */
  message: string;
  /**
   * Per-attribute messages, keyed the way Laravel sends them:
   * `slug`, `fields.0.key`, `fields.2.options`, …
   */
  errors: Record<string, string[]>;
}

/**
 * Typed CRUD over `/api/modules`.
 *
 * Everything goes through {@link GenericApiService} so the module admin shares
 * the interceptors, the base URL and the Orion conventions of the rest of the
 * app. Every successful write asks the registry to reload so the sidebar and
 * the runtime engine pick the change up without a full page reload.
 */
@Injectable({ providedIn: 'root' })
export class ModulesAdminService {
  private readonly api = inject(GenericApiService);
  private readonly registry = inject(ModuleRegistryService);

  /**
   * Data service consumed by `<vex-generic-resource-list>`.
   * It maps Orion's `meta` block onto the `pagination` block the shared list
   * expects, otherwise paging silently falls back to "one page".
   */
  createDataService(): ResourceService<ModuleDefinition> {
    return {
      getAll: (page = 1, perPage = 5, filters = {}) =>
        this.api
          .getAll<ModuleDefinition>(MODULES_RESOURCE, page, perPage, filters)
          .pipe(map((res) => this.normalisePage(res, page, perPage))),
      search: (term: string, filters = {}, page = 1, perPage = 15) =>
        this.api
          .search<ModuleDefinition>(
            MODULES_RESOURCE,
            term,
            filters,
            page,
            perPage
          )
          .pipe(map((res) => this.normalisePage(res, page, perPage)))
    };
  }

  /** `GET /api/modules/{id}` */
  getOne(id: number): Observable<ModuleDefinition | null> {
    return this.api
      .getOne<ModuleDefinition>(MODULES_RESOURCE, String(id))
      .pipe(map((res) => this.single(res)));
  }

  /** `POST /api/modules` — errors are rethrown so the dialog can map them. */
  create(input: ModuleDefinitionInput): Observable<ModuleDefinition | null> {
    return this.api
      .createJson<ModuleDefinition>(MODULES_RESOURCE, input)
      .pipe(
        map((res) => this.single(res)),
        switchMap((created) => this.reloadThen(created))
      );
  }

  /** `PATCH /api/modules/{id}` */
  update(
    id: number,
    input: ModuleDefinitionInput
  ): Observable<ModuleDefinition | null> {
    return this.api
      .patchJson<ModuleDefinition>(MODULES_RESOURCE, String(id), input)
      .pipe(
        map((res) => this.single(res)),
        switchMap((updated) => this.reloadThen(updated))
      );
  }

  /** Enable / disable without going through the full editor. */
  setEnabled(
    id: number,
    isEnabled: boolean
  ): Observable<ModuleDefinition | null> {
    return this.api
      .patchJson<ModuleDefinition>(MODULES_RESOURCE, String(id), { isEnabled })
      .pipe(
        map((res) => this.single(res)),
        switchMap((updated) => this.reloadThen(updated))
      );
  }

  /** `DELETE /api/modules/{id}` */
  remove(id: number): Observable<boolean> {
    return this.api
      .delete(MODULES_RESOURCE, String(id))
      .pipe(switchMap(() => this.reloadThen(true)));
  }

  /** `DELETE /api/modules/batch/` */
  removeMany(ids: number[]): Observable<boolean> {
    return this.api
      .deleteAll(MODULES_RESOURCE, ids.map(String))
      .pipe(switchMap(() => this.reloadThen(true)));
  }

  /**
   * Normalise any HTTP failure into something the dialog can display, keeping
   * Laravel's per-attribute messages (`fields.0.key`) intact.
   */
  static toValidationError(error: unknown): ModuleValidationError {
    const httpError = error as HttpErrorResponse | undefined;
    const body = (httpError?.error ?? {}) as {
      message?: string;
      errors?: Record<string, string[] | string>;
    };

    const errors: Record<string, string[]> = {};
    const rawErrors = body.errors ?? {};
    for (const key of Object.keys(rawErrors)) {
      const value = rawErrors[key];
      errors[key] = Array.isArray(value) ? value : [String(value)];
    }

    return {
      message: body.message ?? httpError?.message ?? '',
      errors
    };
  }

  // --------------------------------------------------------------- internals

  /**
   * Reload the registry, then hand the write result back. A registry failure is
   * swallowed on purpose: the write already succeeded server-side, refusing to
   * close the dialog because a secondary refresh failed would be worse.
   */
  private reloadThen<T>(result: T): Observable<T> {
    return this.registry.reload().pipe(
      catchError(() => of(null)),
      map(() => result)
    );
  }

  private single(
    res: ResponseGenericApi<ModuleDefinition> | null
  ): ModuleDefinition | null {
    if (!res) {
      return null;
    }
    const data = res.data;
    if (!data) {
      return null;
    }
    return (Array.isArray(data) ? data[0] : data) ?? null;
  }

  private normalisePage(
    res: ResponseGenericApi<ModuleDefinition[]> | null,
    page: number,
    perPage: number
  ): ResponseGenericApi<ModuleDefinition[]> | null {
    if (!res) {
      return null;
    }
    if (res.pagination) {
      return res;
    }

    const meta = (res.meta ?? {}) as {
      current_page?: number;
      per_page?: number;
      total?: number;
    };
    const rows = Array.isArray(res.data) ? res.data : [];

    return {
      ...res,
      pagination: {
        current_page: Number(meta.current_page ?? page) || page,
        per_page: Number(meta.per_page ?? perPage) || perPage,
        total: Number(meta.total ?? rows.length) || rows.length
      }
    };
  }
}
