import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, map, shareReplay, throwError } from 'rxjs';
import { DATA_API_URL, DataClient } from 'src/app/core/data-client/data-client.service';
import { RestFilterBuilder } from 'src/app/core/data-client/rest-query-builder';
import { RestResponse } from 'src/app/core/data-client/rest-types';
import { columnKind } from './column-kind';
import {
  Envelope,
  ExposedColumn,
  ExposedTable,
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

  private catalogue$?: Observable<ExposedTable[]>;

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
