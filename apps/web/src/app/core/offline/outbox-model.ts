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
  /** Column => the value the user wants. */
  changes: Record<string, unknown>;
  /** Column => the value the device had when the FIRST edit of the column was made. */
  base: Record<string, unknown>;
  createdAt: number;
  attempts: number;
  lastError: OutboxError | null;
  state: OutboxState;
  /** Conflict only: the server's current values of the changed columns. */
  server: Record<string, unknown> | null;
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
    const holder = [...others].reverse().find((entry) => isLive(entry) && column in entry.changes);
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
    if (isLive(entry)) {
      next = { ...next, ...entry.changes };
    }
  }
  return next;
}
