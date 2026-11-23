import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, forkJoin, map, of, shareReplay, take, throwError } from 'rxjs';
import { DATA_API_URL, DataClient } from 'src/app/core/data-client/data-client.service';
import { RestFilterBuilder } from 'src/app/core/data-client/rest-query-builder';
import { RestResponse } from 'src/app/core/data-client/rest-types';
import { OPS_API_URL } from '../ops/ops-http';
import { columnKind } from './column-kind';
import { SchemaRelation } from './schema/schema.model';
import {
  Envelope,
  ExposedColumn,
  ExposedTable,
  ForeignKeyOption,
  ForeignKeyTarget,
  GridFilter,
  GridQuery,
  GridRow,
  TableSecurity
} from './studio-tables.model';

/**
 * Studio table editor (https://supabase.com/docs/guides/database/tables):
 * the catalogue comes from the admin endpoints of packages/rest
 * (`GET /rest/v1/admin/tables`, `.../{table}/policies`), the rows go through
 * `DataClient.from(table)`, i.e. /rest/v1/{table} under the administrator's
 * OWN session and RLS role: the service role never reaches the browser, and a
 * policy that refuses a row answers 403 (42501) like for anybody else.
 */
@Injectable({ providedIn: 'root' })
export class StudioTablesService {
  private readonly http = inject(HttpClient);
  private readonly db = inject(DataClient);
  private readonly baseUrl = inject(DATA_API_URL);

  private readonly apiUrl = inject(OPS_API_URL);

  private catalogue$?: Observable<ExposedTable[]>;
  private relations$?: Observable<SchemaRelation[]>;

  /** Every exposed table, cached for the session (`reload` to refresh). */
  tables(reload = false): Observable<ExposedTable[]> {
    if (!this.catalogue$ || reload) {
      this.catalogue$ = this.http
        .get<Envelope<ExposedTable[]>>(`${this.baseUrl}/admin/tables`, {
          withCredentials: true
        })
        .pipe(
          map((envelope) => envelope.data),
          // A failure is not cached: the next caller asks again.
          catchError((error: unknown) => {
            this.catalogue$ = undefined;
            return throwError(() => error);
          }),
          shareReplay(1)
        );
    }
    return this.catalogue$;
  }

  policies(table: string): Observable<TableSecurity> {
    return this.http
      .get<Envelope<TableSecurity>>(
        `${this.baseUrl}/admin/tables/${encodeURIComponent(table)}/policies`,
        { withCredentials: true }
      )
      .pipe(map((envelope) => envelope.data));
  }

  /**
   * The foreign keys of the `public` schema (`GET /api/studio/schema`),
   * cached for the session. They only make the row editor more comfortable:
   * a failure resolves to none and the editor keeps its plain inputs.
   */
  relations(reload = false): Observable<SchemaRelation[]> {
    if (!this.relations$ || reload) {
      this.relations$ = this.http
        .get<{ data: { relations: SchemaRelation[] } }>(`${this.apiUrl}/studio/schema`, {
          withCredentials: true
        })
        .pipe(
          map((body) => body.data.relations),
          catchError(() => of<SchemaRelation[]>([])),
          shareReplay(1)
        );
    }
    return this.relations$;
  }

  /** The foreign key columns of a table whose target is exposed, by column name. */
  foreignKeys(table: ExposedTable): Observable<Record<string, ForeignKeyTarget>> {
    return forkJoin([this.tables().pipe(take(1)), this.relations().pipe(take(1))]).pipe(
      map(([tables, relations]) => foreignKeyTargets(table, tables, relations)),
      catchError(() => of<Record<string, ForeignKeyTarget>>({}))
    );
  }

  /**
   * Rows of the target a foreign key may take, through /rest/v1 under the
   * caller's own role: a row a policy hides is never proposed.
   */
  lookup(target: ForeignKeyTarget, term: string): Observable<ForeignKeyOption[]> {
    return this.lookupRequest(target, term).pipe(
      map((response) =>
        (response.data ?? []).map((row) => ({
          value: String(row[target.key]),
          label: target.display ? String(row[target.display] ?? '') : ''
        }))
      )
    );
  }

  /** Builds (without sending) the request of a lookup, see `rowsRequest`. */
  lookupRequest(target: ForeignKeyTarget, term: string): RestFilterBuilder<GridRow> {
    const builder = this.db
      .from<GridRow>(target.resource)
      .select(target.display ? `${target.key},${target.display}` : target.key);
    const needle = term.trim();
    if (needle !== '') {
      if (target.display) {
        builder.ilike(target.display, wildcard(needle));
      } else if (target.keyFilterable) {
        builder.eq(target.key, needle);
      }
    }
    return builder.limit(FOREIGN_KEY_OPTIONS);
  }

  /** The page of rows a grid state asks for, with the exact count. */
  rows(table: ExposedTable, query: GridQuery): Observable<RestResponse<GridRow[]>> {
    return this.rowsRequest(table, query);
  }

  /**
   * Builds (without sending) the request of a grid state: `select=*`,
   * `Prefer: count=exact`, filters, search, order, offset/limit. Exposed so
   * the mapping to the PostgREST syntax can be tested through `toRequest()`.
   */
  rowsRequest(table: ExposedTable, query: GridQuery): RestFilterBuilder<GridRow> {
    const builder = this.db
      .from<GridRow>(table.name)
      .select('*', { count: 'exact' });

    applyFilters(builder, query.filters);
    applySearch(builder, query.search, table.columns);

    if (query.sort) {
      builder.order(query.sort.column, {
        ascending: query.sort.direction === 'asc'
      });
    }

    const from = query.page * query.pageSize;
    return builder.range(from, from + query.pageSize - 1);
  }

  insert(table: ExposedTable, values: GridRow): Observable<RestResponse<GridRow[]>> {
    return this.db.from<GridRow>(table.name).insert(values).select();
  }

  update(
    table: ExposedTable,
    row: GridRow,
    values: GridRow
  ): Observable<RestResponse<GridRow[]>> {
    const builder = this.db.from<GridRow>(table.name).update(values);
    matchPrimaryKey(builder, table, row);
    return builder.select();
  }

  delete(table: ExposedTable, row: GridRow): Observable<RestResponse<GridRow[]>> {
    const builder = this.db.from<GridRow>(table.name).delete();
    matchPrimaryKey(builder, table, row);
    // `return=representation`: an empty answer means a policy hid the row.
    return builder.select();
  }
}

const FOREIGN_KEY_OPTIONS = 10;
const DISPLAY_COLUMNS = ['name', 'title', 'label', 'email'];

/**
 * Which columns of `table` are single-column foreign keys to a table the
 * Data API exposes, and how the rows of that target are shown: by the first
 * of `name` / `title` / `label` / `email` that is a filterable text column,
 * otherwise by the referenced key alone.
 */
export function foreignKeyTargets(
  table: ExposedTable,
  tables: readonly ExposedTable[],
  relations: readonly SchemaRelation[]
): Record<string, ForeignKeyTarget> {
  const targets: Record<string, ForeignKeyTarget> = {};
  for (const relation of relations) {
    if (relation.table !== table.table || relation.columns.length !== 1) {
      continue;
    }
    const target = tables.find((candidate) => candidate.table === relation.foreign_table);
    const key = target?.columns.find((column) => column.name === relation.foreign_columns[0]);
    if (!target || !key) {
      continue;
    }
    const display = DISPLAY_COLUMNS.find((name) =>
      target.columns.some(
        (column) => column.name === name && column.filterable && !column.array && columnKind(column) === 'text'
      )
    );
    targets[relation.columns[0]] = {
      resource: target.name,
      key: key.name,
      display: display ?? null,
      keyFilterable: key.filterable
    };
  }
  return targets;
}

/** Column filters → PostgREST operators (`col=eq.v`, `col=is.null`...). */
export function applyFilters(
  builder: RestFilterBuilder<GridRow>,
  filters: GridFilter[]
): RestFilterBuilder<GridRow> {
  for (const filter of filters) {
    if (!filter.column) {
      continue;
    }
    switch (filter.operator) {
      case 'is_null':
        builder.is(filter.column, null);
        break;
      case 'is_not_null':
        builder.not(filter.column, 'is', null);
        break;
      case 'ilike':
        builder.ilike(filter.column, wildcard(filter.value));
        break;
      default:
        if (filter.value !== '') {
          builder.filter(filter.column, filter.operator, filter.value);
        }
    }
  }
  return builder;
}

/**
 * Free-text search: `or=(a.ilike.*t*,b.ilike.*t*)` over the filterable text
 * columns (the API refuses a filter on any other column). No text column:
 * nothing is added.
 */
export function applySearch(
  builder: RestFilterBuilder<GridRow>,
  search: string,
  columns: ExposedColumn[]
): RestFilterBuilder<GridRow> {
  const term = search.trim();
  if (term === '') {
    return builder;
  }
  const searchable = columns.filter(
    (column) => column.filterable && !column.array && columnKind(column) === 'text'
  );
  if (searchable.length === 0) {
    return builder;
  }
  const pattern = quoteLogicValue(wildcard(term));
  return builder.or(
    searchable.map((column) => `${column.name}.ilike.${pattern}`).join(',')
  );
}

/**
 * Inside a logic tree (`or=(...)`) a value holding a space or a reserved
 * character must be double-quoted: the builder strips unquoted whitespace
 * and `,` `(` `)` would end the term.
 */
function quoteLogicValue(value: string): string {
  if (!/[\s,()"\\]/.test(value)) {
    return value;
  }
  return `"${value.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"`;
}

/** `*term*` unless the user typed a wildcard. */
function wildcard(value: string): string {
  return /[*%]/.test(value) ? value : `*${value}*`;
}

/**
 * Pins a write to one row through its primary key (every key column when
 * it is composite). A table without a key cannot be edited row by row: the
 * grid hides the actions, and this throws rather than send an unfiltered
 * statement.
 */
function matchPrimaryKey(
  builder: RestFilterBuilder<GridRow>,
  table: ExposedTable,
  row: GridRow
): void {
  if (table.primary_key.length === 0) {
    throw new Error(`${table.name} has no primary key: a row cannot be targeted`);
  }
  for (const column of table.primary_key) {
    const value = row[column];
    if (value === null || value === undefined) {
      throw new Error(`Row of ${table.name} has no value for its key ${column}`);
    }
    builder.eq(column, value as string | number | boolean);
  }
}
