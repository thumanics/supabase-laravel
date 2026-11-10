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
/** Sent as typed: a JavaScript number would round them (2^53, decimals). */
const EXACT_NUMBER_TYPES = new Set(['int8', 'numeric', 'money']);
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

/** Why an editor input cannot be sent (`studio_tables.editor.errors.<reason>`). */
export class CellInputError extends Error {
  constructor(readonly reason: 'required' | 'number' | 'json') {
    super(reason);
  }
}

/**
 * Text typed in the row editor → value sent to the Data API. An empty
 * input means `null` for a nullable column and the empty string for a
 * mandatory text column; anything else that is empty or malformed throws a
 * `CellInputError`, so the form shows the error instead of sending garbage.
 */
export function parseCellInput(
  raw: string | null | undefined,
  kind: ColumnKind,
  column: Pick<ExposedColumn, 'nullable'> & Partial<Pick<ExposedColumn, 'type'>>
): unknown {
  const text = raw ?? '';
  if (text.trim() === '') {
    if (column.nullable) {
      return null;
    }
    if (kind === 'text') {
      return text;
    }
    throw new CellInputError('required');
  }
  if (kind === 'bool') {
    return text === 'true';
  }
  if (kind === 'number') {
    if (column.type !== undefined && EXACT_NUMBER_TYPES.has(column.type)) {
      // PostgreSQL converts the text: no precision is lost on the way.
      if (!/^-?\d+(\.\d+)?$/.test(text.trim())) {
        throw new CellInputError('number');
      }
      return text.trim();
    }
    const parsed = Number(text);
    if (!Number.isFinite(parsed)) {
      throw new CellInputError('number');
    }
    return parsed;
  }
  if (kind === 'json') {
    try {
      return JSON.parse(text) as unknown;
    } catch {
      throw new CellInputError('json');
    }
  }
  return text;
}

/** Value of a row as the editor's input shows it (`''` for null). */
export function toCellInput(value: unknown, kind: ColumnKind): string {
  return formatCell(value, kind);
}

/**
 * RFC 4180 escaping. A text starting with `=`, `+`, `-`, `@`, a tab or a
 * carriage return gets a leading apostrophe, so a spreadsheet does not
 * evaluate it as a formula (CSV injection); numbers are left alone.
 */
function csvCell(text: string, neutralise = true): string {
  if (neutralise && /^[=+\-@\t\r]/.test(text)) {
    text = `'${text}`;
  }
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
        .map((column) =>
          csvCell(formatCell(row[column.name], column.kind), column.kind !== 'number')
        )
        .join(',')
    );
  }
  return `${lines.join('\r\n')}\r\n`;
}
