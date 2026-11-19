import { Observable } from 'rxjs';
import { map } from 'rxjs/operators';

import { Utils } from 'src/app/classes/Utils';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';

import { fileRefOf, fileValueOf } from './module-file-value';
import type { ModuleRecordsOffline } from './module-records-offline.service';
import {
  ModuleDefinition,
  ModuleField,
  ModuleRecord,
  moduleRecordsResource
} from './module.model';

/**
 * A `ModuleRecord` keeps its values under `data`, but the shared table and the
 * Formly form both address values by a flat key. This file is the ONLY place
 * where that translation happens.
 */
export interface ModuleRow {
  id: number;
  created_at?: string;
  updated_at?: string;
  [key: string]: unknown;
}

/** `{ id, data: { … } }` -> `{ id, created_at, updated_at, …data }`. */
export function flattenRecord(record: ModuleRecord): ModuleRow {
  const values =
    record && typeof record.data === 'object' && record.data !== null
      ? record.data
      : {};

  return {
    ...values,
    id: record?.id,
    created_at: record?.created_at,
    updated_at: record?.updated_at
  } as ModuleRow;
}

export function flattenRecords(records: unknown): ModuleRow[] {
  return Array.isArray(records)
    ? (records as ModuleRecord[]).map((record) => flattenRecord(record))
    : [];
}

/**
 * Flat form model -> API payload. Only keys declared by the module are sent,
 * so a stale form model can never smuggle extra columns into `data`.
 */
export function toRecordPayload(
  model: Record<string, unknown>,
  fields: ModuleField[]
): { data: Record<string, unknown> } {
  const data: Record<string, unknown> = {};

  (fields ?? []).forEach((field) => {
    const value = field.type === 'file' ? fileValueOf(model?.[field.key]) : model?.[field.key];
    data[field.key] = value === undefined ? null : value;
  });

  return { data };
}

/** Row (or record) -> form model, restricted to the declared keys. */
export function toFormModel(
  row: Record<string, unknown> | null | undefined,
  fields: ModuleField[]
): Record<string, unknown> {
  const model: Record<string, unknown> = {};

  (fields ?? []).forEach((field) => {
    const value = field.type === 'file' ? fileRefOf(row?.[field.key]) : row?.[field.key];
    model[field.key] =
      value === undefined
        ? field.defaultValue === undefined
          ? null
          : field.defaultValue
        : value;
  });

  return model;
}

/**
 * `ResourceService` over `modules/{slug}/records` that hands flattened rows to
 * `GenericResourceListComponent`.
 *
 * It also normalises pagination: the backend answers with Orion's `meta`
 * envelope while the shared list reads `pagination`.
 */
export function createModuleRecordDataService(
  slug: string,
  genericApi: GenericApiService,
  offline?: { module: ModuleDefinition; records: ModuleRecordsOffline }
): ResourceService<ModuleRow> {
  const base = Utils.createDataService<ModuleRecord>(
    moduleRecordsResource(slug),
    genericApi
  );

  return {
    getAll: (page, perPage, filters) => {
      const network = () => adapt(base.getAll(page, perPage, filters));
      return offline
        ? offline.records.list(offline.module, { page, perPage, filters }, network)
        : network();
    },
    search: (term, filters, page, perPage) => {
      const network = () => adapt(base.search(term, filters, page, perPage));
      return offline
        ? offline.records.list(
            offline.module,
            { term, filters, page: page ?? 1, perPage: perPage ?? 15 },
            network
          )
        : network();
    }
  };
}

function adapt(
  source: Observable<ResponseGenericApi<ModuleRecord[]> | null>
): Observable<ResponseGenericApi<ModuleRow[]> | null> {
  return source.pipe(
    map((response) => {
      if (!response) {
        return null;
      }

      const meta = (response as { meta?: unknown }).meta as
        | { current_page?: number; per_page?: number; total?: number }
        | undefined;

      const pagination =
        response.pagination ??
        (meta && typeof meta === 'object'
          ? {
              current_page: Number(meta.current_page ?? 1),
              per_page: Number(meta.per_page ?? 0),
              total: Number(meta.total ?? 0)
            }
          : undefined);

      return {
        ...response,
        data: flattenRecords(response.data),
        pagination
      } as unknown as ResponseGenericApi<ModuleRow[]>;
    })
  );
}
