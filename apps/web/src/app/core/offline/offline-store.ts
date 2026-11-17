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
export const OFFLINE_DB_VERSION = 2;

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

/** Keys of the `meta` store: who owns the copy, the local session snapshot (JSON text). */
export type MetaKey = 'owner' | 'session';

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

  /** Drops the cached answers; keeps the metadata. */
  async clearCopy(): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['queries', 'responses'], 'readwrite');
    await Promise.all([tx.objectStore('queries').clear(), tx.objectStore('responses').clear(), tx.done]);
  }

  /**
   * Another account takes the copy over: drops the cached answers and the
   * owner, keeps the rest of the metadata (the session snapshot has its own
   * life, written by the sign-in that caused this switch).
   */
  async clearForNewOwner(): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['queries', 'responses', 'meta'], 'readwrite');
    await Promise.all([
      tx.objectStore('queries').clear(),
      tx.objectStore('responses').clear(),
      tx.objectStore('meta').delete('owner'),
      tx.done
    ]);
  }

  /** Drops everything: the copy, who owned it and the session snapshot. */
  async clearAll(): Promise<void> {
    const db = await this.db();
    const tx = db.transaction(['queries', 'responses', 'meta'], 'readwrite');
    await Promise.all([
      tx.objectStore('queries').clear(),
      tx.objectStore('responses').clear(),
      tx.objectStore('meta').clear(),
      tx.done
    ]);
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
