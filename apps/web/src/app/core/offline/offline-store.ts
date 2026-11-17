import { Injectable, InjectionToken, inject } from '@angular/core';
import { DBSchema, IDBPDatabase, IDBPTransaction, StoreNames, deleteDB, openDB } from 'idb';

/** Name of the IndexedDB database holding the local copy. */
export const OFFLINE_DB_NAME = new InjectionToken<string>('OFFLINE_DB_NAME', {
  providedIn: 'root',
  factory: () => 'app-offline'
});

/**
 * Structure version of the local database. Raise it with a new entry of
 * `MIGRATIONS`, never by editing an existing one.
 */
export const OFFLINE_DB_VERSION = 1;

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

/** Keys of the `meta` store. */
export type MetaKey = 'owner';

interface OfflineSchema extends DBSchema {
  /** Small values: who owns the copy. Never dropped by a migration. */
  meta: { key: MetaKey; value: string };
  /** The copy: one entry per cached query. May be recreated by a migration. */
  queries: {
    key: string;
    value: CachedQuery;
    indexes: { 'by-table': string };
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
      const db = await openDB<OfflineSchema>(this.name, OFFLINE_DB_VERSION, options);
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
      // In step 1 it holds nothing but a disposable copy: start again. From
      // the step with an outbox this branch must refuse to open instead.
      await deleteDB(this.name);
      return openDB<OfflineSchema>(this.name, OFFLINE_DB_VERSION, options);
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

  /** Drops the cached answers; keeps the metadata. */
  async clearCopy(): Promise<void> {
    await (await this.db()).clear('queries');
  }

  /** Drops everything: the copy and who owned it. */
  async clearAll(): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['queries', 'meta'], 'readwrite');
    await Promise.all([tx.objectStore('queries').clear(), tx.objectStore('meta').clear(), tx.done]);
  }

  /** Closes the connection (tests). */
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
