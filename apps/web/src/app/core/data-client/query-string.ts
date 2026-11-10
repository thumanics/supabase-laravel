/**
 * Pure helpers that build the PostgREST query string understood by
 * /rest/v1 (same encoding rules as @supabase/postgrest-js).
 *
 * No Angular or rxjs import here: the file is unit-testable on its own.
 */

export type FilterOperator =
  | 'eq'
  | 'neq'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte'
  | 'like'
  | 'ilike'
  | 'in'
  | 'is';

export type FilterValue = string | number | boolean | Date | null;

/** One query parameter; keys may repeat (`age=gte.18&age=lte.65`). */
export type QueryParam = [key: string, value: string];

export interface OrderOptions {
  ascending?: boolean;
  nullsFirst?: boolean;
}

/** Characters that must be quoted inside `in.(...)` lists and logic trees. */
const RESERVED = /[,()"\\]/;

export function formatValue(value: FilterValue): string {
  if (value === null) {
    return 'null';
  }
  if (value instanceof Date) {
    return value.toISOString();
  }
  return String(value);
}

/** Quotes a value when it contains a reserved character. */
export function quoteValue(value: FilterValue): string {
  const formatted = formatValue(value);
  if (value === null || !RESERVED.test(formatted)) {
    return formatted;
  }
  return `"${formatted.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"`;
}

export function formatList(values: readonly FilterValue[]): string {
  return `(${values.map((value) => quoteValue(value)).join(',')})`;
}

/** `operator.value` part of a filter, e.g. `in.(a,b)` or `is.null`. */
export function filterExpression(
  operator: FilterOperator,
  value: FilterValue | readonly FilterValue[]
): string {
  if (operator === 'in') {
    const values = Array.isArray(value) ? value : [value as FilterValue];
    return `in.${formatList(values)}`;
  }
  if (Array.isArray(value)) {
    throw new Error(`The "${operator}" filter takes a single value.`);
  }
  return `${operator}.${formatValue(value as FilterValue)}`;
}

/**
 * Removes whitespace outside double quotes, like postgrest-js does. Inside
 * quotes a backslash escapes the next character (`\"` does not close).
 */
export function cleanSelect(columns: string): string {
  let quoted = false;
  let escaped = false;
  let result = '';
  for (const char of columns) {
    if (escaped) {
      escaped = false;
      result += char;
      continue;
    }
    if (quoted && char === '\\') {
      escaped = true;
      result += char;
      continue;
    }
    if (char === '"') {
      quoted = !quoted;
    }
    if (!quoted && /\s/.test(char)) {
      continue;
    }
    result += char;
  }
  return result;
}

export function orderTerm(column: string, options: OrderOptions = {}): string {
  const direction = options.ascending === false ? 'desc' : 'asc';
  const nulls =
    options.nullsFirst === undefined
      ? ''
      : options.nullsFirst
        ? '.nullsfirst'
        : '.nullslast';
  return `${column}.${direction}${nulls}`;
}

/** Encodes the parameters keeping their order and repeated keys. */
export function serializeParams(params: readonly QueryParam[]): string {
  return params
    .map(
      ([key, value]) =>
        `${encodeURIComponent(key)}=${encodeURIComponent(value)}`
    )
    .join('&');
}

/** Total row count of a `Content-Range` header (`0-9/42`), when known. */
export function parseContentRange(header: string | null): number | null {
  if (!header) {
    return null;
  }
  const total = header.split('/')[1];
  if (total === undefined || total === '*') {
    return null;
  }
  const count = Number(total);
  return Number.isFinite(count) ? count : null;
}
