/**
 * Catalogue served by `GET /rest/v1/admin/tables` (packages/rest,
 * `ExposedTableResource`): every table exposed under /rest/v1 with its
 * readable columns, what Supabase Studio's Table Editor reads through
 * postgres-meta (https://supabase.com/docs/guides/database/tables).
 */
export interface ExposedColumn {
  name: string;
  /** PostgreSQL type without the array marker (`int8`, `varchar`, `jsonb`, `timestamp`...). */
  type: string;
  /** information_schema data_type (`bigint`, `character varying`, `ARRAY`, `USER-DEFINED`...). */
  data_type: string;
  array: boolean;
  nullable: boolean;
  /** Default expression (`now()`, `'draft'::text`), null without one. */
  default: string | null;
  generated: boolean;
  max_length: number | null;
  enum_values: string[];
  primary_key: boolean;
  /** An insert/update may set it (mass assignable, or the key for upserts). */
  writable: boolean;
  /** Primary key the model does not mass-assign: a plain insert/update ignores it. */
  upsert_only: boolean;
  filterable: boolean;
  sortable: boolean;
}

export interface ExposedTable {
  /** Name in the URL (`/rest/v1/{name}`). */
  name: string;
  /** Database table of the model. */
  table: string;
  public: boolean;
  primary_key: string[];
  columns: ExposedColumn[];
}

/** `GET /rest/v1/admin/tables/{table}/policies`: pg_policies of the table. */
export interface TablePolicy {
  name: string;
  command: 'ALL' | 'SELECT' | 'INSERT' | 'UPDATE' | 'DELETE' | string;
  permissive: boolean;
  roles: string[];
  using: string | null;
  check: string | null;
}

export interface TableSecurity {
  name: string;
  table: string;
  rls_enabled: boolean;
  rls_forced: boolean;
  policies: TablePolicy[];
}

/** Laravel resource envelope of the admin endpoints. */
export interface Envelope<T> {
  data: T;
}

/** How a cell is rendered and edited, derived from the PostgreSQL type. */
export type ColumnKind = 'number' | 'bool' | 'date' | 'json' | 'text';

/**
 * Operators of the grid's column filters, a subset of the PostgREST
 * operators the package supports (packages/rest/README.md).
 */
export type GridFilterOperator =
  | 'eq'
  | 'neq'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte'
  | 'ilike'
  | 'is_null'
  | 'is_not_null';

export const GRID_FILTER_OPERATORS: readonly GridFilterOperator[] = [
  'eq',
  'neq',
  'gt',
  'gte',
  'lt',
  'lte',
  'ilike',
  'is_null',
  'is_not_null'
];

export interface GridFilter {
  column: string;
  operator: GridFilterOperator;
  /** Ignored by `is_null` / `is_not_null`. */
  value: string;
}

export interface GridSort {
  column: string;
  direction: 'asc' | 'desc';
}

/** State of one grid request. */
export interface GridQuery {
  /** 0-based page. */
  page: number;
  pageSize: number;
  sort: GridSort | null;
  filters: GridFilter[];
  /** Free text, matched with `ilike` on the filterable text columns. */
  search: string;
}

export type GridRow = Record<string, unknown>;

/**
 * Where a foreign key column of the edited table points, when the target is
 * a table the Data API exposes: the row editor then proposes its rows
 * instead of asking for a bare id.
 */
export interface ForeignKeyTarget {
  /** Name of the target under /rest/v1. */
  resource: string;
  /** Referenced column: the value written in the foreign key. */
  key: string;
  /** Column shown and searched (`name`, `title`, `label`, `email`); null: the key alone. */
  display: string | null;
  /** The key accepts a filter: without a display column, the search is an exact match on it. */
  keyFilterable: boolean;
}

export interface ForeignKeyOption {
  value: string;
  label: string;
}
