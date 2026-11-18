import { Injectable, inject, signal } from '@angular/core';
import { BehaviorSubject, Observable, of } from 'rxjs';
import { catchError, map, shareReplay, tap } from 'rxjs/operators';

import { clearModuleLabels, setModuleLabels } from './module-labels.store';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { AuthService } from 'src/app/services/auth-service';
import {
  DEFAULT_MODULE_ACTIONS,
  ModuleActions,
  ModuleDefinition,
  ModuleField
} from './module.model';

/** Endpoint returning the enabled, role-filtered modules of the current user. */
const MANIFEST_ENDPOINT = 'modules-manifest';

/** Shape of `GET /api/modules-manifest`. */
interface ModulesManifestResponse {
  data?: ModuleDefinition[] | null;
}

/**
 * Single source of truth for the runtime (database-driven) modules.
 *
 * The manifest is fetched once per session and cached; every consumer — the
 * `/index` resolver, `moduleGuard`, `ModulePageComponent` and the admin UI —
 * goes through this service.
 *
 * Failure is always soft: a network or auth error resolves to an empty list so
 * navigation is never blocked by a missing manifest.
 */
@Injectable({ providedIn: 'root' })
export class ModuleRegistryService {
  private readonly genericApi = inject(GenericApiService);
  private readonly auth = inject(AuthService);

  /** In-flight / completed manifest request, replayed to late subscribers. */
  private request$: Observable<ModuleDefinition[]> | null = null;

  private readonly _modules = new BehaviorSubject<ModuleDefinition[]>([]);

  /** Latest known manifest, as a stream. */
  readonly modules$: Observable<ModuleDefinition[]> =
    this._modules.asObservable();

  /** Latest known manifest, as a signal (template friendly). */
  readonly modules = signal<ModuleDefinition[]>([]);

  /**
   * Counts the manifests the SERVER actually answered (an empty one included). A failed load resolves to `[]`
   * like an account that may open nothing: only this tells them apart, so a failure never closes anything.
   */
  readonly confirmed = signal(0);

  constructor() {
    // The manifest belongs to a session: drop it as soon as there is no user.
    // This covers `AuthService.logout()` without the registry having to be
    // wired into it (and without a circular dependency).
    this.auth.user$.subscribe((user) => {
      if (!user) {
        this.clear();
      }
    });
  }

  /**
   * Loads the manifest once. Subsequent calls replay the cached value.
   * Resolves to `[]` when nobody is authenticated (the endpoint is guarded).
   */
  load(): Observable<ModuleDefinition[]> {
    if (!this.auth.user) {
      return of([]);
    }

    if (!this.request$) {
      this.request$ = this.genericApi
        .getAllSimple<ModulesManifestResponse>(MANIFEST_ENDPOINT)
        .pipe(
          map((response) => this.normalizeAll(response?.data)),
          tap(() => this.confirmed.update((count) => count + 1)),
          catchError((error) => {
            console.error('[ModuleRegistry] manifest load failed', error);
            // Do not poison the cache: a later reload() may succeed.
            this.request$ = null;
            return of([] as ModuleDefinition[]);
          }),
          tap((modules) => this.publish(modules)),
          shareReplay({ bufferSize: 1, refCount: false })
        );
    }

    return this.request$;
  }

  /**
   * Drops the cache and fetches the manifest again.
   * The admin UI calls this after creating / updating / deleting a module.
   */
  reload(): Observable<ModuleDefinition[]> {
    this.request$ = null;
    return this.load();
  }

  /** Cached snapshot lookup — call after `load()` has completed. */
  getBySlug(slug: string): ModuleDefinition | undefined {
    return this._modules.value.find((module) => module.slug === slug);
  }

  /** Cached snapshot. */
  snapshot(): ModuleDefinition[] {
    return this._modules.value;
  }

  /** Forgets everything. Called on logout. */
  clear(): void {
    this.request$ = null;
    clearModuleLabels();
    if (this._modules.value.length > 0) {
      this.publish([]);
    }
  }

  private publish(modules: ModuleDefinition[]): void {
    this._modules.next(modules);
    this.modules.set(modules);
    this.registerLabels(modules);
  }

  /**
   * Publishes the labels for `menu.<slug>` and `global.types.<slug>`.
   *
   * They go into a plain store read by MissingTranslationHandlerImpl rather than
   * into TranslateService: a merged translation is wiped by the next
   * `translate.use()` reload, and a flat "menu.x" key is shadowed by the
   * existing `menu` object. See module-labels.store.ts.
   */
  private registerLabels(modules: ModuleDefinition[]): void {
    setModuleLabels(
      modules.map((module) => ({
        slug: module.slug,
        label: module.label,
        labelSingular: module.labelSingular
      }))
    );
  }

  /**
   * The manifest crosses a network boundary: never trust its shape. Anything
   * unusable is dropped rather than crashing a screen further down.
   */
  private normalizeAll(raw: unknown): ModuleDefinition[] {
    if (!Array.isArray(raw)) {
      return [];
    }

    return raw
      .filter(
        (item): item is ModuleDefinition =>
          !!item && typeof item === 'object' && typeof item.slug === 'string'
      )
      .map((item) => this.normalize(item));
  }

  private normalize(item: ModuleDefinition): ModuleDefinition {
    const fields: ModuleField[] = Array.isArray(item.fields)
      ? item.fields
          .filter((field) => !!field && typeof field.key === 'string')
          .map((field, index) => ({
            ...field,
            label: field.label ?? field.key,
            required: field.required === true,
            showInTable: field.showInTable !== false,
            order: Number.isFinite(field.order) ? field.order : index
          }))
      : [];

    const actions: ModuleActions = {
      ...DEFAULT_MODULE_ACTIONS,
      ...(item.actions ?? {})
    };

    return {
      ...item,
      label: item.label ?? item.slug,
      labelSingular: item.labelSingular ?? item.label ?? item.slug,
      fields,
      actions,
      roles: Array.isArray(item.roles) ? item.roles : [],
      isEnabled: item.isEnabled !== false,
      pageSize:
        Number.isFinite(item.pageSize) && item.pageSize > 0 ? item.pageSize : 10
    };
  }
}
