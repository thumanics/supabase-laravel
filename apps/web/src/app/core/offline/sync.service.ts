import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { DestroyRef, Injectable, InjectionToken, NgZone, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';
import { AuthClient } from '../auth-client';
import { DATA_API_URL } from '../data-client/data-client.service';
import { parseContentRange } from '../data-client/query-string';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { CopyOwner, OFFLINE_TABLES, OfflineCache } from './offline-cache.service';
import { formatList } from '../data-client/query-string';
import { OfflineStore, SYNC_META_PREFIX, TableRow } from './offline-store';
import { SyncTableState, emptySyncState, parseSyncState } from './sync-state';

/** Base URL of the synchronisation API (`http://host/api` becomes `http://host/sync/v1`). */
export const SYNC_API_URL = new InjectionToken<string>('SYNC_API_URL', {
  providedIn: 'root',
  factory: () => `${environment.apiUrl.replace(/\/api\/?$/, '')}/sync/v1`
});

/** While online and visible, the tables are pulled again this often. */
export const SYNC_INTERVAL_MS = 60_000;

/** Rows (snapshot) or journal entries (changes) asked per page. */
export const SYNC_PAGE_SIZE = 500;

/** Keys checked per request of a sweep. */
export const SWEEP_CHUNK = 200;

/** Pages of one table in one run: a guard against a server that never says it is done. */
const MAX_PAGES = 2000;

/** What the server answers to `GET /sync/v1/pull` for one table. */
export interface PullResponse {
  epoch: string;
  resync: boolean;
  reason?: string;
  mode: 'snapshot' | 'changes' | 'resync';
  tables: Record<
    string,
    {
      primary_key: string;
      upserts: Record<string, unknown>[];
      /** `shared` tables only: keys deleted / that left the list. */
      deleted?: string[];
      removed?: string[];
      /** `row_scoped` tables only: some keys were deleted or not returned; check the ones we hold. */
      sweep?: boolean;
    }
  >;
  next_cursor: string | null;
  has_more: boolean;
}

/** One line of the synchronisation screen. */
export interface TableSyncStatus {
  table: string;
  rows: number;
  /** When the last page was applied (epoch ms), null when nothing was pulled yet. */
  lastPullAt: number | null;
  /** `none`: no copy; `snapshot`: first copy in progress or interrupted; `current`: cursor kept up to date. */
  cursor: 'none' | 'snapshot' | 'current';
  ready: boolean;
  syncing: boolean;
  /** Short reason the last attempt failed (HTTP status or code), null when it went well. */
  error: string | null;
}

/**
 * Keeps a per-table local copy of the synchronised tables current with the
 * incremental pull of the server (`GET /sync/v1/pull`, packages/sync).
 *
 * Per table: pages are pulled until the server says there is no more; each
 * page (upserts, deletions, rows that left the caller's visibility, and the
 * new cursor/epoch) is applied in ONE IndexedDB transaction. A `resync`
 * answer or a new epoch wipes the table and starts a snapshot again.
 *
 * It runs at sign-in and boot, when the server becomes reachable again, on an
 * interval while online and the tab is visible, and on demand. The copy is
 * bound to the user like the rest of the offline copy: the owner and the
 * clear-count are captured before a request leaves (`OfflineCache.captureOwner`)
 * and a page that arrives after a sign-out or a user switch is dropped.
 */
@Injectable({ providedIn: 'root' })
export class SyncService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = inject(SYNC_API_URL);
  private readonly dataUrl = inject(DATA_API_URL);
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly auth = inject(AuthClient);
  private readonly connectivity = inject(ConnectivityService);
  private readonly zone = inject(NgZone);

  /** The tables that are synchronised (the ones the offline copy caches). */
  readonly tables: readonly string[] = OFFLINE_TABLES;

  private readonly statuses = signal<TableSyncStatus[]>(this.tables.map((table) => blank(table)));
  readonly status = this.statuses.asReadonly();
  /** True while a run is going. */
  readonly running = signal(false);

  private current: Promise<void> | null = null;
  private again = false;
  private timer: ReturnType<typeof setInterval> | null = null;

  constructor() {
    // Sign-in, boot, and the server coming back: pull.
    effect(() => {
      const userId = this.auth.user()?.id;
      const online = this.connectivity.online();
      untracked(() => {
        if (userId !== undefined && userId !== null && online) {
          void this.syncAll();
        }
      });
    });

    // The screen follows the copy (a clear, a user switch, a page applied).
    effect(() => {
      this.cache.revision();
      untracked(() => void this.refresh());
    });

    this.zone.runOutsideAngular(() => {
      this.timer = setInterval(() => {
        if (!document.hidden) {
          this.zone.run(() => void this.syncAll());
        }
      }, SYNC_INTERVAL_MS);
    });
    const onVisible = () => {
      if (!document.hidden) {
        void this.syncAll();
      }
    };
    document.addEventListener('visibilitychange', onVisible);
    inject(DestroyRef).onDestroy(() => {
      document.removeEventListener('visibilitychange', onVisible);
      if (this.timer !== null) {
        clearInterval(this.timer);
      }
    });
  }

  /**
   * Pulls every synchronised table (or just `only`). One run at a time: a
   * call while a run is going asks for one more pass and returns the run.
   */
  syncAll(only?: string): Promise<void> {
    if (!this.canRun()) {
      return Promise.resolve();
    }
    if (this.current !== null) {
      this.again = true;
      return this.current;
    }
    this.running.set(true);
    this.current = (async () => {
      try {
        do {
          this.again = false;
          for (const table of this.tables) {
            if (only === undefined || only === table) {
              await this.syncTable(table);
            }
          }
        } while (this.again && this.canRun());
      } finally {
        this.current = null;
        this.running.set(false);
        await this.refresh();
      }
    })();
    return this.current;
  }

  /** Reloads the lines of the screen from the local store. */
  async refresh(): Promise<void> {
    const owner = this.cache.captureOwner();
    try {
      const mine = owner !== null && (await this.store.getMeta('owner')) === owner.userId;
      const states = mine ? await this.store.listSyncState() : {};
      const read: Omit<TableSyncStatus, 'syncing' | 'error'>[] = [];
      for (const table of this.tables) {
        const state = parseSyncState(states[table]);
        read.push({
          table,
          rows: mine ? await this.store.countRows(table) : 0,
          lastPullAt: state.lastPullAt,
          cursor: state.cursor === null ? 'none' : state.ready ? 'current' : 'snapshot',
          ready: state.ready
        });
      }
      // `syncing` and `error` belong to the pull in progress: they are taken from the lines AS THEY
      // ARE NOW, not as they were before the reads above (a pull that failed meanwhile keeps its error).
      this.statuses.update((current) =>
        read.map((line) => {
          const previous = current.find((candidate) => candidate.table === line.table);
          return { ...line, syncing: previous?.syncing ?? false, error: owner === null ? null : (previous?.error ?? null) };
        })
      );
    } catch {
      // No IndexedDB: the lines stay as they are.
    }
  }

  private canRun(): boolean {
    return this.auth.user() !== null && this.connectivity.online();
  }

  private patch(table: string, change: Partial<TableSyncStatus>): void {
    this.statuses.update((lines) => lines.map((line) => (line.table === table ? { ...line, ...change } : line)));
  }

  private async syncTable(table: string): Promise<void> {
    this.patch(table, { syncing: true });
    try {
      await this.pull(table);
      this.patch(table, { error: null });
    } catch (error) {
      this.patch(table, { error: describe(error) });
    } finally {
      this.patch(table, { syncing: false });
    }
  }

  private async pull(table: string): Promise<void> {
    let resyncs = 0;

    for (let page = 0; page < MAX_PAGES; page++) {
      // The user and the clear-count BEFORE the request leaves.
      const owner = this.cache.captureOwner();
      if (owner === null) {
        return;
      }
      const state = await this.readState(table, owner.userId);

      let params = new HttpParams().set('tables', table).set('limit', String(SYNC_PAGE_SIZE));
      if (state.cursor !== null) {
        params = params.set('cursor', state.cursor);
      }
      const response = await firstValueFrom(
        this.http.get<PullResponse>(`${this.baseUrl}/pull`, { params, withCredentials: true })
      );

      // Another epoch, or the server asks to start again: drop the table, start from a snapshot.
      if (response.resync || (state.epoch !== null && state.epoch !== response.epoch)) {
        if (++resyncs > 2) {
          throw new Error('resync loop');
        }
        await this.cache.commit(owner, () => this.store.resetTable(table, null));
        continue;
      }

      const part = response.tables[table];
      if (part === undefined || response.next_cursor === null) {
        throw new Error('bad answer');
      }

      const upserts: TableRow[] = part.upserts.map((row) => ({ table, key: String(row[part.primary_key]), row }));
      const next: SyncTableState = {
        epoch: response.epoch,
        cursor: response.next_cursor,
        // A snapshot is not a copy until its replay has been applied.
        ready: response.mode === 'changes' && !response.has_more ? true : state.ready && response.mode === 'changes',
        primaryKey: part.primary_key,
        lastPullAt: this.cache.timestamp(),
        sweepPending: state.sweepPending || part.sweep === true
      };

      const applied = await this.cache.commit(owner, () =>
        this.store.applyPage(table, {
          upserts,
          remove: [...(part.deleted ?? []), ...(part.removed ?? [])],
          state: JSON.stringify(next)
        }, owner.userId)
      );
      if (!applied) {
        // Signed out, or another user signed in, while the request was out.
        return;
      }
      if (!response.has_more) {
        // Once per cycle: the keys held are checked against what the caller sees now.
        if (next.sweepPending && next.ready) {
          await this.sweep(table, owner, next);
        }
        return;
      }
    }
    throw new Error('too many pages');
  }

  /**
   * The pull state of a table, for the user the request is made for: the state
   * (and its "ready") of a copy another user owned is never inherited.
   */
  private async readState(table: string, userId: string): Promise<SyncTableState> {
    try {
      if ((await this.store.getMeta('owner')) !== userId) {
        return emptySyncState();
      }
      return parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${table}`));
    } catch {
      return emptySyncState();
    }
  }

  /**
   * A row-scoped table does not say which rows left the caller's view: the
   * keys held locally are asked of the Data API (`GET /rest/v1/{table}?select=<pk>&<pk>=in.(...)`,
   * on the primary), and the ones it no longer returns are dropped. Chunks of
   * `SWEEP_CHUNK`; a chunk the server cut short (its own row cap) is split
   * until the answer is complete, so that a cap is never taken for a loss.
   */
  private async sweep(table: string, owner: CopyOwner, state: SyncTableState): Promise<void> {
    const key = state.primaryKey;
    if (key === null) {
      return;
    }
    const held = (await this.store.listRows(table)).map((entry) => entry.key);
    const gone: string[] = [];
    const check = async (keys: string[]): Promise<void> => {
      if (keys.length === 0) {
        return;
      }
      const response = await firstValueFrom(
        this.http.get<Record<string, unknown>[]>(`${this.dataUrl}/${encodeURIComponent(table)}`, {
          params: new HttpParams().set('select', key).set(key, `in.${formatList(keys)}`),
          headers: { Prefer: 'count=exact, read=primary' },
          observe: 'response',
          withCredentials: true
        })
      );
      const rows = response.body ?? [];
      const total = parseContentRange(response.headers.get('Content-Range'));
      if (total !== null && total > rows.length && keys.length > 1) {
        const middle = Math.ceil(keys.length / 2);
        await check(keys.slice(0, middle));
        await check(keys.slice(middle));
        return;
      }
      const seen = new Set(rows.map((row) => String(row[key])));
      gone.push(...keys.filter((candidate) => !seen.has(candidate)));
    };
    for (let i = 0; i < held.length; i += SWEEP_CHUNK) {
      await check(held.slice(i, i + SWEEP_CHUNK));
    }

    await this.cache.commit(owner, () =>
      this.store.applyPage(table, {
        upserts: [],
        remove: gone,
        state: JSON.stringify({ ...state, sweepPending: false } satisfies SyncTableState)
      })
    );
  }
}

function blank(table: string): TableSyncStatus {
  const state = emptySyncState();
  return { table, rows: 0, lastPullAt: state.lastPullAt, cursor: 'none', ready: false, syncing: false, error: null };
}

function describe(error: unknown): string {
  if (error instanceof HttpErrorResponse) {
    return isNetworkFailure(error.status) ? 'network' : `HTTP ${error.status}`;
  }
  return error instanceof Error ? error.message : 'error';
}
