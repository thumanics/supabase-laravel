/**
 * Pull state of one synchronised table, kept as JSON in `meta` under
 * `sync:<table>` and written in the same transaction as the page it follows.
 */
export interface SyncTableState {
  /** Epoch of the server the copy was made in; null before the first page. */
  epoch: string | null;
  /** Opaque cursor to send next; null before the first page. */
  cursor: string | null;
  /**
   * The snapshot and its replay are complete: the copy equals the table as the
   * caller sees it (as of `lastPullAt`). A table that is not ready is never
   * read from: a half copy is not a copy.
   */
  ready: boolean;
  /** Primary key column the server reported. */
  primaryKey: string | null;
  /** When the last page was applied (epoch ms). */
  lastPullAt: number | null;
  /**
   * A row-scoped table told us keys may have left our view: the keys held
   * locally must be checked against the Data API (a sweep) before the copy is
   * trusted again. Kept with the cursor so that an interrupted run owes it.
   */
  sweepPending: boolean;
}

export function emptySyncState(): SyncTableState {
  return { epoch: null, cursor: null, ready: false, primaryKey: null, lastPullAt: null, sweepPending: false };
}

/** The state a `meta` value holds; an unreadable one is an empty state. */
export function parseSyncState(text: string | undefined): SyncTableState {
  if (text === undefined) {
    return emptySyncState();
  }
  try {
    const value = JSON.parse(text) as Partial<SyncTableState>;
    return {
      epoch: typeof value.epoch === 'string' ? value.epoch : null,
      cursor: typeof value.cursor === 'string' ? value.cursor : null,
      ready: value.ready === true,
      primaryKey: typeof value.primaryKey === 'string' ? value.primaryKey : null,
      lastPullAt: typeof value.lastPullAt === 'number' ? value.lastPullAt : null,
      sweepPending: value.sweepPending === true
    };
  } catch {
    return emptySyncState();
  }
}
