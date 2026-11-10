import { ColumnKind, ExposedColumn, GridRow } from './studio-tables.model';

const NUMBER_TYPES = new Set([
  'int2',
  'int4',
  'int8',
  'float4',
  'float8',
  'numeric',
  'money',
  'oid'
]);
const DATE_TYPES = new Set(['date', 'timestamp', 'timestamptz']);
const JSON_TYPES = new Set(['json', 'jsonb']);

/**
 * Rendering/editing kind of a column, from its PostgreSQL type (the same
 * families `TypeMap` of packages/rest uses for the TypeScript types).
 * Arrays, enums and every other type are plain text (arrays and enums are
 * shown as JSON / their label).
 */
export function columnKind(column: ExposedColumn): ColumnKind {
  if (column.array) {
    return 'json';
  }
  if (NUMBER_TYPES.has(column.type)) {
    return 'number';
  }
  if (column.type === 'bool') {
    return 'bool';
  }
  if (DATE_TYPES.has(column.type)) {
    return 'date';
  }
  if (JSON_TYPES.has(column.type)) {
    return 'json';
  }
  return 'text';
}

/** Text shown in a grid cell (and exported to CSV). */
export function formatCell(value: unknown, kind: ColumnKind): string {
  if (value === null || value === undefined) {
    return '';
  }
  if (kind === 'json' || typeof value === 'object') {
    return JSON.stringify(value);
  }
  if (kind === 'bool') {
    return value ? 'true' : 'false';
  }
  return String(value);
}

/**
 * Value typed in the row editor → value sent to the Data API. An empty
 * input means `null` for a nullable column, and is left out otherwise
 * (the database default applies). Throws on invalid JSON / numbers so the
 * form can show the error instead of sending garbage.
 */
export function parseCellInput(
  raw: string | boolean | null | undefined,
  kind: ColumnKind,
  column: ExposedColumn
): { value: unknown; present: boolean } {
  if (kind === 'bool') {
    if (raw === '' || raw === null || raw === undefined) {
      return column.nullable ? { value: null, present: true } : { value: false, present: true };
    }
    return { value: raw === true || raw === 'true', present: true };
  }

  const text = raw === null || raw === undefined ? '' : String(raw);
  if (text.trim() === '') {
    return column.nullable
      ? { value: null, present: true }
      : { value: undefined, present: false };
  }
  if (kind === 'number') {
    const parsed = Number(text);
    if (!Number.isFinite(parsed)) {
      throw new Error(`"${text}" is not a number`);
    }
    return { value: parsed, present: true };
  }
  if (kind === 'json') {
    return { value: JSON.parse(text) as unknown, present: true };
  }
  return { value: text, present: true };
}

/** Value of a row as the editor's input shows it. */
export function toCellInput(value: unknown, kind: ColumnKind): string | boolean {
  if (kind === 'bool') {
    return value === true;
  }
  return formatCell(value, kind);
}

function csvCell(text: string): string {
  return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

/** RFC 4180 CSV of the given rows, one column per name, header first. */
export function toCsv(
  rows: GridRow[],
  columns: { name: string; kind: ColumnKind }[]
): string {
  const lines = [columns.map((column) => csvCell(column.name)).join(',')];
  for (const row of rows) {
    lines.push(
      columns
        .map((column) => csvCell(formatCell(row[column.name], column.kind)))
        .join(',')
    );
  }
  return `${lines.join('\r\n')}\r\n`;
}
