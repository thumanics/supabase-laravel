import { MODULE_COLUMN_PREFIX } from '../offline/outbox-model';
import { fileValueOf } from './module-file-value';
import { ModuleRow } from './module-record.mapper';
import { ModuleDefinition, ModuleField } from './module.model';

/**
 * Reads of the records of a module from the local copy (step 7), when the server cannot be reached.
 *
 * A record is stored FLAT, as the server sends it: its own columns and one `data__<field key>` column per field
 * the module declares. Only keys the module DECLARES are ever filtered, searched or sorted on, as on the server
 * (`ModuleRecordController`); anything else is ignored. The ordering of the server is kept: a declared key
 * ascending or descending, else newest first.
 */

/** What the shared list asks for. */
export interface LocalRecordQuery {
  term?: string;
  filters?: Record<string, unknown>;
  sort?: string | null;
  direction?: 'asc' | 'desc';
  page: number;
  perPage: number;
}

/** The field types a free-text search looks into (the server's list). */
const SEARCHABLE = ['text', 'textarea', 'email', 'url', 'phone', 'richtext', 'select', 'date', 'datetime', 'number'];

/** The `data__<key>` columns of a form model, restricted to the declared keys of the module. */
export function toColumns(model: Record<string, unknown>, fields: ModuleField[]): Record<string, unknown> {
  const columns: Record<string, unknown> = {};
  for (const field of fields ?? []) {
    const value = field.type === 'file' ? fileValueOf(model?.[field.key]) : model?.[field.key];
    columns[`${MODULE_COLUMN_PREFIX}${field.key}`] = value === undefined ? null : value;
  }
  return columns;
}

/** A flat local row as the flat row the shared list and the form use (`{id, created_at, ...values}`). */
export function rowOf(local: Record<string, unknown>, module: ModuleDefinition): ModuleRow {
  const row: Record<string, unknown> = {
    id: local['id'],
    created_at: local['created_at'],
    updated_at: local['updated_at']
  };
  for (const field of module.fields) {
    const value = local[`${MODULE_COLUMN_PREFIX}${field.key}`];
    if (value !== undefined) {
      row[field.key] = value;
    }
  }
  return row as unknown as ModuleRow;
}

/** The same value whatever the spelling a filter typed in a query string gives it (`5`, `"5"`, `true`, `"true"`). */
function same(a: unknown, b: unknown): boolean {
  if (a === b) {
    return true;
  }
  if (a === null || a === undefined || b === null || b === undefined) {
    return (a ?? null) === (b ?? null);
  }
  if (typeof a === 'object' || typeof b === 'object') {
    return false;
  }
  return String(a).toLowerCase() === String(b).toLowerCase();
}

function matchesFilter(value: unknown, wanted: unknown, field: ModuleField): boolean {
  if (field.type === 'multiselect') {
    const held = Array.isArray(value) ? value : [];
    const wants = Array.isArray(wanted) ? wanted : [wanted];
    return wants.every((item) => held.some((entry) => same(entry, item)));
  }
  if (Array.isArray(wanted)) {
    return wanted.some((item) => same(value, item));
  }
  return same(value, wanted);
}

function compare(a: unknown, b: unknown): number {
  if (a === b) {
    return 0;
  }
  // A missing value is the largest.
  if (a === null || a === undefined) {
    return 1;
  }
  if (b === null || b === undefined) {
    return -1;
  }
  if (typeof a === 'number' && typeof b === 'number') {
    return a - b;
  }
  return String(a) < String(b) ? -1 : 1;
}

/** Filters, searches, sorts and pages the local records of one module. */
export function queryLocalRecords(
  locals: Record<string, unknown>[],
  module: ModuleDefinition,
  query: LocalRecordQuery
): { data: ModuleRow[]; total: number } {
  const fields = new Map(module.fields.map((field) => [field.key, field]));
  let rows = locals.filter((local) => local['module_id'] === module.id);

  for (const [key, wanted] of Object.entries(query.filters ?? {})) {
    const field = fields.get(key);
    if (field === undefined || wanted === null || wanted === undefined || wanted === '') {
      continue;
    }
    rows = rows.filter((local) => matchesFilter(local[`${MODULE_COLUMN_PREFIX}${key}`], wanted, field));
  }

  const term = (query.term ?? '').trim().toLowerCase();
  if (term !== '') {
    const searchable = module.fields.filter((field) => SEARCHABLE.includes(field.type));
    rows = rows.filter((local) =>
      searchable.some((field) => {
        const value = local[`${MODULE_COLUMN_PREFIX}${field.key}`];
        return value !== null && value !== undefined && typeof value !== 'object' && String(value).toLowerCase().includes(term);
      })
    );
  }

  const direction = query.direction === 'desc' ? -1 : 1;
  const sortField = query.sort !== null && query.sort !== undefined && fields.has(query.sort) ? query.sort : null;
  rows = [...rows].sort((a, b) => {
    if (sortField !== null) {
      const column = `${MODULE_COLUMN_PREFIX}${sortField}`;
      const order = compare(a[column], b[column]);
      // As PostgreSQL does: a missing value is the largest (last when ascending, first when descending).
      if (order !== 0) {
        return order * direction;
      }
      return compare(b['id'], a['id']);
    }
    // Default: newest first, then the highest id.
    const created = compare(b['created_at'], a['created_at']);
    return created !== 0 ? created : compare(b['id'], a['id']);
  });

  const perPage = Math.max(1, query.perPage);
  const page = Math.max(1, query.page);
  return {
    total: rows.length,
    data: rows.slice((page - 1) * perPage, page * perPage).map((local) => rowOf(local, module))
  };
}
