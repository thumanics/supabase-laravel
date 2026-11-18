/**
 * The outbox (step 3): the updates of existing rows made without a network,
 * waiting to be sent to `POST /sync/v1/push`. Pure types and functions; the
 * IndexedDB side is in `offline-store.ts`, the behaviour in `outbox.service.ts`
 * and `push.service.ts`.
 */

/**
 * - `pending`: waiting to be sent;
 * - `sending`: in a request that has not answered yet (an interrupted one is
 *   put back to `pending` and sent again with the SAME id);
 * - `conflict`: the server's value changed meanwhile; waits for the user;
 * - `rejected`: the server refused it (validation, rights, row gone); its
 *   optimistic change was rolled back; waits for the user to dismiss it.
 */
export type OutboxState = 'pending' | 'sending' | 'conflict' | 'rejected';

export interface OutboxError {
  code: string;
  message: string;
  details: string | null;
}

/** What an entry does. An entry written before step 4 has no `kind`: it is an update. */
export type OutboxKind = 'update' | 'insert' | 'delete';

/** The code the server gives a change whose creation was not accepted (same batch). */
export const DEPENDENCY_CODE = 'SYNC070';

export interface OutboxEntry {
  /** Local order of recording (the key of the store); absent before it is stored. */
  seq?: number;
  /** The idempotency key the server knows this mutation by (a UUID made here). */
  id: string;
  /** Who made the edit, as text. A session of anybody else never sees nor sends it. */
  userId: string;
  table: string;
  /** Primary key of the row, as text. */
  key: string;
  /** `update` when absent. */
  kind?: OutboxKind;
  /**
   * update: column => the value the user wants. insert: the values of the new
   * row (the key is `key`). delete: empty.
   */
  changes: Record<string, unknown>;
  /**
   * update: column => the value the device had when the FIRST edit of the
   * column was made. delete: what the device knew of the row (the ORIGINAL
   * values when an update came first), sent as the `base`; empty = delete
   * whatever the row became. insert: empty.
   */
  base: Record<string, unknown>;
  /** delete only: the row as it was before the optimistic delete (to put it back). */
  previous?: Record<string, unknown>;
  createdAt: number;
  attempts: number;
  lastError: OutboxError | null;
  state: OutboxState;
  /** Conflict only: the server's current values of the changed columns (a delete: the whole row). */
  server: Record<string, unknown> | null;
  /**
   * Step 5, conflict only: the columns of the same edit the server applied on
   * its own (they left `changes` and `base`); what stays is what conflicts.
   */
  merged?: string[];
}

export function kindOf(entry: OutboxEntry): OutboxKind {
  return entry.kind ?? 'update';
}

/** Entries that still stand for a change shown on screen. */
export function isLive(entry: OutboxEntry): boolean {
  return entry.state !== 'rejected';
}

/** The same value, whatever the spelling (`5`, `"5"`; `null`, `undefined`). */
export function sameValue(a: unknown, b: unknown): boolean {
  return normal(a) === normal(b);
}

function normal(value: unknown): string {
  if (value === undefined || value === null) {
    return 'null';
  }
  if (typeof value === 'boolean') {
    return value ? 'n:1' : 'n:0';
  }
  if (typeof value === 'number') {
    return `n:${value}`;
  }
  if (typeof value === 'string') {
    return value.trim() !== '' && /^-?\d+(\.\d+)?$/.test(value) ? `n:${Number(value)}` : `s:${value}`;
  }
  return `j:${JSON.stringify(value)}`;
}

/**
 * Puts `values` of `columns` into a copy of `row`, except the columns another
 * live mutation of the same row still wants to change: those keep that
 * mutation's value (the last one recorded wins, as it will on the server).
 */
export function restoreColumns(
  row: Record<string, unknown>,
  columns: string[],
  values: Record<string, unknown>,
  others: OutboxEntry[]
): Record<string, unknown> {
  const next = { ...row };
  for (const column of columns) {
    const holder = [...others].reverse().find((entry) => isLive(entry) && kindOf(entry) !== 'delete' && column in entry.changes);
    if (holder !== undefined) {
      next[column] = holder.changes[column];
    } else if (column in values) {
      next[column] = values[column];
    }
  }
  return next;
}

/** A server row with the live mutations of the device laid over it. */
export function overlayRow(row: Record<string, unknown>, entries: OutboxEntry[]): Record<string, unknown> {
  let next = row;
  for (const entry of entries) {
    if (isLive(entry) && kindOf(entry) !== 'delete') {
      next = { ...next, ...entry.changes };
    }
  }
  return next;
}

/**
 * The tables whose rows may be created without a network, and how their keys
 * are made. `int`: reserved ids handed out by the server (`POST /sync/v1/reserve`,
 * see `IdPoolService`); `uuid`: made on the device. MUST match
 * `sync.push.tables.<table>.operations` of the API.
 */
export const OUTBOX_INSERT_TABLES: Readonly<Record<string, 'int' | 'uuid'>> = { categories: 'int' };

/** The tables whose rows may be deleted without a network. Same rule. */
export const OUTBOX_DELETE_TABLES: readonly string[] = ['categories'];

/**
 * The columns a delete compares with the server's row (its `base`), per table: the
 * real columns that are the user's data. The local row is the API Resource's
 * output, which also holds computed keys (`display_name`...) and timestamps
 * that are not columns: they are never sent. A table not listed sends the plain
 * values of the row; the server ignores what is not a column either way.
 */
export const OUTBOX_BASE_COLUMNS: Readonly<Record<string, readonly string[]>> = {
  categories: ['name', 'icon', 'navigation_type', 'order']
};

// ---------------------------------------------------------------------------
// Step 5: per-column merge, manual resolution, history
// ---------------------------------------------------------------------------

/**
 * The columns that must be resolved together (a start and an end date): a
 * conflict on one of them is a conflict of the whole group. MUST match
 * `sync.push.tables.<table>.groups` of the API.
 */
export const OUTBOX_GROUPS: Readonly<Record<string, readonly (readonly string[])[]>> = { categories: [] };

/**
 * The columns a user may TYPE a replacement value for, per table, and what
 * they hold. A column not listed can only be resolved with a side that
 * already exists ("mine" or "the server's"). The value is validated by the
 * server like any other change (allow-list, Form Request).
 */
export const OUTBOX_COLUMN_TYPES: Readonly<Record<string, Readonly<Record<string, 'text' | 'number'>>>> = {
  categories: { name: 'text', icon: 'text', navigation_type: 'text', order: 'number' }
};

/** Longest typed text kept; the server's own limit of the column is the real one. */
export const OUTBOX_TEXT_MAX = 255;

/** One column's resolution: keep mine, take the server's, or a value typed by the user. */
export type Choice = { mode: 'mine' } | { mode: 'server' } | { mode: 'custom'; value: string | number };

/** What the server says about a column changed on both sides. */
export interface ConflictDetail {
  mine: unknown;
  server: unknown;
  /** false: the API does not show this column to the caller, `server` is not a value. */
  exposed: boolean;
}

/** The members of the group `column` belongs to (itself alone when it has none). */
export function groupOf(table: string, column: string): string[] {
  return [...(OUTBOX_GROUPS[table]?.find((group) => group.includes(column)) ?? [column])];
}

/** The typed text of a field as the value of a column, or null when it is not one. */
export function parseTyped(table: string, column: string, raw: string): string | number | null {
  const type = OUTBOX_COLUMN_TYPES[table]?.[column];
  if (type === 'text') {
    return raw.length > 0 && raw.length <= OUTBOX_TEXT_MAX ? raw : null;
  }
  if (type === 'number') {
    return /^-?\d{1,15}$/.test(raw.trim()) ? Number(raw.trim()) : null;
  }
  return null;
}

/** Whether a stored typed value is acceptable for the column (the store checks what a screen gives). */
export function isTypedValue(table: string, column: string, value: unknown): value is string | number {
  const type = OUTBOX_COLUMN_TYPES[table]?.[column];
  if (type === 'text') {
    return typeof value === 'string' && value.length > 0 && value.length <= OUTBOX_TEXT_MAX;
  }
  if (type === 'number') {
    return typeof value === 'number' && Number.isSafeInteger(value);
  }
  return false;
}

export function pickColumns(source: Record<string, unknown>, columns: readonly string[]): Record<string, unknown> {
  const picked: Record<string, unknown> = {};
  for (const column of columns) {
    if (column in source) {
      picked[column] = source[column];
    }
  }
  return picked;
}

/** Applied changes kept for the user to see, per user. */
export const HISTORY_CAP = 50;

/** A mutation the server applied, kept short: what was sent, not the row. */
export interface HistoryItem {
  seq?: number;
  userId: string;
  /** The mutation id. */
  id: string;
  at: number;
  table: string;
  key: string;
  kind: OutboxKind;
  /** column => value sent (an update or a creation); empty for a deletion. Long texts are cut. */
  values: Record<string, unknown>;
  /** Some columns were applied and others were left in conflict. */
  merged: boolean;
}

const HISTORY_TEXT_MAX = 120;

/** The plain, short form of values kept in the history (objects are dropped, texts cut). */
export function historyValues(values: Record<string, unknown>): Record<string, unknown> {
  const kept: Record<string, unknown> = {};
  for (const [column, value] of Object.entries(values).slice(0, 30)) {
    if (value === null || typeof value === 'number' || typeof value === 'boolean') {
      kept[column] = value;
    } else if (typeof value === 'string') {
      kept[column] = value.length > HISTORY_TEXT_MAX ? `${value.slice(0, HISTORY_TEXT_MAX)}…` : value;
    }
  }
  return kept;
}

/** A conflict that waited for the user with some columns already applied by the server. */
export function isMerged(entry: OutboxEntry): boolean {
  return entry.state === 'conflict' && (entry.merged?.length ?? 0) > 0;
}
