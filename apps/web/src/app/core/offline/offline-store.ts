import { Injectable, InjectionToken, inject } from '@angular/core';
import { DBSchema, IDBPDatabase, IDBPTransaction, StoreNames, deleteDB, openDB } from 'idb';
import {
  Choice,
  ConflictDetail,
  DEPENDENCY_CODE,
  HISTORY_CAP,
  HistoryItem,
  OUTBOX_BASE_COLUMNS,
  OUTBOX_GROUPS,
  OutboxEntry,
  OutboxError,
  entryBytes,
  historyValues,
  isLive,
  isStaleEntry,
  isTypedValue,
  kindOf,
  MODULE_COLUMN_PREFIX,
  MODULE_RECORDS_TABLE,
  normalizeEntry,
  overlayRow,
  pickColumns,
  protectsRow,
  restoreColumns,
  sameValue
} from './outbox-model';
import type { ChatChannel, ChatMessage } from '../../pages/chat/chat.models';
import { ChatChannelRecord, ChatCursor, ChatMessageRow, ChatQueueEntry, compareMessageIds } from './chat-offline-model';
import { QueuedUpload, UPLOAD_CANCELLED_CODE, UPLOAD_FAILED_CODE, uploadBytes } from './upload-model';

/** Name of the IndexedDB database holding the local copy. */
export const OFFLINE_DB_NAME = new InjectionToken<string>('OFFLINE_DB_NAME', {
  providedIn: 'root',
  factory: () => 'app-offline'
});

/**
 * Structure version of the local database. Raise it with a new entry of
 * `MIGRATIONS`, never by editing an existing one.
 */
export const OFFLINE_DB_VERSION = 8;

/** Every store the current structure has: checked when the database is opened. */
export const OFFLINE_STORES = ['meta', 'queries', 'responses', 'rows', 'outbox', 'idpool', 'history', 'uploads', 'files', 'chat_channels', 'chat_messages', 'chat_queue'] as const;

/**
 * The stores that are NOT emptied with the copy: `meta` is cleaned key by key (it
 * holds the owner, the session snapshot and the clock) and `outbox` holds changes
 * that were never sent, kept for their user across an involuntary sign-out and
 * emptied only by a sign-out the person confirmed, the "clear" button, or an
 * account the server suspended (`OfflineStore.clearOutbox`). `uploads` holds the files
 * those changes refer to: it lives and dies with the outbox (same user, same rules). `chat_queue` holds the chat
 * messages written, edited or deleted without a network and the read markers: it lives and dies with the outbox too
 * (the chat COPY, `chat_channels` / `chat_messages`, is emptied with the copy like every other store).
 * Every OTHER store, including one added later, is emptied with the copy (`files`, the
 * files kept "available offline", too): forgetting it is not possible.
 */
export const KEPT_WITH_COPY: readonly string[] = ['meta', 'outbox', 'uploads', 'chat_queue'];

/** The stores emptied by every clear of the copy. */
const COPY_STORES = OFFLINE_STORES.filter((name) => !KEPT_WITH_COPY.includes(name));

/** `meta` keys that survive a clear: the clock reading holds nothing personal. */
const KEPT_META: readonly string[] = ['clock'];

/** One cached answer of the Data API: a query of a table and the rows it returned. */
export interface CachedQuery {
  /** `table|query|headers`, see `queryKey()`. */
  key: string;
  table: string;
  /** Query string of the request, without the leading `?`. */
  query: string;
  /** When the network answered (epoch ms): the `fetched_at` of the design. */
  fetchedAt: number;
  /** Number of rows of `data` (1 for a single object, 0 for none). */
  rows: number;
  /** Size estimate of the stored answer, in bytes. */
  bytes: number;
  /** `Content-Range` total the server announced, when it did. */
  count: number | null;
  /** The body the API returned, as is. */
  data: unknown;
}

/**
 * One cached answer of an allow-listed HTTP read (legacy `HttpClient` calls:
 * settings, menus, manifest, reference lists, Orion `POST .../search`).
 */
export interface CachedResponse {
  /** `METHOD path?sorted-query#body-hash`, see `httpKey()`. */
  key: string;
  /** Endpoint the answer belongs to (`roles`, `user-menus`...): the line of the synchronisation screen. */
  group: string;
  /** When the network answered (epoch ms). */
  fetchedAt: number;
  /** Number of rows of the answer (`data` array, else 1). */
  rows: number;
  /** Size estimate of the stored body, in bytes. */
  bytes: number;
  /** The JSON body, as is. */
  body: unknown;
}

/**
 * One row of a synchronised table (step 2): the row as the Data API returns
 * it, kept current by the pull. `key` is the primary key as text.
 */
export interface TableRow {
  table: string;
  key: string;
  row: Record<string, unknown>;
}

/**
 * An id the server reserved for a user (step 4), waiting to be used by a row
 * created without a network. Bound to the user it was reserved for.
 */
export interface IdPoolItem {
  userId: string;
  table: string;
  id: number;
  /** Epoch ms after which the server refuses it. */
  expiresAt: number;
}

/**
 * A file the person asked to keep "available offline" (design, section 8.1, option C). Identified by
 * the object (bucket, name) and the `version` the server gave it, NEVER by a signed URL (it expires): the
 * bytes are read through the authenticated route and served from here when the network is not there.
 */
export interface CachedFile {
  bucket: string;
  path: string;
  /** Who kept it: a copy is never served to somebody else. */
  userId: string;
  /** `storage_objects.version` at the time the bytes were read; a different one means the object changed. */
  version: string;
  name: string;
  size: number;
  type: string;
  blob: Blob;
  savedAt: number;
  /** Last time it was opened: the order of the least-recently-used eviction. */
  usedAt: number;
}

/** Prefix of the `meta` keys that hold the pull state of one table (JSON text, `SyncTableState`). */
export const SYNC_META_PREFIX = 'sync:';

/** Keys of the `meta` store: who owns the copy, the local session snapshot, the pull state of a table. */
export type MetaKey = 'owner' | 'session' | 'clock' | `sync:${string}`;

interface OfflineSchema extends DBSchema {
  /** Small values: who owns the copy. Never dropped by a migration. */
  meta: { key: MetaKey; value: string };
  /** The copy: one entry per cached query. May be recreated by a migration. */
  queries: {
    key: string;
    value: CachedQuery;
    indexes: { 'by-table': string };
  };
  /** The copy of the allow-listed HTTP reads. May be recreated by a migration. */
  responses: {
    key: string;
    value: CachedResponse;
    indexes: { 'by-group': string };
  };
  /** The per-table copy kept by the incremental pull (step 2). Rebuilt by a resync. */
  rows: {
    key: [string, string];
    value: TableRow;
    indexes: { 'by-table': string };
  };
  /** The updates made without a network, waiting to be pushed (step 3). NEVER dropped by a migration nor by a sign-out. */
  outbox: {
    key: number;
    value: OutboxEntry;
    indexes: { 'by-id': string; 'by-user': string };
  };
  /** The reserved ids a user may still give to a row created offline (step 4). Cleared with the copy; never shared between users. */
  idpool: {
    key: [string, string, number];
    value: IdPoolItem;
    indexes: { 'by-user': string };
  };
  /** The last mutations the server applied, per user, capped (step 5). Cleared with the copy. */
  history: {
    key: number;
    value: HistoryItem;
    indexes: { 'by-user': string };
  };
  /** The files chosen without a network, waiting to be uploaded (design 8.1, B). Kept with the outbox, never in the copy. */
  uploads: {
    key: string;
    value: QueuedUpload;
    indexes: { 'by-user': string };
  };
  /** The files kept for reading offline (design 8.1, C). Cleared with the copy. */
  files: {
    key: [string, string];
    value: CachedFile;
    indexes: { 'by-user': string };
  };
  /** The channels the account belongs to, with how far their messages are known (chat offline). Cleared with the copy. */
  chat_channels: {
    key: string;
    value: ChatChannelRecord;
    indexes: { 'by-user': string };
  };
  /** The recent messages of those channels. Cleared with the copy. */
  chat_messages: {
    key: string;
    value: ChatMessageRow;
    indexes: { 'by-channel': string; 'by-user': string };
  };
  /** What was done in the chat without a network, in order. Kept with the outbox, never in the copy. */
  chat_queue: {
    key: number;
    value: ChatQueueEntry;
    indexes: { 'by-id': string; 'by-user': string };
  };
}

type Upgrade = (
  db: IDBPDatabase<OfflineSchema>,
  tx: IDBPTransaction<OfflineSchema, StoreNames<OfflineSchema>[], 'versionchange'>
) => void;

/**
 * Numbered structure migrations, run in order from the version found on the
 * device to `OFFLINE_DB_VERSION`. The `queries` store is a disposable copy and
 * may be recreated by a migration; the `meta` store (and, from the later steps,
 * the outbox) must only ever be transformed, never dropped.
 */
const MIGRATIONS: Record<number, Upgrade> = {
  1: (db) => {
    db.createObjectStore('meta');
    const queries = db.createObjectStore('queries', { keyPath: 'key' });
    queries.createIndex('by-table', 'table');
  },
  // The copy of the HTTP reads of the legacy screens (step 1b).
  2: (db) => {
    const responses = db.createObjectStore('responses', { keyPath: 'key' });
    responses.createIndex('by-group', 'group');
  },
  // The per-table copy of the synchronised tables (step 2). The cursor and the
  // epoch of each table live in `meta` under `sync:<table>`.
  3: (db) => {
    const rows = db.createObjectStore('rows', { keyPath: ['table', 'key'] });
    rows.createIndex('by-table', 'table');
  },
  // The outbox of the pending updates (step 3), in order of recording.
  4: (db) => {
    const outbox = db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
    outbox.createIndex('by-id', 'id', { unique: true });
    outbox.createIndex('by-user', 'userId');
  },
  // The pool of reserved ids per user and table (step 4).
  5: (db) => {
    const pool = db.createObjectStore('idpool', { keyPath: ['userId', 'table', 'id'] });
    pool.createIndex('by-user', 'userId');
  },
  // What was sent and applied, so that the user can see it (step 5).
  6: (db) => {
    const history = db.createObjectStore('history', { keyPath: 'seq', autoIncrement: true });
    history.createIndex('by-user', 'userId');
  },
  // Files: the queue of uploads (kept with the outbox) and the files available offline (cleared with the copy).
  // Only new stores: nothing of the stores that hold the user's data is touched.
  7: (db) => {
    const uploads = db.createObjectStore('uploads', { keyPath: 'id' });
    uploads.createIndex('by-user', 'userId');
    const files = db.createObjectStore('files', { keyPath: ['bucket', 'path'] });
    files.createIndex('by-user', 'userId');
  },
  // Chat offline: the copy of the channels and recent messages, and the queue of what was done without a network.
  // Only new stores: nothing of the stores that hold the user's data is touched.
  8: (db) => {
    db.createObjectStore('chat_channels', { keyPath: 'id' }).createIndex('by-user', 'userId');
    const messages = db.createObjectStore('chat_messages', { keyPath: 'id' });
    messages.createIndex('by-channel', 'channelId');
    messages.createIndex('by-user', 'userId');
    const queue = db.createObjectStore('chat_queue', { keyPath: 'seq', autoIncrement: true });
    queue.createIndex('by-id', 'id', { unique: true });
    queue.createIndex('by-user', 'userId');
  }
};

/** Key of a cached query: the table, its query string and the headers that change the answer. */
export function queryKey(table: string, query: string, headers: Record<string, string>): string {
  const relevant = Object.keys(headers)
    .filter((name) => ['accept', 'prefer', 'range', 'range-unit'].includes(name.toLowerCase()))
    .sort()
    .map((name) => `${name.toLowerCase()}=${headers[name]}`)
    .join('&');
  return `${table}|${query}|${relevant}`;
}

/**
 * Thin wrapper over IndexedDB (through `idb`) for the local copy: a versioned
 * schema with an upgrade path, and the few operations the cache policy needs.
 * Every method rejects when IndexedDB is unavailable (private window, blocked
 * site data): callers treat that as "no local copy".
 */
@Injectable({ providedIn: 'root' })
export class OfflineStore {
  private readonly name = inject(OFFLINE_DB_NAME);
  private opening: Promise<IDBPDatabase<OfflineSchema>> | null = null;

  private db(): Promise<IDBPDatabase<OfflineSchema>> {
    this.opening ??= this.open().catch((error: unknown) => {
      this.opening = null;
      throw error;
    });
    return this.opening;
  }

  private async open(): Promise<IDBPDatabase<OfflineSchema>> {
    const options = {
      upgrade: (
        db: IDBPDatabase<OfflineSchema>,
        oldVersion: number,
        _newVersion: number | null,
        tx: IDBPTransaction<OfflineSchema, StoreNames<OfflineSchema>[], 'versionchange'>
      ) => {
        for (let version = oldVersion + 1; version <= OFFLINE_DB_VERSION; version++) {
          MIGRATIONS[version](db, tx);
        }
      },
      // Another tab asked for a newer structure: let it go, reopen on next use.
      terminated: () => {
        this.opening = null;
      }
    };
    try {
      let db = await openDB<OfflineSchema>(this.name, OFFLINE_DB_VERSION, options);
      // The version number says the structure is current, the stores must
      // say so too: a database left at this version by an unfinished build
      // (or damaged) would fail on its first use of the missing store. It is
      // rebuilt, unless it holds updates that were never sent.
      const missing = OFFLINE_STORES.some((store) => !db.objectStoreNames.contains(store));
      if (missing) {
        const owed = db.objectStoreNames.contains('outbox') && (await db.count('outbox')) > 0;
        db.close();
        if (owed) {
          throw new Error('The local database is incomplete and holds updates that were not sent.');
        }
        await deleteDB(this.name);
        db = await openDB<OfflineSchema>(this.name, OFFLINE_DB_VERSION, options);
      }
      db.addEventListener('versionchange', () => {
        db.close();
        this.opening = null;
      });
      return db;
    } catch (error) {
      if ((error as { name?: string }).name !== 'VersionError') {
        throw error;
      }
      // The copy on the device was made by a NEWER application (a rollback).
      // The copy is disposable, the outbox is not: when the newer structure
      // holds pending updates, refuse to open (nothing is deleted) rather
      // than lose them.
      if (await this.newerOutboxHoldsEntries()) {
        throw error;
      }
      await deleteDB(this.name);
      return openDB<OfflineSchema>(this.name, OFFLINE_DB_VERSION, options);
    }
  }

  /** Whether the database of a newer application has an `outbox` with entries in it. */
  private async newerOutboxHoldsEntries(): Promise<boolean> {
    try {
      const newer = await openDB(this.name);
      try {
        return newer.objectStoreNames.contains('outbox') && (await newer.count('outbox')) > 0;
      } finally {
        newer.close();
      }
    } catch {
      return false;
    }
  }

  /** Structure version of the database as opened (tests, diagnostics). */
  async version(): Promise<number> {
    return (await this.db()).version;
  }

  async getQuery(key: string): Promise<CachedQuery | undefined> {
    return (await this.db()).get('queries', key);
  }

  async putQuery(entry: CachedQuery): Promise<void> {
    await (await this.db()).put('queries', entry);
  }

  /** Every cached query, optionally of one table. */
  async listQueries(table?: string): Promise<CachedQuery[]> {
    const db = await this.db();
    return table === undefined ? db.getAll('queries') : db.getAllFromIndex('queries', 'by-table', table);
  }

  async getMeta(key: MetaKey): Promise<string | undefined> {
    return (await this.db()).get('meta', key);
  }

  async setMeta(key: MetaKey, value: string): Promise<void> {
    await (await this.db()).put('meta', value, key);
  }

  async getResponse(key: string): Promise<CachedResponse | undefined> {
    return (await this.db()).get('responses', key);
  }

  async putResponse(entry: CachedResponse): Promise<void> {
    await (await this.db()).put('responses', entry);
  }

  /** Every cached HTTP answer. */
  async listResponses(): Promise<CachedResponse[]> {
    return (await this.db()).getAll('responses');
  }

  async removeMeta(key: MetaKey): Promise<void> {
    await (await this.db()).delete('meta', key);
  }

  /** Names of the stores of the open database (what a test enumerates, so that a store added later cannot be forgotten). */
  async storeNames(): Promise<string[]> {
    return [...(await this.db()).objectStoreNames];
  }

  /**
   * Empties every store of the copy (see `KEPT_WITH_COPY`) and the metadata in
   * the way `meta` says: `sync` = the pull states, `owner` = also the owner, `all`
   * = every key but the clock reading.
   */
  private async wipe(meta: 'sync' | 'owner' | 'all'): Promise<void> {
    const db = await this.db();
    const tx = db.transaction([...COPY_STORES, 'meta'] as StoreNames<OfflineSchema>[], 'readwrite');
    const jobs: Promise<unknown>[] = COPY_STORES.map((name) => tx.objectStore(name as 'rows').clear());
    const metaStore = tx.objectStore('meta');
    jobs.push(
      (async () => {
        for (const key of await metaStore.getAllKeys()) {
          const drop = meta === 'all' ? !KEPT_META.includes(key) : key.startsWith(SYNC_META_PREFIX) || (meta === 'owner' && key === 'owner');
          if (drop) {
            await metaStore.delete(key);
          }
        }
      })(),
      tx.done
    );
    await Promise.all(jobs);
  }

  /** Drops the cached answers; keeps the metadata. */
  async clearCopy(): Promise<void> {
    await this.wipe('sync');
  }

  /**
   * Another account takes the copy over: drops the cached answers and the
   * owner, keeps the rest of the metadata (the session snapshot has its own
   * life, written by the sign-in that caused this switch).
   */
  async clearForNewOwner(): Promise<void> {
    await this.wipe('owner');
  }

  /** Drops everything but the outbox and the clock reading: the copy, who owned it and the session snapshot. */
  async clearAll(): Promise<void> {
    await this.wipe('all');
  }


  // -------------------------------------------------------------------
  // Per-table copy (step 2)
  // -------------------------------------------------------------------

  /** Every row of a synchronised table, in key order of the store. */
  async listRows(table: string): Promise<TableRow[]> {
    return (await this.db()).getAllFromIndex('rows', 'by-table', table);
  }

  async countRows(table: string): Promise<number> {
    return (await this.db()).countFromIndex('rows', 'by-table', table);
  }

  /** The pull state of every table (text of the JSON each `sync:<table>` key holds). */
  async listSyncState(): Promise<Record<string, string>> {
    const db = await this.db();
    const state: Record<string, string> = {};
    for (const key of await db.getAllKeys('meta')) {
      if (key.startsWith(SYNC_META_PREFIX)) {
        const value = await db.get('meta', key);
        if (value !== undefined) {
          state[key.slice(SYNC_META_PREFIX.length)] = value;
        }
      }
    }
    return state;
  }

  /**
   * One page of a pull, applied atomically: the upserts, the deletions, the
   * rows that left the caller's visibility and the new state of the table are
   * written in ONE transaction, so the copy never shows half a page.
   *
   * With `overlayUserId`, the live mutations of that user still waiting in the
   * outbox are laid over the rows of the page (read in the same transaction):
   * a pull never takes back what the user edited and has not sent yet.
   */
  async applyPage(
    table: string,
    page: { upserts: TableRow[]; remove: string[]; state: string },
    overlayUserId?: string,
    options: { keepLive?: boolean; now?: number } = {}
  ): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['rows', 'meta', 'outbox'], 'readwrite');
    const rows = tx.objectStore('rows');
    const jobs: Promise<unknown>[] = [];
    const waiting =
      overlayUserId === undefined
        ? []
        : (await tx.objectStore('outbox').index('by-user').getAll(overlayUserId)).filter((entry) => entry.table === table);
    try {
      for (const row of page.upserts) {
        const mine = waiting.filter((entry) => entry.key === row.key);
        if (mine.some((entry) => kindOf(entry) === 'delete' && isLive(entry))) {
          // Deleted here, not sent yet: a pull does not bring it back.
          continue;
        }
        jobs.push(rows.put(mine.length === 0 ? row : { ...row, row: overlayRow(row.row, mine) }));
      }
      // A sweep never drops a row with a change still waiting (an unsent optimistic creation the
      // server cannot know yet, an edit, a delete): that change decides, when it is sent.
      const now = options.now ?? Date.now();
      const queued = options.keepLive === true ? (await tx.objectStore('outbox').getAll()).filter((entry) => entry.table === table) : [];
      const held = queued.filter((entry) => protectsRow(entry, now));
      for (const key of page.remove) {
        if (held.some((entry) => entry.key === key)) {
          continue;
        }
        jobs.push(rows.delete([table, key]));
        // What waits on a row that is gone (a conflict, a change too old to go) is told so: the person can only drop it.
        for (const entry of queued) {
          if (entry.key !== key || entry.seq === undefined) {
            continue;
          }
          const gone = { code: 'gone', message: 'The row is no longer accessible.', details: null };
          if (entry.state === 'conflict') {
            jobs.push(tx.objectStore('outbox').put({ ...entry, server: null, lastError: gone }));
          } else if (entry.state === 'pending') {
            jobs.push(tx.objectStore('outbox').put({ ...entry, state: 'rejected', server: null, lastError: gone }));
          }
        }
      }
      jobs.push(tx.objectStore('meta').put(page.state, `${SYNC_META_PREFIX}${table}`));
    } catch (error) {
      // A row the store refuses: nothing of the page is kept.
      tx.abort();
      await Promise.allSettled([...jobs, tx.done]);
      throw error;
    }
    jobs.push(tx.done);
    await Promise.all(jobs);
  }

  /** Drops the rows of one table and writes its (reset) state, atomically. */
  async resetTable(table: string, state: string | null): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['rows', 'meta'], 'readwrite');
    const jobs: Promise<unknown>[] = [
      tx.objectStore('rows').index('by-table').getAllKeys(table).then((keys) => Promise.all(keys.map((key) => tx.objectStore('rows').delete(key)))),
      state === null
        ? tx.objectStore('meta').delete(`${SYNC_META_PREFIX}${table}`)
        : tx.objectStore('meta').put(state, `${SYNC_META_PREFIX}${table}`),
      tx.done
    ];
    await Promise.all(jobs);
  }

  // -------------------------------------------------------------------
  // Outbox (step 3). Every operation on an entry is bound to its user.
  // -------------------------------------------------------------------

  /** The entries of a user, in order of recording. */
  async listOutbox(userId: string): Promise<OutboxEntry[]> {
    // An entry written by an older version is made safe to read (see `normalizeEntry`); one that is not an entry is left out.
    return (await (await this.db()).getAllFromIndex('outbox', 'by-user', userId)).flatMap((raw) => normalizeEntry(raw) ?? []);
  }

  /**
   * Records an edit of one row: applied to the local copy of the row and
   * queued, in ONE transaction. Edits of the same row coalesce into the entry
   * that has not left yet (its original `base` is kept); an edit while the
   * entry is `sending` or after a `rejected` one starts a new entry.
   *
   * - `missing`: the row is not in the local copy (nothing to edit, no base);
   * - `noop`: nothing differs from what the copy holds (or the edit undid a
   *   queued one);
   * - `queued`: `row` is the row as the copy now shows it.
   */
  async stageUpdate(args: {
    userId: string;
    table: string;
    key: string;
    changes: Record<string, unknown>;
    /** Queued files the new values refer to (the change waits for them). */
    dependsOn?: string[];
    newId: string;
    now: number;
  }): Promise<
    | { kind: 'missing' }
    | { kind: 'noop'; row: Record<string, unknown> }
    | { kind: 'queued'; row: Record<string, unknown>; entry: OutboxEntry }
  > {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const rows = tx.objectStore('rows');
    const outbox = tx.objectStore('outbox');

    const stored = await rows.get([args.table, args.key]);
    if (stored === undefined) {
      await tx.done;
      return { kind: 'missing' };
    }
    const before = stored.row;
    const changes: Record<string, unknown> = {};
    for (const [column, value] of Object.entries(args.changes)) {
      if (!sameValue(before[column], value)) {
        changes[column] = value;
      }
    }
    if (Object.keys(changes).length === 0) {
      await tx.done;
      return { kind: 'noop', row: before };
    }

    const mine = (await outbox.index('by-user').getAll(args.userId)).filter(
      (entry) => entry.table === args.table && entry.key === args.key
    );
    const open = [...mine].reverse().find((entry) => entry.state === 'pending' || entry.state === 'conflict');
    const row = { ...before, ...changes };
    await rows.put({ table: args.table, key: args.key, row });

    if (open !== undefined && open.seq !== undefined && kindOf(open) === 'insert') {
      // The creation has not left yet: the edit is part of it.
      const entry: OutboxEntry = withDependencies({ ...open, changes: { ...open.changes, ...changes } }, args.dependsOn);
      await outbox.put(entry);
      await tx.done;
      return { kind: 'queued', row, entry };
    }

    if (open !== undefined && open.seq !== undefined) {
      const base = { ...open.base };
      for (const column of Object.keys(changes)) {
        if (!(column in base)) {
          // The value the copy held before this edit is the server's: nobody else changed it here.
          base[column] = before[column] ?? null;
        }
      }
      const merged = { ...open.changes, ...changes };
      // An edit that puts a column back to where it started is no change any more.
      for (const column of Object.keys(merged)) {
        if (sameValue(merged[column], base[column])) {
          delete merged[column];
          delete base[column];
        }
      }
      if (Object.keys(merged).length === 0) {
        await outbox.delete(open.seq);
        await tx.done;
        return { kind: 'noop', row };
      }
      const entry: OutboxEntry = withDependencies({ ...open, changes: merged, base }, args.dependsOn);
      await outbox.put(entry);
      await tx.done;
      return { kind: 'queued', row, entry };
    }

    const base: Record<string, unknown> = {};
    for (const column of Object.keys(changes)) {
      base[column] = before[column] ?? null;
    }
    const entry: OutboxEntry = withDependencies(
      {
        id: args.newId,
        userId: args.userId,
        table: args.table,
        key: args.key,
        changes,
        base,
        createdAt: args.now,
        attempts: 0,
        lastError: null,
        state: 'pending',
        server: null
      },
      args.dependsOn
    );
    const seq = await outbox.add(entry);
    await tx.done;
    return { kind: 'queued', row, entry: { ...entry, seq } };
  }

  // -------------------------------------------------------------------
  // Creations and deletions (step 4)
  // -------------------------------------------------------------------

  /**
   * Records a row created without a network: the row is added to the local
   * copy and an `insert` entry is queued, in ONE transaction, with the key
   * taken in the same transaction (the pool of reserved ids of the user for an
   * integer key, `uuid` for a table whose keys are made on the device).
   *
   * - `empty`: no reserved id is left (the create fails, nothing is invented);
   * - `queued`: `row` is the row as the copy now shows it.
   */
  async stageInsert(args: {
    userId: string;
    table: string;
    primaryKey: string;
    keyKind: 'int' | 'uuid';
    uuid: string;
    values: Record<string, unknown>;
    /** Columns of the local row that are not values to send (a record's `module_id`), and the `scope` to send. */
    local?: Record<string, unknown>;
    scope?: string;
    /** Queued files the values refer to (the creation waits for them). */
    dependsOn?: string[];
    newId: string;
    now: number;
  }): Promise<{ kind: 'empty' } | { kind: 'queued'; row: Record<string, unknown>; entry: OutboxEntry }> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows', 'idpool'], 'readwrite');
    let key = args.uuid;
    if (args.keyKind === 'int') {
      const taken = await takeFromPool(tx.objectStore('idpool'), args.userId, args.table, args.now);
      if (taken === null) {
        await tx.done;
        return { kind: 'empty' };
      }
      key = String(taken);
    }
    const row = { ...args.values, ...args.local, [args.primaryKey]: args.keyKind === 'int' ? Number(key) : key };
    await tx.objectStore('rows').put({ table: args.table, key, row });
    const entry: OutboxEntry = withDependencies(
      {
        id: args.newId,
        userId: args.userId,
        table: args.table,
        key,
        kind: 'insert',
        ...(args.scope === undefined ? {} : { scope: args.scope }),
        changes: { ...args.values },
        base: {},
        createdAt: args.now,
        attempts: 0,
        lastError: null,
        state: 'pending',
        server: null
      },
      args.dependsOn
    );
    const seq = await tx.objectStore('outbox').add(entry);
    await tx.done;
    return { kind: 'queued', row, entry: { ...entry, seq } };
  }

  /**
   * Records the deletion of a row: the row leaves the local copy and a
   * `delete` entry is queued, in ONE transaction. Coalescing:
   *
   * - the row's creation has not left yet: both vanish, nothing is queued
   *   (`cancelled`);
   * - edits of the row are waiting: they are dropped and ONE delete is queued
   *   carrying their ORIGINAL base (what the device first knew);
   * - otherwise the delete carries the scalar columns of the row as its base.
   */
  async stageDelete(args: { userId: string; table: string; key: string; newId: string; now: number }): Promise<
    | { kind: 'missing' }
    | { kind: 'cancelled'; row: Record<string, unknown> }
    | { kind: 'queued'; row: Record<string, unknown>; entry: OutboxEntry }
  > {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const rows = tx.objectStore('rows');
    const outbox = tx.objectStore('outbox');

    const stored = await rows.get([args.table, args.key]);
    if (stored === undefined) {
      await tx.done;
      return { kind: 'missing' };
    }
    const mine = (await outbox.index('by-user').getAll(args.userId)).filter(
      (entry) => entry.table === args.table && entry.key === args.key && isLive(entry)
    );

    const unsent = mine.find((entry) => kindOf(entry) === 'insert' && entry.state === 'pending');
    if (unsent !== undefined) {
      for (const entry of mine) {
        if (entry.seq !== undefined && entry.state !== 'sending') {
          await outbox.delete(entry.seq);
        }
      }
      await rows.delete([args.table, args.key]);
      await tx.done;
      return { kind: 'cancelled', row: stored.row };
    }

    const edits = mine.filter((entry) => kindOf(entry) === 'update' && (entry.state === 'pending' || entry.state === 'conflict'));
    let base: Record<string, unknown> = {};
    let previous = stored.row;
    if (edits.length > 0) {
      for (const edit of edits) {
        for (const [column, value] of Object.entries(edit.base)) {
          if (!(column in base)) {
            base[column] = value;
          }
        }
        if (edit.seq !== undefined) {
          await outbox.delete(edit.seq);
        }
      }
      previous = { ...stored.row, ...base };
    } else {
      base = args.table === MODULE_RECORDS_TABLE ? documentColumns(stored.row) : scalarColumns(stored.row, OUTBOX_BASE_COLUMNS[args.table]);
    }

    await rows.delete([args.table, args.key]);
    const entry: OutboxEntry = {
      id: args.newId,
      userId: args.userId,
      table: args.table,
      key: args.key,
      kind: 'delete',
      changes: {},
      base,
      previous,
      createdAt: args.now,
      attempts: 0,
      lastError: null,
      state: 'pending',
      server: null
    };
    const seq = await outbox.add(entry);
    await tx.done;
    return { kind: 'queued', row: previous, entry: { ...entry, seq } };
  }

  // -------------------------------------------------------------------
  // Reserved identifiers (step 4): the pool of a user, per table
  // -------------------------------------------------------------------

  /** Adds a block of ids the server reserved for `userId`. */
  async poolAdd(userId: string, table: string, ids: number[], expiresAt: number): Promise<void> {
    const db = await this.db();
    const tx = db.transaction('idpool', 'readwrite');
    for (const id of ids) {
      await tx.store.put({ userId, table, id, expiresAt });
    }
    await tx.done;
  }

  /** Unexpired ids the user holds for each table. */
  async poolLevels(userId: string, now: number): Promise<Record<string, number>> {
    const db = await this.db();
    const levels: Record<string, number> = {};
    for (const item of await db.getAllFromIndex('idpool', 'by-user', userId)) {
      if (item.expiresAt > now) {
        levels[item.table] = (levels[item.table] ?? 0) + 1;
      }
    }
    return levels;
  }

  /** Every id of the pool, whoever it belongs to (tests). */
  async poolAll(): Promise<IdPoolItem[]> {
    return (await this.db()).getAll('idpool');
  }

  /** Whether the row has an edit that is not settled yet (it must go through the queue, in order). */
  async hasLiveEntry(userId: string, table: string, key: string): Promise<boolean> {
    const entries = await (await this.db()).getAllFromIndex('outbox', 'by-user', userId);
    return entries.some((entry) => entry.table === table && entry.key === key && isLive(entry));
  }

  /** Puts back to `pending` what a closed tab left `sending`. */
  async resetSending(userId: string): Promise<void> {
    const db = await this.db();
    const tx = db.transaction('outbox', 'readwrite');
    for (const entry of await tx.store.index('by-user').getAll(userId)) {
      if (entry.state === 'sending') {
        await tx.store.put({ ...entry, state: 'pending' });
      }
    }
    await tx.done;
  }

  /** The next entries to send: `pending`, oldest first, at most `limit`; they become `sending`. */
  async takeBatch(userId: string, limit: number, now: number = Date.now()): Promise<OutboxEntry[]> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'uploads'], 'readwrite');
    const outbox = tx.objectStore('outbox');
    // The files still on the device: a change that refers to one of them is not released before it was uploaded.
    const waiting = new Set((await tx.objectStore('uploads').index('by-user').getAllKeys(userId)).map(String));
    const taken: OutboxEntry[] = [];
    for (const entry of await outbox.index('by-user').getAll(userId)) {
      // A change older than the ledger retention waits for the person (`sendAnyway`): never sent blindly.
      if (entry.state === 'pending' && taken.length < limit && !isStaleEntry(entry, now) && !(entry.dependsOn ?? []).some((id) => waiting.has(id))) {
        const next: OutboxEntry = { ...entry, state: 'sending', attempts: entry.attempts + 1 };
        await outbox.put(next);
        taken.push(next);
      }
    }
    await tx.done;
    return taken;
  }

  /** The request did not get an answer: back to `pending`, to be sent again with the same ids. */
  async release(userId: string, ids: string[], error: OutboxError | null): Promise<void> {
    const db = await this.db();
    const tx = db.transaction('outbox', 'readwrite');
    for (const entry of await tx.store.index('by-user').getAll(userId)) {
      if (ids.includes(entry.id) && entry.state === 'sending') {
        await tx.store.put({ ...entry, state: 'pending', lastError: error });
      }
    }
    await tx.done;
  }

  /**
   * The server answered for one entry (matched by id and user). `applied`
   * drops the entry and takes the server's row (the live edits still waiting
   * stay laid over it); `conflict` keeps it, with the server's values;
   * `rejected` keeps it as a message and puts the changed columns back where
   * they started (apart from what another live edit of the row still wants).
   */
  async settle(
    userId: string,
    id: string,
    outcome:
      | { kind: 'applied'; row: Record<string, unknown> | null }
      | { kind: 'conflict'; server: Record<string, unknown> | null; conflicts?: Record<string, ConflictDetail> }
      | {
          kind: 'merged';
          row: Record<string, unknown> | null;
          applied: string[];
          unchanged: string[];
          conflicts: Record<string, ConflictDetail>;
        }
      | { kind: 'rejected'; error: OutboxError },
    now: number = Date.now()
  ): Promise<boolean> {
    // (a creation that conflicts is turned into a refusal below)
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows', 'history'], 'readwrite');
    const all = await tx.objectStore('outbox').index('by-user').getAll(userId);
    const entry = all.find((candidate) => candidate.id === id);
    if (entry === undefined || entry.seq === undefined) {
      await tx.done;
      return false;
    }
    const others = all.filter((candidate) => candidate.table === entry.table && candidate.key === entry.key && candidate.seq !== entry.seq);
    const rows = tx.objectStore('rows');
    const kind = kindOf(entry);

    if (outcome.kind === 'conflict' && kind === 'insert') {
      // A creation has nothing to conflict with: it was not accepted.
      outcome = { kind: 'rejected', error: { code: 'conflict', message: 'The row could not be created.', details: null } };
    }

    if ((outcome.kind === 'merged' || (outcome.kind === 'conflict' && outcome.conflicts !== undefined)) && kind !== 'update') {
      // Only an edit merges column by column: anything else is a plain conflict.
      outcome = { kind: 'conflict', server: outcome.kind === 'merged' ? null : outcome.server };
    }
    if (
      outcome.kind === 'merged' &&
      Object.keys(entry.changes).every((column) => outcome.kind === 'merged' && (outcome.applied.includes(column) || outcome.unchanged.includes(column)))
    ) {
      // The server accounted for every column and none is in conflict: it all went through.
      outcome = { kind: 'applied', row: outcome.row };
    }

    if (outcome.kind === 'applied') {
      await tx.objectStore('outbox').delete(entry.seq);
      if (kind !== 'delete' && outcome.row !== null) {
        await rows.put({ table: entry.table, key: entry.key, row: overlayRow(outcome.row, others) });
      }
      await this.remember(tx.objectStore('history'), {
        userId,
        id: entry.id,
        at: now,
        table: entry.table,
        key: entry.key,
        kind,
        values: kind === 'delete' ? {} : historyValues(entry.changes),
        merged: false
      });
    } else if (outcome.kind === 'merged' || (outcome.kind === 'conflict' && outcome.conflicts !== undefined)) {
      // Per column: what the server could apply left the edit, what is in conflict stays (with both values).
      const detail = outcome.conflicts ?? {};
      const changed = Object.keys(entry.changes);
      // Only what the server SAID went through leaves the edit. A column the answer does not
      // account for (neither applied, nor unchanged, nor in conflict) is still wanted: it stays.
      const accounted =
        outcome.kind === 'merged'
          ? [...outcome.applied, ...outcome.unchanged]
          : changed.filter(
              (column) =>
                !(column in detail) && outcome.server !== null && column in outcome.server && sameValue(entry.changes[column], outcome.server[column])
            );
      const done = accounted.filter((column) => !(column in detail));
      const stay = changed.filter((column) => !done.includes(column));
      const server: Record<string, unknown> = {};
      for (const column of stay) {
        if (column in detail) {
          if (detail[column].exposed) {
            server[column] = detail[column].server;
          }
        } else if (outcome.kind === 'conflict' && outcome.server !== null && column in outcome.server) {
          server[column] = outcome.server[column];
        }
      }
      const row = outcome.kind === 'merged' ? outcome.row : null;
      const gone = outcome.kind === 'merged' ? row === null : outcome.server === null;
      const narrowed: OutboxEntry = {
        ...entry,
        state: 'conflict',
        changes: pickColumns(entry.changes, stay),
        base: pickColumns(entry.base, stay),
        server: gone ? null : server,
        merged: done.filter((column) => column in entry.changes),
        lastError: null
      };
      await tx.objectStore('outbox').put(narrowed);
      if (row !== null) {
        await rows.put({ table: entry.table, key: entry.key, row: overlayRow(row, [...others, narrowed]) });
      }
      if (done.length > 0) {
        await this.remember(tx.objectStore('history'), {
          userId,
          id: entry.id,
          at: now,
          table: entry.table,
          key: entry.key,
          kind,
          values: historyValues(pickColumns(entry.changes, done)),
          merged: true
        });
      }
    } else if (outcome.kind === 'conflict') {
      await tx.objectStore('outbox').put({ ...entry, state: 'conflict', server: outcome.server, lastError: null });
    } else {
      await tx.objectStore('outbox').put({ ...entry, state: 'rejected', server: null, lastError: outcome.error });
      if (kind === 'insert') {
        // The optimistic row never existed: it goes, and so does what was queued on it.
        await rows.delete([entry.table, entry.key]);
        for (const later of others) {
          if (later.seq !== undefined && later.seq > entry.seq && isLive(later)) {
            await tx.objectStore('outbox').put({
              ...later,
              state: 'rejected',
              server: null,
              lastError: { code: DEPENDENCY_CODE, message: 'This change depends on a creation that was not accepted.', details: null }
            });
          }
        }
      } else if (kind === 'delete') {
        // The row is still there on the server: put it back (unless it never existed).
        if (outcome.error.code !== DEPENDENCY_CODE && entry.previous !== undefined) {
          await rows.put({ table: entry.table, key: entry.key, row: entry.previous });
        }
      } else {
        await this.restore(rows, entry, entry.base, others);
      }
    }
    await tx.done;
    return true;
  }

  /** "Keep mine": the entry goes again with what the server holds as its base, under a NEW id. */
  async keepMine(userId: string, id: string, newId: string): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction('outbox', 'readwrite');
    const entry = (await tx.store.index('by-user').getAll(userId)).find((candidate) => candidate.id === id);
    if (entry === undefined || entry.state !== 'conflict' || entry.server === null) {
      await tx.done;
      return false;
    }
    // A delete kept goes again WITHOUT a base ("delete anyway"): whatever the row became.
    const base = kindOf(entry) === 'delete' ? {} : { ...entry.base, ...entry.server };
    await tx.store.put({ ...entry, id: newId, base, server: null, state: 'pending', attempts: 0, lastError: null });
    await tx.done;
    return true;
  }

  /** "Take the server's": the entry is dropped and the copy shows the server's values. */
  async takeTheirs(userId: string, id: string): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const all = await tx.objectStore('outbox').index('by-user').getAll(userId);
    const entry = all.find((candidate) => candidate.id === id);
    if (entry === undefined || entry.seq === undefined || entry.state !== 'conflict' || entry.server === null) {
      await tx.done;
      return false;
    }
    const others = all.filter((candidate) => candidate.table === entry.table && candidate.key === entry.key && candidate.seq !== entry.seq);
    await tx.objectStore('outbox').delete(entry.seq);
    if (kindOf(entry) === 'delete') {
      // Keep the server's row: it comes back as the server has it.
      await tx.objectStore('rows').put({ table: entry.table, key: entry.key, row: entry.server });
    } else {
      await this.restore(tx.objectStore('rows'), entry, entry.server, others);
    }
    await tx.done;
    return true;
  }

  /**
   * Resolves the conflicting columns of an edit one by one and sends the rest as
   * ONE new mutation (new id) whose base is the server's value the user was
   * shown: a later change on the server conflicts again. "mine" and "typed" keep
   * a column in the new mutation, "the server's" drops it and the copy takes the
   * server's value; no column left: the entry is simply done. A typed value must
   * be a plain value of a column listed for typing; the columns of a group take
   * one common choice (mine or the server's, never a typed value).
   */
  async resolve(userId: string, id: string, newId: string, choices: Record<string, Choice>): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const all = await tx.objectStore('outbox').index('by-user').getAll(userId);
    const entry = all.find((candidate) => candidate.id === id);
    const server = entry?.server;
    if (entry === undefined || entry.seq === undefined || entry.state !== 'conflict' || kindOf(entry) !== 'update' || server === null || server === undefined) {
      await tx.done;
      return false;
    }
    const columns = Object.keys(entry.changes);
    const changes: Record<string, unknown> = {};
    const base: Record<string, unknown> = {};
    const shown: Record<string, unknown> = {};
    const taken: string[] = [];
    let valid = columns.length > 0;
    for (const column of columns) {
      const choice = choices[column];
      if (choice === undefined || (choice.mode !== 'server' && !(column in server))) {
        valid = false;
        break;
      }
      let wanted: unknown;
      if (choice.mode === 'mine') {
        wanted = entry.changes[column];
      } else if (choice.mode === 'custom') {
        if (!isTypedValue(entry.table, column, choice.value)) {
          valid = false;
          break;
        }
        wanted = choice.value;
      }
      if (choice.mode === 'server' || sameValue(wanted, server[column])) {
        taken.push(column);
        shown[column] = server[column];
      } else {
        changes[column] = wanted;
        base[column] = server[column];
        shown[column] = wanted;
      }
    }
    // A group moves as one: the same side for every member, and nothing typed.
    for (const group of OUTBOX_GROUPS[entry.table] ?? []) {
      const members = columns.filter((column) => group.includes(column));
      const modes = new Set(members.map((column) => choices[column]?.mode));
      if (members.length > 1 && (modes.size > 1 || modes.has('custom'))) {
        valid = false;
      }
    }
    if (!valid) {
      await tx.done;
      return false;
    }

    const others = all.filter((candidate) => candidate.table === entry.table && candidate.key === entry.key && candidate.seq !== entry.seq);
    if (Object.keys(changes).length === 0) {
      await tx.objectStore('outbox').delete(entry.seq);
    } else {
      await tx.objectStore('outbox').put({ ...entry, id: newId, changes, base, server: null, merged: undefined, state: 'pending', attempts: 0, lastError: null });
    }
    // What the copy shows: the server's values, or the typed ones.
    const stored = await tx.objectStore('rows').get([entry.table, entry.key]);
    if (stored !== undefined) {
      const replaced = columns.filter((column) => !(column in changes) || !sameValue(changes[column], entry.changes[column]));
      await tx.objectStore('rows').put({ ...stored, row: restoreColumns(stored.row, replaced, shown, others) });
    }
    await tx.done;
    return true;
  }

  /**
   * Sends a refused change again (a lock, a timeout): the entry goes back to
   * the queue under a NEW id (the server remembers the verdict of the old one)
   * and the copy shows the change again. A creation is never retried: its id
   * is spent.
   */
  async retry(userId: string, id: string, newId: string): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const entry = (await tx.objectStore('outbox').index('by-user').getAll(userId)).find((candidate) => candidate.id === id);
    if (entry === undefined || entry.state !== 'rejected' || kindOf(entry) === 'insert') {
      await tx.done;
      return false;
    }
    await tx.objectStore('outbox').put({ ...entry, id: newId, state: 'pending', attempts: 0, lastError: null, server: null });
    if (kindOf(entry) === 'delete') {
      await tx.objectStore('rows').delete([entry.table, entry.key]);
    } else {
      const stored = await tx.objectStore('rows').get([entry.table, entry.key]);
      if (stored !== undefined) {
        await tx.objectStore('rows').put({ ...stored, row: { ...stored.row, ...entry.changes } });
      }
    }
    await tx.done;
    return true;
  }

  /** The last mutations applied for this user, newest first. */
  async listHistory(userId: string): Promise<HistoryItem[]> {
    const items = await (await this.db()).getAllFromIndex('history', 'by-user', userId);
    return items.sort((a, b) => (b.seq ?? 0) - (a.seq ?? 0));
  }

  /** Adds an item and keeps the newest `HISTORY_CAP` of its user. */
  private async remember(
    history: {
      add(value: HistoryItem): Promise<unknown>;
      index(name: 'by-user'): { getAllKeys(query: string): Promise<number[]> };
      delete(key: number): Promise<void>;
    },
    item: HistoryItem
  ): Promise<void> {
    await history.add(item);
    const keys = (await history.index('by-user').getAllKeys(item.userId)).sort((a, b) => a - b);
    for (const key of keys.slice(0, Math.max(0, keys.length - HISTORY_CAP))) {
      await history.delete(key);
    }
  }

  /** Drops an entry (a `rejected` one is only a message; a live one also undoes its edit in the copy). */
  async discard(userId: string, id: string): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'rows'], 'readwrite');
    const all = await tx.objectStore('outbox').index('by-user').getAll(userId);
    const entry = all.find((candidate) => candidate.id === id);
    if (entry === undefined || entry.seq === undefined) {
      await tx.done;
      return false;
    }
    const others = all.filter((candidate) => candidate.table === entry.table && candidate.key === entry.key && candidate.seq !== entry.seq);
    await tx.objectStore('outbox').delete(entry.seq);
    if (isLive(entry)) {
      const rows = tx.objectStore('rows');
      if (kindOf(entry) === 'insert') {
        await rows.delete([entry.table, entry.key]);
        for (const later of others) {
          if (later.seq !== undefined && later.seq > entry.seq && isLive(later)) {
            await tx.objectStore('outbox').delete(later.seq);
          }
        }
      } else if (kindOf(entry) === 'delete') {
        // A conflict whose row the user can no longer see: nothing to put back.
        if (entry.previous !== undefined && !(entry.state === 'conflict' && entry.server === null)) {
          await rows.put({ table: entry.table, key: entry.key, row: entry.previous });
        }
      } else {
        await this.restore(rows, entry, entry.base, others);
      }
    }
    await tx.done;
    return true;
  }

  /** Empties the outbox of one user, or of everybody (the "clear" button). */
  async clearOutbox(userId?: string): Promise<void> {
    const db = await this.db();
    // The files that wait for those changes go with them: bytes of a person must not outlive their sign-out.
    const tx = db.transaction(['outbox', 'uploads', 'chat_queue'], 'readwrite');
    const outbox = tx.objectStore('outbox');
    const uploads = tx.objectStore('uploads');
    const chat = tx.objectStore('chat_queue');
    if (userId === undefined) {
      await outbox.clear();
      await uploads.clear();
      await chat.clear();
    } else {
      for (const key of await chat.index('by-user').getAllKeys(userId)) {
        await chat.delete(key);
      }
      for (const key of await outbox.index('by-user').getAllKeys(userId)) {
        await outbox.delete(key);
      }
      for (const key of await uploads.index('by-user').getAllKeys(userId)) {
        await uploads.delete(key);
      }
    }
    await tx.done;
  }

  private async restore(
    rows: RowsStore,
    entry: OutboxEntry,
    values: Record<string, unknown>,
    others: OutboxEntry[]
  ): Promise<void> {
    const stored = await rows.get([entry.table, entry.key]);
    if (stored !== undefined) {
      await rows.put({ ...stored, row: restoreColumns(stored.row, Object.keys(entry.changes), values, others) });
    }
  }

  // -------------------------------------------------------------------
  // Step 6: age, size, permission reduction
  // -------------------------------------------------------------------

  /** "Send anyway": a change older than the ledger retention that the person accepts to send. */
  async allowStale(userId: string, id: string): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction('outbox', 'readwrite');
    const entry = (await tx.store.index('by-user').getAll(userId)).find((candidate) => candidate.id === id);
    if (entry === undefined || entry.state !== 'pending') {
      await tx.done;
      return false;
    }
    await tx.store.put({ ...entry, sendAnyway: true });
    await tx.done;
    return true;
  }

  /** How many changes (and about how many bytes) a user has queued. */
  async outboxStats(userId: string): Promise<{ count: number; bytes: number }> {
    const entries = await (await this.db()).getAllFromIndex('outbox', 'by-user', userId);
    return { count: entries.length, bytes: entries.reduce((sum, entry) => sum + entryBytes(entry), 0) };
  }

  /** Size estimates of what is stored, per kind and per synchronised table (bytes). */
  async measure(): Promise<StorageMeasure> {
    const db = await this.db();
    const byTable: Record<string, number> = {};
    for (const entry of await db.getAll('rows')) {
      byTable[entry.table] = (byTable[entry.table] ?? 0) + sizeOf(entry);
    }
    const queries = (await db.getAll('queries')).reduce((sum, entry) => sum + (entry.bytes || sizeOf(entry)), 0);
    const responses = (await db.getAll('responses')).reduce((sum, entry) => sum + (entry.bytes || sizeOf(entry)), 0);
    const outbox = (await db.getAll('outbox')).reduce((sum, entry) => sum + entryBytes(entry), 0);
    const history = (await db.getAll('history')).reduce((sum, entry) => sum + sizeOf(entry), 0);
    const pool = (await db.count('idpool')) * 64;
    const rows = Object.values(byTable).reduce((sum, bytes) => sum + bytes, 0);
    // The files weigh what they are (not what a JSON of them would): the queue (B) and the ones kept offline (C).
    const uploads = (await db.getAll('uploads')).reduce((sum, entry) => sum + (entry.state === 'failed' ? 0 : fileBytes(entry)), 0);
    const files = (await db.getAll('files')).reduce((sum, entry) => sum + fileBytes(entry), 0);
    // The chat: the copy of the channels and messages, and what waits to be sent.
    const chat = [...(await db.getAll('chat_channels')), ...(await db.getAll('chat_messages')), ...(await db.getAll('chat_queue'))].reduce((sum, entry) => sum + sizeOf(entry), 0);
    return { total: rows + queries + responses + outbox + history + pool + uploads + files + chat, rows, byTable, queries, responses, outbox, history, pool, uploads, files, chat };
  }

  /** The disposable caches: the per-query copy and the cached HTTP answers. First thing to give up. */
  async dropQueryCaches(): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['queries', 'responses'], 'readwrite');
    await Promise.all([tx.objectStore('queries').clear(), tx.objectStore('responses').clear(), tx.done]);
  }

  /** Forgets the recent-history items of every user (disposable). */
  async clearHistory(): Promise<void> {
    await (await this.db()).clear('history');
  }

  /** Forgets the history items older than `olderThan` (epoch ms). Returns how many went. */
  async pruneHistory(olderThan: number): Promise<number> {
    const db = await this.db();
    const tx = db.transaction('history', 'readwrite');
    let removed = 0;
    for (const item of await tx.store.getAll()) {
      if (item.seq !== undefined && item.at < olderThan) {
        await tx.store.delete(item.seq);
        removed++;
      }
    }
    await tx.done;
    return removed;
  }

  /**
   * Gives up the copy of one table to free room, KEEPING the rows a change still
   * waiting in the outbox stands for (an unsent creation is the only copy of it).
   * The table is no longer "ready": it is copied again by the next pull.
   * Returns the rows dropped.
   */
  async evictTable(table: string, state: string, now: number = Date.now()): Promise<number> {
    const db = await this.db();
    const tx = db.transaction(['rows', 'meta', 'outbox'], 'readwrite');
    const live = new Set((await tx.objectStore('outbox').getAll()).filter((entry) => entry.table === table && protectsRow(entry, now)).map((entry) => entry.key));
    const removable = (await tx.objectStore('rows').index('by-table').getAllKeys(table)).filter((key) => !live.has(key[1]));
    // Nothing to free (every row stands for a waiting change): the copy is left as it is.
    if (removable.length === 0) {
      await tx.done;
      return 0;
    }
    for (const key of removable) {
      await tx.objectStore('rows').delete(key);
    }
    await tx.objectStore('meta').put(state, `${SYNC_META_PREFIX}${table}`);
    await tx.done;
    return removable.length;
  }

  /**
   * The account may no longer use a table (a permission was taken away): its
   * rows leave the device (optimistic ones too, nothing shows what can no longer
   * be sent), its reserved ids are dropped, its pull state is forgotten, and every
   * change of it still queued becomes `rejected` with `error`: kept as a message,
   * never sent. Other tables are untouched. Returns the changes rejected.
   */
  async revokeTable(userId: string, table: string, error: OutboxError): Promise<number> {
    const db = await this.db();
    const tx = db.transaction(['rows', 'meta', 'outbox', 'idpool'], 'readwrite');
    for (const key of await tx.objectStore('rows').index('by-table').getAllKeys(table)) {
      await tx.objectStore('rows').delete(key);
    }
    await tx.objectStore('meta').delete(`${SYNC_META_PREFIX}${table}`);
    for (const item of await tx.objectStore('idpool').index('by-user').getAll(userId)) {
      if (item.table === table) {
        await tx.objectStore('idpool').delete([item.userId, item.table, item.id]);
      }
    }
    let rejected = 0;
    for (const entry of await tx.objectStore('outbox').index('by-user').getAll(userId)) {
      if (entry.table === table && entry.state !== 'rejected') {
        await tx.objectStore('outbox').put({ ...entry, state: 'rejected', lastError: error, server: null });
        rejected++;
      }
    }
    await tx.done;
    return rejected;
  }

  /**
   * The modules the account may no longer open (disabled, deleted, closed to its role): their records leave the
   * copy at once and what is queued on them (a creation, an edit, a deletion) is refused with `error`, instead of
   * waiting for the periodic check. A visibility check of the table is owed afterwards (`sweepPending`). Only the
   * rows of the given modules, only this user's entries. Returns the rows removed and the changes refused.
   */
  async dropModules(userId: string, closed: readonly number[], error: OutboxError): Promise<{ rows: number; refused: number }> {
    const db = await this.db();
    const tx = db.transaction(['rows', 'meta', 'outbox'], 'readwrite');
    const table = MODULE_RECORDS_TABLE;
    const gone = new Set<string>();
    for (const stored of await tx.objectStore('rows').index('by-table').getAll(table)) {
      const moduleId = stored.row['module_id'];
      if (typeof moduleId === 'number' && closed.includes(moduleId)) {
        gone.add(stored.key);
        await tx.objectStore('rows').delete([table, stored.key]);
      }
    }
    let refused = 0;
    for (const entry of await tx.objectStore('outbox').index('by-user').getAll(userId)) {
      if (entry.table !== table || entry.state === 'rejected' || entry.seq === undefined) {
        continue;
      }
      // A change of a record of a closed module (a creation too: its optimistic row carries its module).
      if (gone.has(entry.key)) {
        await tx.objectStore('outbox').put({ ...entry, state: 'rejected', server: null, lastError: error });
        refused++;
      }
    }
    const raw = await tx.objectStore('meta').get(`${SYNC_META_PREFIX}${table}`);
    if (typeof raw === 'string' && gone.size > 0) {
      try {
        const state = JSON.parse(raw) as Record<string, unknown>;
        await tx.objectStore('meta').put(JSON.stringify({ ...state, sweepPending: true, sweepAfter: null }), `${SYNC_META_PREFIX}${table}`);
      } catch {
        // An unreadable state is rebuilt by the next pull.
      }
    }
    await tx.done;
    return { rows: gone.size, refused };
  }

  /**
   * Changes queued by OTHER users and older than `olderThan` are dropped: their
   * owner never came back (a deleted account, a device handed over), and what
   * they hold would stay readable on the device for ever. Returns how many.
   */
  async purgeForeignOutbox(userId: string, olderThan: number): Promise<number> {
    const db = await this.db();
    const tx = db.transaction(['outbox', 'uploads', 'chat_queue'], 'readwrite');
    let removed = 0;
    for (const entry of await tx.objectStore('chat_queue').getAll()) {
      if (entry.userId !== userId && entry.seq !== undefined && entry.createdAt < olderThan) {
        await tx.objectStore('chat_queue').delete(entry.seq);
      }
    }
    for (const entry of await tx.objectStore('outbox').getAll()) {
      if (entry.userId !== userId && entry.seq !== undefined && entry.createdAt < olderThan) {
        await tx.objectStore('outbox').delete(entry.seq);
        removed++;
      }
    }
    for (const upload of await tx.objectStore('uploads').getAll()) {
      if (upload.userId !== userId && upload.createdAt < olderThan) {
        await tx.objectStore('uploads').delete(upload.id);
      }
    }
    await tx.done;
    return removed;
  }

  // -------------------------------------------------------------------
  // Files (design 8.1): the queue of uploads (B) and the files kept offline (C)
  // -------------------------------------------------------------------

  /** Adds a file to the queue of its user. */
  async addUpload(upload: QueuedUpload): Promise<void> {
    await (await this.db()).put('uploads', upload);
  }

  /** The files a user has queued, in order of choice. Records that are not uploads are left out. */
  async listUploads(userId: string): Promise<QueuedUpload[]> {
    const all = await (await this.db()).getAllFromIndex('uploads', 'by-user', userId);
    return all.filter((upload) => typeof upload.id === 'string' && typeof upload.bucket === 'string' && typeof upload.path === 'string').sort((a, b) => a.createdAt - b.createdAt);
  }

  async getUpload(userId: string, id: string): Promise<QueuedUpload | undefined> {
    const upload = await (await this.db()).get('uploads', id);
    return upload !== undefined && upload.userId === userId ? upload : undefined;
  }

  /** Changes the fields of a queued file (progress, state, the TUS location). False when it is gone or not this user's. */
  async patchUpload(userId: string, id: string, patch: Partial<Pick<QueuedUpload, 'state' | 'sent' | 'uploadUrl' | 'attempts' | 'lastError'>>): Promise<boolean> {
    const tx = (await this.db()).transaction('uploads', 'readwrite');
    const upload = await tx.store.get(id);
    if (upload === undefined || upload.userId !== userId) {
      await tx.done;
      return false;
    }
    await tx.store.put({ ...upload, ...patch });
    await tx.done;
    return true;
  }

  /** Puts back to `pending` what a closed tab left `sending` (the upload resumes where the server stopped). */
  async resetUploading(userId: string): Promise<void> {
    const tx = (await this.db()).transaction('uploads', 'readwrite');
    for (const upload of await tx.store.index('by-user').getAll(userId)) {
      if (upload.state === 'sending') {
        await tx.store.put({ ...upload, state: 'pending' });
      }
    }
    await tx.done;
  }

  /** The file was uploaded: the bytes leave the device; the changes that waited for it are released. */
  async finishUpload(userId: string, id: string): Promise<boolean> {
    const tx = (await this.db()).transaction('uploads', 'readwrite');
    const upload = await tx.store.get(id);
    if (upload === undefined || upload.userId !== userId) {
      await tx.done;
      return false;
    }
    await tx.store.delete(id);
    await tx.done;
    return true;
  }

  /**
   * The file will not be uploaded: the server refused it (`failed`: it stays in the queue as a message, bytes
   * dropped) or the person abandoned it (`remove`: it is gone). Either way the changes that referred to it are
   * refused with the reason, and their optimistic edits are rolled back like those of any refused change.
   */
  async refuseUpload(userId: string, id: string, error: OutboxError, mode: 'failed' | 'remove', now: number = Date.now()): Promise<boolean> {
    const db = await this.db();
    const tx = db.transaction('uploads', 'readwrite');
    const upload = await tx.store.get(id);
    if (upload === undefined || upload.userId !== userId) {
      await tx.done;
      return false;
    }
    if (mode === 'remove') {
      await tx.store.delete(id);
    } else {
      // The message is kept, the bytes are not: nothing will ever send them.
      await tx.store.put({ ...upload, blob: new Blob([]), state: 'failed', lastError: error });
    }
    await tx.done;
    const code = mode === 'remove' ? UPLOAD_CANCELLED_CODE : UPLOAD_FAILED_CODE;
    for (const entry of await this.listOutbox(userId)) {
      if ((entry.dependsOn ?? []).includes(id) && entry.state !== 'rejected') {
        await this.settle(userId, entry.id, { kind: 'rejected', error: { code, message: error.message, details: upload.name } }, now);
      }
    }
    return true;
  }

  /** Drops a `failed` file once the person has read the message. */
  async dismissUpload(userId: string, id: string): Promise<boolean> {
    const upload = await this.getUpload(userId, id);
    if (upload === undefined || upload.state !== 'failed') {
      return false;
    }
    await (await this.db()).delete('uploads', id);
    return true;
  }

  /** How many files and bytes a user has queued (`failed` ones hold no bytes). */
  async uploadStats(userId: string): Promise<{ count: number; bytes: number }> {
    const uploads = (await this.listUploads(userId)).filter((upload) => upload.state !== 'failed');
    return { count: uploads.length, bytes: uploads.reduce((sum, upload) => sum + uploadBytes(upload), 0) };
  }

  /**
   * The queued files of a user whose `<bucket>/<path>` text is one of `texts`, with the ids to wait for: how a
   * change that names a file finds the file it depends on.
   */
  async uploadIdsFor(userId: string, texts: readonly string[]): Promise<string[]> {
    const wanted = new Set(texts);
    return (await this.listUploads(userId)).filter((upload) => upload.state !== 'failed' && wanted.has(`${upload.bucket}/${upload.path}`)).map((upload) => upload.id);
  }

  async getFile(bucket: string, path: string): Promise<CachedFile | undefined> {
    return (await this.db()).get('files', [bucket, path]);
  }

  async putFile(file: CachedFile): Promise<void> {
    await (await this.db()).put('files', file);
  }

  /** The files kept for reading offline by one user, the least recently used first. */
  async listFiles(userId: string): Promise<CachedFile[]> {
    const all = await (await this.db()).getAllFromIndex('files', 'by-user', userId);
    return all.filter((file) => typeof file.bucket === 'string' && typeof file.path === 'string').sort((a, b) => a.usedAt - b.usedAt);
  }

  async touchFile(bucket: string, path: string, usedAt: number): Promise<void> {
    const tx = (await this.db()).transaction('files', 'readwrite');
    const file = await tx.store.get([bucket, path]);
    if (file !== undefined) {
      await tx.store.put({ ...file, usedAt });
    }
    await tx.done;
  }

  async removeFile(bucket: string, path: string): Promise<void> {
    await (await this.db()).delete('files', [bucket, path]);
  }

  /** Closes the connection (tests). */
  // -------------------------------------------------------------------
  // Chat offline: the copy of the channels and recent messages, and the queue of what was done without a network
  // -------------------------------------------------------------------

  /**
   * Keeps exactly these channels (the ones the account belongs to) for the user. A channel the device had and the
   * server no longer lists (the account left it, was removed, the channel was deleted) goes with ALL its messages:
   * the sweep of design 3.7. Returns the ids that were removed. The cursor of a channel that stays is kept.
   */
  async replaceChatChannels(userId: string, channels: readonly ChatChannel[], now: number): Promise<string[]> {
    const db = await this.db();
    const tx = db.transaction(['chat_channels', 'chat_messages'], 'readwrite');
    const kept = new Set(channels.map((channel) => channel.id));
    const known = await tx.objectStore('chat_channels').index('by-user').getAll(userId);
    const removed: string[] = [];
    for (const record of known) {
      if (!kept.has(record.id)) {
        removed.push(record.id);
        await tx.objectStore('chat_channels').delete(record.id);
        for (const key of await tx.objectStore('chat_messages').index('by-channel').getAllKeys(record.id)) {
          await tx.objectStore('chat_messages').delete(key);
        }
      }
    }
    const before = new Map(known.map((record) => [record.id, record]));
    for (const channel of channels) {
      await tx.objectStore('chat_channels').put({ id: channel.id, userId, channel, cursor: before.get(channel.id)?.cursor ?? null, syncedAt: now });
    }
    await tx.done;
    return removed;
  }

  async listChatChannels(userId: string): Promise<ChatChannelRecord[]> {
    const all = await (await this.db()).getAllFromIndex('chat_channels', 'by-user', userId);
    return all.filter((record) => typeof record.id === 'string' && typeof record.channel === 'object');
  }

  async getChatChannel(userId: string, id: string): Promise<ChatChannelRecord | undefined> {
    const record = await (await this.db()).get('chat_channels', id);
    return record !== undefined && record.userId === userId ? record : undefined;
  }

  /** Moves where the catch-up of a channel resumes (null: read the channel again from the start). */
  async setChatCursor(userId: string, id: string, cursor: ChatCursor | null): Promise<void> {
    const tx = (await this.db()).transaction('chat_channels', 'readwrite');
    const record = await tx.store.get(id);
    if (record !== undefined && record.userId === userId) {
      await tx.store.put({ ...record, cursor });
    }
    await tx.done;
  }

  /** Changes fields of the kept copy of a channel (the unread counter after a read, the last message). */
  async patchChatChannel(userId: string, id: string, patch: Partial<ChatChannel>): Promise<void> {
    const tx = (await this.db()).transaction('chat_channels', 'readwrite');
    const record = await tx.store.get(id);
    if (record !== undefined && record.userId === userId) {
      await tx.store.put({ ...record, channel: { ...record.channel, ...patch } });
    }
    await tx.done;
  }

  /**
   * Keeps these messages of a channel (the newer copy of a message replaces the older one) and trims the channel to
   * its window: at most `max` top-level messages, none older than `minTime` (epoch ms), and only the replies of a
   * message that stays. `bumpReplies`: a reply seen for the first time raises the counter of its parent (a catch-up
   * brings the reply, the parent did not change).
   */
  async putChatMessages(
    userId: string,
    channelId: string,
    messages: readonly ChatMessage[],
    window: { max: number; minTime: number; bumpReplies?: boolean }
  ): Promise<void> {
    const db = await this.db();
    const tx = db.transaction('chat_messages', 'readwrite');
    const store = tx.store;
    const current = new Map<string, ChatMessage>();
    for (const row of await store.index('by-channel').getAll(channelId)) {
      if (row.userId === userId) {
        current.set(row.id, row.message);
      }
    }
    const incoming = new Set(messages.map((message) => message.id));
    for (const message of messages) {
      const clean: ChatMessage = { ...message };
      delete clean.local;
      const known = current.get(message.id);
      current.set(message.id, known ? { ...known, ...clean, author: clean.author ?? known.author } : clean);
      if (window.bumpReplies && known === undefined && message.parent_id !== null && !incoming.has(message.parent_id)) {
        const parent = current.get(message.parent_id);
        if (parent !== undefined) {
          current.set(parent.id, { ...parent, reply_count: parent.reply_count + 1, last_reply_at: message.created_at ?? parent.last_reply_at });
        }
      }
    }

    const top = [...current.values()].filter((message) => message.parent_id === null).sort((a, b) => compareMessageIds(b.id, a.id));
    const keep = new Set(top.filter((message, index) => index < window.max && !isOlderThan(message, window.minTime)).map((message) => message.id));
    for (const message of current.values()) {
      const stays = message.parent_id === null ? keep.has(message.id) : keep.has(message.parent_id);
      if (stays) {
        await store.put({ id: message.id, channelId, userId, message });
      } else {
        await store.delete(message.id);
      }
    }
    await tx.done;
  }

  /** The messages kept for a channel (replies included), oldest first. */
  async listChatMessages(userId: string, channelId: string): Promise<ChatMessage[]> {
    const rows = await (await this.db()).getAllFromIndex('chat_messages', 'by-channel', channelId);
    return rows
      .filter((row) => row.userId === userId && typeof row.message === 'object')
      .map((row) => row.message)
      .sort((a, b) => compareMessageIds(a.id, b.id));
  }

  /** Forgets every message kept for a channel (its catch-up starts again from the latest ones). */
  async clearChatMessages(userId: string, channelId: string): Promise<void> {
    const tx = (await this.db()).transaction('chat_messages', 'readwrite');
    for (const row of await tx.store.index('by-channel').getAll(channelId)) {
      if (row.userId === userId) {
        await tx.store.delete(row.id);
      }
    }
    await tx.done;
  }

  /** The chat queue of a user, in order of recording. A record that is not an entry is left out. */
  async listChatQueue(userId: string): Promise<ChatQueueEntry[]> {
    const all = await (await this.db()).getAllFromIndex('chat_queue', 'by-user', userId);
    return all.filter((entry) => typeof entry.id === 'string' && typeof entry.kind === 'string').sort((a, b) => (a.seq ?? 0) - (b.seq ?? 0));
  }

  /** Adds an entry at the end of the queue. */
  async addChatEntry(entry: ChatQueueEntry): Promise<void> {
    await (await this.db()).add('chat_queue', entry);
  }

  /** Changes an entry of the queue of the user (it is read again inside the transaction). False when it is gone. */
  async updateChatEntry(userId: string, id: string, change: (entry: ChatQueueEntry) => ChatQueueEntry | null): Promise<boolean> {
    const tx = (await this.db()).transaction('chat_queue', 'readwrite');
    const entry = await tx.store.index('by-id').get(id);
    if (entry === undefined || entry.userId !== userId || entry.seq === undefined) {
      await tx.done;
      return false;
    }
    const next = change(entry);
    if (next === null) {
      await tx.store.delete(entry.seq);
    } else {
      await tx.store.put({ ...next, seq: entry.seq });
    }
    await tx.done;
    return true;
  }

  /** We hold the lock: whatever is `sending` belongs to a request nobody waits for any more. */
  async resetChatSending(userId: string): Promise<void> {
    const tx = (await this.db()).transaction('chat_queue', 'readwrite');
    for (const entry of await tx.store.index('by-user').getAll(userId)) {
      if (entry.state === 'sending') {
        await tx.store.put({ ...entry, state: 'pending' });
      }
    }
    await tx.done;
  }

  async close(): Promise<void> {
    const opening = this.opening;
    this.opening = null;
    if (opening) {
      (await opening.catch(() => null))?.close();
    }
  }

  /** Closes and deletes the whole database (tests). */
  async destroy(): Promise<void> {
    await this.close();
    await deleteDB(this.name);
  }
}

/** Whether a message was written before `minTime` (epoch ms); one with no readable date is kept. */
function isOlderThan(message: ChatMessage, minTime: number): boolean {
  const at = message.created_at === null ? NaN : Date.parse(message.created_at);
  return !Number.isNaN(at) && at < minTime;
}

/** The `rows` object store of a transaction, as far as `restore` needs it. */
interface RowsStore {
  get(key: [string, string]): Promise<TableRow | undefined>;
  put(value: TableRow): Promise<unknown>;
}


/**
 * The base of the deletion of a record of a module: its `data__<key>` columns only (the server compares nothing else,
 * and a record may carry 100 of them), a multi-select value as the list it is, so that a record whose list changed
 * on the server is a conflict and not deleted blindly.
 */
function documentColumns(row: Record<string, unknown>): Record<string, unknown> {
  const columns: Record<string, unknown> = {};
  for (const [column, value] of Object.entries(row)) {
    if (!column.startsWith(MODULE_COLUMN_PREFIX)) {
      continue;
    }
    const plainList = Array.isArray(value) && value.length <= 100 && value.every((item) => item === null || ['string', 'number', 'boolean'].includes(typeof item));
    if (value === null || ['string', 'number', 'boolean'].includes(typeof value) || plainList) {
      columns[column] = value;
    }
  }
  return columns;
}

/** The columns of a row whose values are plain (what a delete's base can compare). */
function scalarColumns(row: Record<string, unknown>, only?: readonly string[]): Record<string, unknown> {
  const columns: Record<string, unknown> = {};
  for (const [column, value] of Object.entries(row)) {
    if (only !== undefined && !only.includes(column)) {
      continue;
    }
    if (value === null || ['string', 'number', 'boolean'].includes(typeof value)) {
      columns[column] = value;
    }
  }
  return columns;
}

/** Takes the smallest unexpired id of the user's pool for the table (and drops the expired ones); null when none is left. */
async function takeFromPool(
  pool: {
    index(name: 'by-user'): { getAll(query: string): Promise<IdPoolItem[]> };
    delete(key: [string, string, number]): Promise<void>;
  },
  userId: string,
  table: string,
  now: number
): Promise<number | null> {
  const mine = (await pool.index('by-user').getAll(userId)).filter((item) => item.table === table);
  const usable = mine.filter((item) => item.expiresAt > now).sort((a, b) => a.id - b.id);
  for (const item of mine.filter((candidate) => candidate.expiresAt <= now)) {
    await pool.delete([item.userId, item.table, item.id]);
  }
  const next = usable[0];
  if (next === undefined) {
    return null;
  }
  await pool.delete([next.userId, next.table, next.id]);
  return next.id;
}
/** What `OfflineStore.measure()` reports, in bytes (estimates: two bytes per character of the JSON). */
export interface StorageMeasure {
  total: number;
  /** The per-table copy kept by the pull, all tables. */
  rows: number;
  byTable: Record<string, number>;
  queries: number;
  responses: number;
  outbox: number;
  history: number;
  pool: number;
  /** Files waiting to be uploaded (their own cap, never given up). */
  uploads: number;
  /** Files kept "available offline" (their own cap, least recently used first). */
  files: number;
  /** The chat: channels and recent messages kept for reading offline, and what waits to be sent. */
  chat: number;
}

function sizeOf(value: unknown): number {
  try {
    return (JSON.stringify(value) ?? '').length * 2;
  } catch {
    return 0;
  }
}

/** The entry, waiting for `ids` as well as for what it already waited for (nothing to add: the entry as it is). */
function withDependencies(entry: OutboxEntry, ids: readonly string[] | undefined): OutboxEntry {
  const all = [...new Set([...(entry.dependsOn ?? []), ...(ids ?? [])])];
  if (all.length === 0) {
    return entry;
  }
  return { ...entry, dependsOn: all };
}

/** Bytes a stored file stands for (a record that is not a file counts nothing). */
function fileBytes(file: { size?: unknown }): number {
  return typeof file.size === 'number' && Number.isFinite(file.size) ? file.size : 0;
}
