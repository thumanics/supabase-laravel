import { ExposedColumn, ExposedTable } from './studio-tables.model';

/** Test fixture: a column of the admin catalogue with sensible defaults. */
export function column(
  name: string,
  type: string,
  overrides: Partial<ExposedColumn> = {}
): ExposedColumn {
  return {
    name,
    type,
    data_type: type,
    array: false,
    nullable: false,
    default: null,
    generated: false,
    max_length: null,
    enum_values: [],
    primary_key: false,
    writable: true,
    upsert_only: false,
    filterable: true,
    sortable: true,
    ...overrides
  };
}

/** Test fixture: a `countries`-like table, a key and one column of each kind. */
export function countriesTable(): ExposedTable {
  return {
    name: 'countries',
    table: 'countries',
    public: false,
    primary_key: ['id'],
    columns: [
      column('id', 'int8', { primary_key: true, upsert_only: true }),
      column('country_name', 'varchar', { max_length: 100 }),
      column('country_code', 'varchar', { max_length: 10 }),
      column('calling_code', 'int4', { nullable: true }),
      column('is_active', 'bool'),
      column('meta', 'jsonb', { nullable: true, filterable: false }),
      column('notes', 'text', { nullable: true, filterable: false }),
      column('created_at', 'timestamp', { writable: false, nullable: true })
    ]
  };
}
