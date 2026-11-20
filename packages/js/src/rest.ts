import { RestError } from './errors.js';
import { Transport, joinUrl } from './http.js';
import {
  FilterOperator,
  FilterValue,
  OrderOptions,
  QueryParam,
  cleanSelect,
  filterExpression,
  orderTerm,
  parseContentRange,
  serializeParams
} from './rest-query-string.js';

/** Outcome of a data request: never thrown, always returned (supabase-js style). */
export interface RestResponse<T> {
  data: T | null;
  error: RestError | null;
  /** Filled by `count: 'exact'` (Content-Range header). */
  count: number | null;
  status: number;
  statusText: string;
}

export type RestMethod = 'GET' | 'HEAD' | 'POST' | 'PATCH' | 'DELETE';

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

export interface RpcOptions {
  count?: 'exact';
  head?: boolean;
}

/** What a builder hands to the transport (also useful in tests). */
export interface RestRequest {
  method: RestMethod;
  /** Path under /rest/v1, e.g. `users` or `rpc/match_documents`. */
  path: string;
  query: string;
  headers: Record<string, string>;
  body?: unknown;
}

export type Executor = (request: RestRequest, signal: AbortSignal | undefined) => Promise<RestResponse<unknown>>;

const SINGLE_MEDIA_TYPE = 'application/vnd.pgrst.object+json';

type Column<T> = (keyof T & string) | string;
type Mode = 'many' | 'single' | 'maybeSingle';

/**
 * Entry point of `client.from(table)`: picks the operation. `T` is the row,
 * `I` the body of an insert/upsert and `U` the body of an update (the
 * generated `Insert` / `Update` types of a table of `Database`).
 */
export class RestQueryBuilder<T, I = Partial<T>, U = Partial<T>> {
  constructor(
    private readonly table: string,
    private readonly executor: Executor
  ) {}

  select(columns = '*', options: SelectOptions = {}): RestFilterBuilder<T, T[]> {
    const builder = this.builder(options.head ? 'HEAD' : 'GET');
    builder.setParam('select', cleanSelect(columns));
    if (options.count) {
      builder.prefer('count', options.count);
    }
    return builder;
  }

  /** One row or several, inserted in one transaction. */
  insert(values: I | I[]): RestFilterBuilder<T, T[]> {
    return this.builder('POST', values);
  }

  upsert(values: I | I[], options: UpsertOptions = {}): RestFilterBuilder<T, T[]> {
    const builder = this.builder('POST', values);
    builder.prefer('resolution', options.ignoreDuplicates ? 'ignore-duplicates' : 'merge-duplicates');
    if (options.onConflict) {
      builder.setParam('on_conflict', cleanSelect(options.onConflict));
    }
    return builder;
  }

  /** Needs at least one filter: the API refuses unfiltered updates (`21000`). */
  update(values: U): RestFilterBuilder<T, T[]> {
    return this.builder('PATCH', values);
  }

  /** Needs at least one filter: the API refuses unfiltered deletes (`21000`). */
  delete(): RestFilterBuilder<T, T[]> {
    return this.builder('DELETE');
  }

  private builder(method: RestMethod, body?: unknown): RestFilterBuilder<T, T[]> {
    return new RestFilterBuilder<T, T[]>({ method, path: encodeURIComponent(this.table), body }, this.executor);
  }
}

interface BuilderState {
  method: RestMethod;
  path: string;
  body?: unknown;
}

/**
 * Filters and modifiers. The builder is a thenable: `await` it (or call
 * `.then`) to send the request; each `await` sends it again.
 */
export class RestFilterBuilder<T, R = T[]> implements PromiseLike<RestResponse<R>> {
  private readonly params: QueryParam[] = [];
  private readonly preferences = new Map<string, string>();
  private readonly extraHeaders: Record<string, string> = {};
  private mode: Mode = 'many';
  private signal: AbortSignal | undefined;
  private throwing = false;

  constructor(
    private readonly state: BuilderState,
    private readonly executor: Executor
  ) {}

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

  /** `.not('name', 'in', ['a', 'b'])` gives `name=not.in.(a,b)`. */
  not(column: Column<T>, operator: FilterOperator, value: FilterValue | readonly FilterValue[]): this {
    this.params.push([column, `not.${filterExpression(operator, value)}`]);
    return this;
  }

  /** Raw PostgREST logic tree: `.or('status.eq.active,age.gt.18')`. */
  or(filters: string): this {
    this.params.push(['or', `(${cleanSelect(filters)})`]);
    return this;
  }

  /** Raw `and=(...)` logic tree. */
  and(filters: string): this {
    this.params.push(['and', `(${cleanSelect(filters)})`]);
    return this;
  }

  /** Equality on every key of the object. */
  match(query: Partial<Record<Column<T>, FilterValue>>): this {
    for (const [column, value] of Object.entries(query)) {
      this.filter(column, 'eq', value as FilterValue);
    }
    return this;
  }

  filter(column: Column<T>, operator: FilterOperator, value: FilterValue | readonly FilterValue[]): this {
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
   * given columns and embeds) instead of nothing. Before a read it just
   * changes the columns.
   */
  select(columns = '*'): this {
    this.setParam('select', cleanSelect(columns));
    if (this.state.method !== 'GET' && this.state.method !== 'HEAD') {
      this.prefer('return', 'representation');
    }
    return this;
  }

  /** Exactly one row, otherwise error `PGRST116`. */
  single(): RestFilterBuilder<T, T> {
    this.mode = 'single';
    this.extraHeaders['Accept'] = SINGLE_MEDIA_TYPE;
    return this as unknown as RestFilterBuilder<T, T>;
  }

  /** Zero or one row; more is an error (`PGRST116`). */
  maybeSingle(): RestFilterBuilder<T, T | null> {
    this.mode = 'maybeSingle';
    return this as unknown as RestFilterBuilder<T, T | null>;
  }

  abortSignal(signal: AbortSignal): this {
    this.signal = signal;
    return this;
  }

  /** The promise rejects with the `RestError` instead of resolving `{ error }`. */
  throwOnError(): this {
    this.throwing = true;
    return this;
  }

  setHeader(name: string, value: string): this {
    this.extraHeaders[name] = value;
    return this;
  }

  /** The request this builder sends (tests, debugging). */
  toRequest(): RestRequest {
    const headers: Record<string, string> = { ...this.extraHeaders };
    if (this.preferences.size > 0) {
      headers['Prefer'] = [...this.preferences].map(([name, value]) => `${name}=${value}`).join(',');
    }
    return {
      method: this.state.method,
      path: this.state.path,
      query: serializeParams(this.params),
      headers,
      body: this.state.body
    };
  }

  /** @internal */
  setParam(key: string, value: string): this {
    const existing = this.params.find(([name]) => name === key);
    if (existing) {
      existing[1] = value;
    } else {
      this.params.push([key, value]);
    }
    return this;
  }

  /** @internal */
  prefer(name: string, value: string): this {
    this.preferences.set(name, value);
    return this;
  }

  then<A = RestResponse<R>, B = never>(
    onfulfilled?: ((value: RestResponse<R>) => A | PromiseLike<A>) | null,
    onrejected?: ((reason: unknown) => B | PromiseLike<B>) | null
  ): Promise<A | B> {
    return this.execute().then(onfulfilled, onrejected);
  }

  private async execute(): Promise<RestResponse<R>> {
    const raw = await this.executor(this.toRequest(), this.signal);
    const response = (this.mode === 'many' ? raw : toSingle(raw, this.mode === 'maybeSingle')) as RestResponse<R>;
    if (this.throwing && response.error) {
      throw response.error;
    }
    return response;
  }
}

/** Client-side singular check: a proxy may answer with an array. */
function toSingle(response: RestResponse<unknown>, allowEmpty: boolean): RestResponse<unknown> {
  if (response.error || !Array.isArray(response.data)) {
    return response;
  }
  const rows = response.data;
  if (rows.length === 1 || (allowEmpty && rows.length === 0)) {
    return { ...response, data: rows[0] ?? null };
  }
  const error = new RestError('JSON object requested, multiple (or no) rows returned', 406, 'PGRST116', null, `The result contains ${rows.length} rows`);
  return { ...response, data: null, error, status: 406 };
}

/** The sender of the builders: one HTTP call, `{ data, error }` out. */
export function createExecutor(baseUrl: string, transport: Transport<RestError>): Executor {
  return async (request, signal) => {
    try {
      const response = await transport.raw(joinUrl(baseUrl, request.path), {
        method: request.method,
        query: request.query,
        headers: request.headers,
        json: request.body,
        signal
      });
      const text = request.method === 'HEAD' ? '' : await response.text();
      return {
        data: text === '' ? null : JSON.parse(text),
        error: null,
        count: parseContentRange(response.headers.get('Content-Range')),
        status: response.status,
        statusText: response.statusText
      };
    } catch (cause) {
      const error = cause instanceof RestError ? cause : new RestError(cause instanceof Error ? cause.message : String(cause), 0, 'network_error');
      return { data: null, error, count: null, status: error.status, statusText: '' };
    }
  };
}

/** Builds the `rpc()` builder: POST `rpc/{fn}` (GET with `head`). */
export function createRpc<T>(fn: string, args: Record<string, unknown>, options: RpcOptions, executor: Executor): RestFilterBuilder<T, T[]> {
  const builder = new RestFilterBuilder<T, T[]>(
    { method: options.head ? 'HEAD' : 'POST', path: `rpc/${encodeURIComponent(fn)}`, body: options.head ? undefined : args },
    executor
  );
  if (options.count) {
    builder.prefer('count', options.count);
  }
  return builder;
}
