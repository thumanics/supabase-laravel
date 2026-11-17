import { RestRequest } from '../data-client/rest-types';

/**
 * A small evaluator of Data API reads over the local copy of one table.
 *
 * Supported (anything else is refused with `parseLocalQuery() === null` and
 * the caller falls back to the per-query copy of step 1):
 *
 * - `GET` only; `select=*` or a list of plain columns (no embeds, aliases,
 *   casts, JSON paths);
 * - filters on plain columns: `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `in`,
 *   `is` (`null`, `true`, `false`), several filters on a column or on
 *   different columns are ANDed; no `not.`, `or`, `and`, `like`, `ilike`;
 * - `order=` on plain columns (`asc`/`desc`, `nullsfirst`/`nullslast`), the
 *   primary key as the last tie-break like the server does;
 * - `limit` and `offset`;
 * - `Prefer: count=exact|planned|estimated` (the count of the filtered rows
 *   before `limit`/`offset`).
 *
 * Not supported: the `Range` header, the single-object `Accept`, HEAD,
 * a column the rows do not have (the server would answer an error).
 */
export interface LocalQuery {
  columns: string[] | null;
  filters: LocalFilter[];
  order: LocalOrder[];
  limit: number | null;
  offset: number;
  count: boolean;
}

export interface LocalFilter {
  column: string;
  operator: 'eq' | 'neq' | 'gt' | 'gte' | 'lt' | 'lte' | 'in' | 'is';
  /** The operand as the query string carries it (text); a list for `in`. */
  value: string | string[];
}

export interface LocalOrder {
  column: string;
  descending: boolean;
  /** Null: PostgreSQL's default (nulls last when ascending, first when descending). */
  nullsFirst: boolean | null;
}

const COLUMN = /^[A-Za-z_][A-Za-z0-9_]*$/;
const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'is'] as const;
const RESERVED_KEYS = ['select', 'order', 'limit', 'offset'];

/** The local form of a read, or null when the evaluator cannot answer it faithfully. */
export function parseLocalQuery(request: RestRequest): LocalQuery | null {
  if (request.method !== 'GET') {
    return null;
  }
  const headers = lowerCase(request.headers);
  if ('range' in headers || (headers['accept'] ?? '').includes('pgrst.object')) {
    return null;
  }
  const prefer = headers['prefer'] ?? '';
  const count = /(^|[,\s])count=(exact|planned|estimated)\b/.test(prefer);

  const query: LocalQuery = { columns: null, filters: [], order: [], limit: null, offset: 0, count };

  for (const part of request.query.split('&')) {
    if (part === '') {
      continue;
    }
    const separator = part.indexOf('=');
    if (separator < 0) {
      return null;
    }
    const key = decode(part.slice(0, separator));
    const value = decode(part.slice(separator + 1));
    if (key === null || value === null) {
      return null;
    }

    if (key === 'select') {
      if (value !== '*' && value !== '') {
        const columns = value.split(',');
        if (!columns.every((column) => COLUMN.test(column))) {
          return null;
        }
        query.columns = columns;
      }
    } else if (key === 'order') {
      const orders = parseOrder(value);
      if (orders === null) {
        return null;
      }
      query.order.push(...orders);
    } else if (key === 'limit' || key === 'offset') {
      if (!/^\d+$/.test(value)) {
        return null;
      }
      if (key === 'limit') {
        query.limit = Number(value);
      } else {
        query.offset = Number(value);
      }
    } else if (COLUMN.test(key) && !RESERVED_KEYS.includes(key)) {
      const filter = parseFilter(key, value);
      if (filter === null) {
        return null;
      }
      query.filters.push(filter);
    } else {
      // `or`, `and`, `not`, a JSON path, an embedded filter...
      return null;
    }
  }
  return query;
}

/**
 * Evaluates a read over the rows of a table. Null when a column the query
 * names is not in the rows (the server would answer an error: the caller
 * falls back).
 */
export function evaluateLocalQuery(
  rows: readonly Record<string, unknown>[],
  query: LocalQuery,
  primaryKey: string
): { data: Record<string, unknown>[]; count: number | null } | null {
  const sample = rows[0];
  if (sample !== undefined) {
    const named = [...query.filters.map((f) => f.column), ...query.order.map((o) => o.column), ...(query.columns ?? [])];
    if (!named.every((column) => column in sample)) {
      return null;
    }
  }

  const matching = rows.filter((row) => query.filters.every((filter) => matches(row, filter)));
  const order: LocalOrder[] = [...query.order];
  if (!order.some((term) => term.column === primaryKey)) {
    order.push({ column: primaryKey, descending: false, nullsFirst: null });
  }
  const sorted = [...matching].sort((a, b) => {
    for (const term of order) {
      const result = compareBy(a[term.column], b[term.column], term);
      if (result !== 0) {
        return result;
      }
    }
    return 0;
  });

  const end = query.limit === null ? undefined : query.offset + query.limit;
  const page = sorted.slice(query.offset, end);
  const data = query.columns === null ? page : page.map((row) => pick(row, query.columns as string[]));
  return { data, count: query.count ? matching.length : null };
}

function parseFilter(column: string, expression: string): LocalFilter | null {
  const dot = expression.indexOf('.');
  if (dot < 0) {
    return null;
  }
  const operator = expression.slice(0, dot);
  const operand = expression.slice(dot + 1);
  if (!(OPERATORS as readonly string[]).includes(operator)) {
    return null;
  }
  const typed = operator as LocalFilter['operator'];
  if (typed === 'in') {
    const list = parseList(operand);
    return list === null ? null : { column, operator: typed, value: list };
  }
  if (typed === 'is' && !['null', 'true', 'false'].includes(operand)) {
    return null;
  }
  return { column, operator: typed, value: operand };
}

/** `(a,b,"c d")` as the Data API writes `in.` lists. */
function parseList(text: string): string[] | null {
  if (!text.startsWith('(') || !text.endsWith(')')) {
    return null;
  }
  const body = text.slice(1, -1);
  const items: string[] = [];
  let current = '';
  let quoted = false;
  let wasQuoted = false;
  for (let i = 0; i < body.length; i++) {
    const char = body[i];
    if (quoted) {
      if (char === '\\' && i + 1 < body.length) {
        current += body[++i];
      } else if (char === '"') {
        quoted = false;
      } else {
        current += char;
      }
    } else if (char === '"') {
      quoted = true;
      wasQuoted = true;
    } else if (char === ',') {
      items.push(current);
      current = '';
      wasQuoted = false;
    } else {
      current += char;
    }
  }
  if (quoted) {
    return null;
  }
  if (body !== '' || wasQuoted) {
    items.push(current);
  }
  return items;
}

function parseOrder(text: string): LocalOrder[] | null {
  const terms: LocalOrder[] = [];
  for (const term of text.split(',')) {
    const [column, ...modifiers] = term.split('.');
    if (!COLUMN.test(column)) {
      return null;
    }
    const order: LocalOrder = { column, descending: false, nullsFirst: null };
    for (const modifier of modifiers) {
      if (modifier === 'asc') {
        order.descending = false;
      } else if (modifier === 'desc') {
        order.descending = true;
      } else if (modifier === 'nullsfirst') {
        order.nullsFirst = true;
      } else if (modifier === 'nullslast') {
        order.nullsFirst = false;
      } else {
        return null;
      }
    }
    terms.push(order);
  }
  return terms;
}

function matches(row: Record<string, unknown>, filter: LocalFilter): boolean {
  const value = row[filter.column];
  if (filter.operator === 'is') {
    return filter.value === 'null' ? value === null || value === undefined : value === (filter.value === 'true');
  }
  if (value === null || value === undefined) {
    // SQL: a comparison with NULL is never true (neq included).
    return false;
  }
  if (filter.operator === 'in') {
    return (filter.value as string[]).some((item) => equal(value, item));
  }
  const operand = filter.value as string;
  switch (filter.operator) {
    case 'eq':
      return equal(value, operand);
    case 'neq':
      return !equal(value, operand);
    default: {
      const order = compareOperand(value, operand);
      if (order === null) {
        return false;
      }
      return filter.operator === 'gt' ? order > 0 : filter.operator === 'gte' ? order >= 0 : filter.operator === 'lt' ? order < 0 : order <= 0;
    }
  }
}

function equal(value: unknown, operand: string): boolean {
  if (typeof value === 'number') {
    return Number(operand) === value && operand.trim() !== '';
  }
  if (typeof value === 'boolean') {
    return String(value) === operand;
  }
  return String(value) === operand;
}

function compareOperand(value: unknown, operand: string): number | null {
  if (typeof value === 'number') {
    const number = Number(operand);
    return Number.isNaN(number) || operand.trim() === '' ? null : value - number;
  }
  const text = String(value);
  return text < operand ? -1 : text > operand ? 1 : 0;
}

function compareBy(a: unknown, b: unknown, term: LocalOrder): number {
  const aNull = a === null || a === undefined;
  const bNull = b === null || b === undefined;
  if (aNull || bNull) {
    if (aNull && bNull) {
      return 0;
    }
    const nullsFirst = term.nullsFirst ?? term.descending;
    return aNull === nullsFirst ? -1 : 1;
  }
  let result: number;
  if (typeof a === 'number' && typeof b === 'number') {
    result = a - b;
  } else if (typeof a === 'boolean' && typeof b === 'boolean') {
    result = Number(a) - Number(b);
  } else {
    const left = String(a);
    const right = String(b);
    result = left < right ? -1 : left > right ? 1 : 0;
  }
  return term.descending ? -result : result;
}

function pick(row: Record<string, unknown>, columns: string[]): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const column of columns) {
    out[column] = row[column];
  }
  return out;
}

function lowerCase(headers: Record<string, string>): Record<string, string> {
  const out: Record<string, string> = {};
  for (const [name, value] of Object.entries(headers)) {
    out[name.toLowerCase()] = value;
  }
  return out;
}

function decode(text: string): string | null {
  try {
    return decodeURIComponent(text);
  } catch {
    return null;
  }
}
