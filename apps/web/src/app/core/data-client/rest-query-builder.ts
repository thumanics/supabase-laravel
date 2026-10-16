import { Observable, map } from 'rxjs';
import {
  FilterOperator,
  FilterValue,
  OrderOptions,
  QueryParam,
  cleanSelect,
  filterExpression,
  orderTerm,
  serializeParams
} from './query-string';
import { RestError, RestMethod, RestRequest, RestResponse } from './rest-types';

/** Sends a built request; never errors, failures come back in `error`. */
export type RestExecutor = (
  request: RestRequest
) => Observable<RestResponse<unknown>>;

export interface SelectOptions {
  /** `exact` fills `count` from the Content-Range header. */
  count?: 'exact';
  /** Only the count: HEAD request, `data` is null. */
  head?: boolean;
}

export interface UpsertOptions {
  /** Columns of the unique constraint (default: primary key). */
  onConflict?: string;
  /** Keep the existing rows instead of merging them. */
  ignoreDuplicates?: boolean;
}

const SINGLE_MEDIA_TYPE = 'application/vnd.pgrst.object+json';

type Column<T> = (keyof T & string) | string;

/**
 * Entry point of `DataClient.from(table)`: picks the operation. `T` is the
 * row, `I` and `U` the bodies of an insert/upsert and of an update (the
 * generated `Insert`/`Update` types for a table of `Database`).
 */
export class RestQueryBuilder<T, I = Partial<T>, U = Partial<T>> {
  constructor(
    private readonly table: string,
    private readonly executor: RestExecutor
  ) {}

  select(
    columns = '*',
    options: SelectOptions = {}
  ): RestFilterBuilder<T, T[]> {
    const builder = this.builder(options.head ? 'HEAD' : 'GET');
    builder.setParam('select', cleanSelect(columns));
    if (options.count) {
      builder.prefer('count', options.count);
    }
    return builder;
  }

  /** One row or several (all inserted in one transaction). */
  insert(values: I | I[]): RestFilterBuilder<T, T[]> {
    return this.builder('POST', values);
  }

  upsert(
    values: I | I[],
    options: UpsertOptions = {}
  ): RestFilterBuilder<T, T[]> {
    const builder = this.builder('POST', values);
    builder.prefer(
      'resolution',
      options.ignoreDuplicates ? 'ignore-duplicates' : 'merge-duplicates'
    );
    if (options.onConflict) {
      builder.setParam('on_conflict', cleanSelect(options.onConflict));
    }
    return builder;
  }

  /** Needs at least one filter, the API refuses unfiltered updates. */
  update(values: U): RestFilterBuilder<T, T[]> {
    return this.builder('PATCH', values);
  }

  /** Needs at least one filter, the API refuses unfiltered deletes. */
  delete(): RestFilterBuilder<T, T[]> {
    return this.builder('DELETE');
  }

  private builder(method: RestMethod, body?: unknown): RestFilterBuilder<T, T[]> {
    return new RestFilterBuilder<T, T[]>(
      { method, table: this.table, body },
      this.executor
    );
  }
}

interface BuilderState {
  method: RestMethod;
  table: string;
  body?: unknown;
}

/**
 * Filters and modifiers. The builder IS the Observable of the request:
 * subscribe to it (or pipe it) to send it; each subscription sends again.
 */
export class RestFilterBuilder<T, R = T[]> extends Observable<RestResponse<R>> {
  private readonly params: QueryParam[] = [];
  private readonly preferences = new Map<string, string>();
  private readonly extraHeaders: Record<string, string> = {};

  constructor(
    private readonly state: BuilderState,
    private readonly executor: RestExecutor
  ) {
    // `this` is not available inside super()'s arguments, so the subscribe
    // callback captures a variable that is only assigned after super():
    // it cannot be a const, and the alias is the point.
    // eslint-disable-next-line prefer-const
    let self: RestFilterBuilder<T, R> | undefined;
    super((subscriber) =>
      (self as RestFilterBuilder<T, R>).send().subscribe(subscriber)
    );
    // eslint-disable-next-line @typescript-eslint/no-this-alias
    self = this;
  }

  eq(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'eq', value);
  }

  neq(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'neq', value);
  }

  gt(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'gt', value);
  }

  gte(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'gte', value);
  }

  lt(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'lt', value);
  }

  lte(column: Column<T>, value: FilterValue): this {
    return this.filter(column, 'lte', value);
  }

  /** `%` or `*` as wildcard; case sensitive. */
  like(column: Column<T>, pattern: string): this {
    return this.filter(column, 'like', pattern);
  }

  ilike(column: Column<T>, pattern: string): this {
    return this.filter(column, 'ilike', pattern);
  }

  in(column: Column<T>, values: readonly FilterValue[]): this {
    return this.filter(column, 'in', values);
  }

  is(column: Column<T>, value: null | boolean): this {
    return this.filter(column, 'is', value);
  }

  /** `.not('name', 'in', ['a', 'b'])` → `name=not.in.(a,b)`. */
  not(
    column: Column<T>,
    operator: FilterOperator,
    value: FilterValue | readonly FilterValue[]
  ): this {
    this.params.push([column, `not.${filterExpression(operator, value)}`]);
    return this;
  }

  /** Raw PostgREST logic tree: `.or('status.eq.active,age.gt.18')`. */
  or(filters: string): this {
    this.params.push(['or', `(${cleanSelect(filters)})`]);
    return this;
  }

  /** Equality on every key of the object. */
  match(query: Partial<Record<Column<T>, FilterValue>>): this {
    for (const [column, value] of Object.entries(query)) {
      this.filter(column, 'eq', value as FilterValue);
    }
    return this;
  }

  filter(
    column: Column<T>,
    operator: FilterOperator,
    value: FilterValue | readonly FilterValue[]
  ): this {
    this.params.push([column, filterExpression(operator, value)]);
    return this;
  }

  /** Call several times to order by several columns. */
  order(column: Column<T>, options: OrderOptions = {}): this {
    const term = orderTerm(column, options);
    const existing = this.params.find(([key]) => key === 'order');
    if (existing) {
      existing[1] = `${existing[1]},${term}`;
    } else {
      this.params.push(['order', term]);
    }
    return this;
  }

  limit(count: number): this {
    return this.setParam('limit', String(count));
  }

  /** Rows `from` to `to`, both included (0-based). */
  range(from: number, to: number): this {
    this.setParam('offset', String(from));
    return this.setParam('limit', String(to - from + 1));
  }

  /**
   * After insert/update/upsert/delete: return the written rows (with the
   * given columns and embeds) instead of nothing.
   */
  select(columns = '*'): this {
    this.setParam('select', cleanSelect(columns));
    return this.prefer('return', 'representation');
  }

  /** Exactly one row, otherwise an error (PGRST116). */
  single(): Observable<RestResponse<T>> {
    this.extraHeaders['Accept'] = SINGLE_MEDIA_TYPE;
    return this.pipe(map((response) => toSingle<T>(response, false)));
  }

  /** Zero or one row; more is an error (PGRST116). */
  maybeSingle(): Observable<RestResponse<T | null>> {
    return this.pipe(map((response) => toSingle<T>(response, true)));
  }

  /** The request this builder sends (useful for tests and debugging). */
  toRequest(): RestRequest {
    const headers: Record<string, string> = { ...this.extraHeaders };
    if (this.preferences.size > 0) {
      headers['Prefer'] = [...this.preferences]
        .map(([name, value]) => `${name}=${value}`)
        .join(',');
    }
    return {
      method: this.state.method,
      table: this.state.table,
      query: serializeParams(this.params),
      headers,
      body: this.state.body
    };
  }

  /** @internal used by RestQueryBuilder */
  setParam(key: string, value: string): this {
    const existing = this.params.find(([name]) => name === key);
    if (existing) {
      existing[1] = value;
    } else {
      this.params.push([key, value]);
    }
    return this;
  }

  /** @internal used by RestQueryBuilder */
  prefer(name: string, value: string): this {
    this.preferences.set(name, value);
    return this;
  }

  private send(): Observable<RestResponse<R>> {
    return this.executor(this.toRequest()) as Observable<RestResponse<R>>;
  }
}

/**
 * Client-side singular check: the app's interceptor overwrites the Accept
 * header, so the API may answer with an array.
 */
function toSingle<T>(
  response: RestResponse<unknown>,
  allowEmpty: boolean
): RestResponse<T> {
  if (response.error || !Array.isArray(response.data)) {
    return response as RestResponse<T>;
  }

  const rows = response.data as T[];
  if (rows.length === 1 || (allowEmpty && rows.length === 0)) {
    return { ...response, data: rows[0] ?? null };
  }

  const error: RestError = {
    code: 'PGRST116',
    message: 'JSON object requested, multiple (or no) rows returned',
    details: `The result contains ${rows.length} rows`,
    hint: null
  };
  return { data: null, error, count: response.count, status: 406 };
}
