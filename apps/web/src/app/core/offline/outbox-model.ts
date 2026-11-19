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
  /** Step 6: the person chose to send this change although it is older than `OUTBOX_STALE_DAYS`. */
  sendAnyway?: boolean;
  /** Step 7, a creation of a table the application serves itself: the slug of the module the record belongs to. */
  scope?: string;
  /**
   * Files (ids of `QueuedUpload`) this change refers to: it is not sent before every one of them was uploaded.
   * An id the queue no longer holds was uploaded; a refused or abandoned file refuses the change with its reason.
   */
  dependsOn?: string[];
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
 * Step 7: the records of the runtime modules. The table is served by the application, not by the Data API; a row
 * travels FLAT: the columns of the record and one `data__<field key>` column per declared field of its module, so
 * that the conflict check, the per-column merge and the resolution of every other table apply to the KEYS of a
 * record's document. MUST match `App\Sync\ModuleRecordsSource` of the API.
 */
export const MODULE_RECORDS_TABLE = 'module_records';
export const MODULE_COLUMN_PREFIX = 'data__';

/** The name a person knows a column by: the field key for a record of a module, the column otherwise. */
export function columnLabel(table: string, column: string): string {
  return table === MODULE_RECORDS_TABLE && column.startsWith(MODULE_COLUMN_PREFIX) ? column.slice(MODULE_COLUMN_PREFIX.length) : column;
}

/**
 * The tables whose rows may be created without a network, and how their keys
 * are made. `int`: reserved ids handed out by the server (`POST /sync/v1/reserve`,
 * see `IdPoolService`); `uuid`: made on the device. MUST match
 * `sync.push.tables.<table>.operations` of the API.
 */
export const OUTBOX_INSERT_TABLES: Readonly<Record<string, 'int' | 'uuid'>> = { categories: 'int', [MODULE_RECORDS_TABLE]: 'int' };

/** The tables whose rows may be deleted without a network. Same rule. */
export const OUTBOX_DELETE_TABLES: readonly string[] = ['categories', MODULE_RECORDS_TABLE];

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

// ---------------------------------------------------------------------------
// Step 6: age, size and old formats
// ---------------------------------------------------------------------------

/**
 * Days after which a queued change is NOT sent on its own: the server keeps the
 * ledger that recognises a change sent twice for `sync.push.retention_days`
 * (45), so a change older than that could be applied a second time if its first
 * answer was lost. MUST NOT exceed `sync.push.retention_days` of the API. The
 * person decides ("send anyway" / "abandon").
 */
export const OUTBOX_STALE_DAYS = 45;
export const OUTBOX_STALE_MS = OUTBOX_STALE_DAYS * 24 * 60 * 60 * 1000;

/** The outbox of one user is capped: beyond it a new offline write is refused ("reconnect"). */
export const OUTBOX_MAX_ENTRIES = 500;
export const OUTBOX_MAX_BYTES = 5 * 1024 * 1024;

/** Whether a change waited so long that it must not be sent without the person's say. */
export function isStaleEntry(entry: OutboxEntry, now: number): boolean {
  return entry.state === 'pending' && entry.sendAnyway !== true && now - entry.createdAt > OUTBOX_STALE_MS;
}

/** Size estimate of an entry (two bytes per character, what a JS string costs). */
export function entryBytes(entry: OutboxEntry): number {
  try {
    return JSON.stringify(entry).length * 2;
  } catch {
    return 0;
  }
}

const STATES: readonly OutboxState[] = ['pending', 'sending', 'conflict', 'rejected'];

function plain(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

/**
 * An entry as an older version of the application wrote it (no `kind`, no
 * `base`, no `lastError`, a field of another shape) made safe to show and to
 * send: every field the screens read exists and has the right type. Written
 * values are never invented; an entry whose identity (`id`, `userId`, `table`,
 * `key`) is unreadable is not an entry (null).
 */
export function normalizeEntry(raw: unknown): OutboxEntry | null {
  const value = plain(raw);
  const text = (field: string): string | null => {
    const item = value[field];
    return typeof item === 'string' && item !== '' ? item : typeof item === 'number' ? String(item) : null;
  };
  const id = text('id');
  const userId = text('userId');
  const table = text('table');
  const key = text('key');
  if (id === null || userId === null || table === null || key === null) {
    return null;
  }
  const error = value['lastError'];
  const lastError =
    typeof error === 'object' && error !== null
      ? {
          code: typeof (error as OutboxError).code === 'string' ? (error as OutboxError).code : 'rejected',
          message: typeof (error as OutboxError).message === 'string' ? (error as OutboxError).message : '',
          details: typeof (error as OutboxError).details === 'string' ? (error as OutboxError).details : null
        }
      : null;
  const kind = value['kind'];
  const entry: OutboxEntry = {
    ...(raw as OutboxEntry),
    id,
    userId,
    table,
    key,
    changes: plain(value['changes']),
    base: plain(value['base']),
    createdAt: typeof value['createdAt'] === 'number' && Number.isFinite(value['createdAt']) ? value['createdAt'] : 0,
    attempts: typeof value['attempts'] === 'number' ? value['attempts'] : 0,
    lastError,
    state: STATES.includes(value['state'] as OutboxState) ? (value['state'] as OutboxState) : 'pending',
    server: value['server'] === null || value['server'] === undefined ? null : plain(value['server'])
  };
  if (kind === 'insert' || kind === 'delete' || kind === 'update') {
    entry.kind = kind;
  } else {
    delete entry.kind;
  }
  if (value['previous'] !== undefined) {
    entry.previous = plain(value['previous']);
  }
  const waits = value['dependsOn'];
  const ids = Array.isArray(waits) ? waits.filter((item): item is string => typeof item === 'string' && item !== '') : [];
  if (ids.length > 0) {
    entry.dependsOn = ids;
  } else {
    delete entry.dependsOn;
  }
  return entry;
}

/** The columns that usually name a row, best first. */
const LABEL_COLUMNS = ['name', 'title', 'label', 'display_name', 'slug', 'email', 'code', 'reference', 'data__name', 'data__title', 'data__label', 'data__reference', 'data__code', 'data__email'] as const;

/**
 * What to call a row on screen: a name-like column of what the device knows
 * of it (the row as it was before a delete, else the values of the change), or
 * nothing. Never a dump of every column.
 */
export function rowLabel(entry: OutboxEntry): string | null {
  for (const source of [entry.previous, entry.base, entry.server ?? undefined, entry.changes]) {
    for (const column of LABEL_COLUMNS) {
      const candidate = source?.[column];
      if (typeof candidate === 'string' && candidate.trim() !== '') {
        return candidate.length > 80 ? `${candidate.slice(0, 80)}…` : candidate;
      }
      if (typeof candidate === 'number') {
        return String(candidate);
      }
    }
  }
  return null;
}

/**
 * Whether a queued change keeps its row on the device through a visibility sweep or a trim of the copy: only a
 * change that is really about to be sent (`pending` / `sending`, and not too old to go). A conflict or a change
 * too old to be sent does not: when the server no longer shows the row, the row goes and the entry says so.
 */
export function protectsRow(entry: OutboxEntry, now: number): boolean {
  return (entry.state === 'pending' || entry.state === 'sending') && !isStaleEntry(entry, now);
}
