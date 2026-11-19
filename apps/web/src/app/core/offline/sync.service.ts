import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { DestroyRef, Injectable, InjectionToken, Injector, NgZone, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';
import { AuthClient } from '../auth-client';
import { DATA_API_URL } from '../data-client/data-client.service';
import { parseContentRange } from '../data-client/query-string';
import { AccountStateService } from './account-state.service';
import { ChatOfflineService } from './chat-offline.service';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { CopyOwner, OFFLINE_TABLES, OfflineCache } from './offline-cache.service';
import { formatList } from '../data-client/query-string';
import { OfflineStore, SYNC_META_PREFIX, TableRow } from './offline-store';
import { protectsRow } from './outbox-model';
import { ServerClock } from './server-clock.service';
import { EVICT_COOLDOWN_MS, StorageBudgetService } from './storage-budget.service';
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

/** The synchronised tables the application serves itself (no Data API route): their sweep asks `/sync/v1/visible`. */
export const SERVED_BY_APPLICATION: readonly string[] = ['module_records'];

/** Keys checked per request of a sweep. */
export const SWEEP_CHUNK = 200;

/**
 * A table whose rows depend on who asks (`row_scoped`) is checked against the Data
 * API at least this often, even when no pull said anything left (a policy that
 * depends on another table, or on time, changes visibility without a journal entry
 * for the caller's key). Measured with the trusted clock (`ServerClock`).
 */
export const SWEEP_INTERVAL_MS = 6 * 60 * 60 * 1000;

/** Chunks (one request of `SWEEP_CHUNK` keys each) of ONE table in one run: the rest resumes at the next run. */
export const SWEEP_MAX_CHUNKS = 10;

/** Pages of one table in one run: a guard against a server that never says it is done. */
const MAX_PAGES = 2000;

/** What the server answers to `GET /sync/v1/pull` for one table. */
export interface PullResponse {
  epoch: string;
  /** The server's clock when it answered (ISO 8601): the reference of every age window. */
  server_time?: string;
  resync: boolean;
  reason?: string;
  mode: 'snapshot' | 'changes' | 'resync';
  tables: Record<
    string,
    {
      primary_key: string;
      /** `shared`: the server names what left; `row_scoped`: the device checks the keys it holds. */
      visibility?: 'shared' | 'row_scoped';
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
  /** A visibility check (sweep) is owed or in progress for this table. */
  sweeping: boolean;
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
 *
 * Visibility sweep (`row_scoped` tables). Such a table does not name the rows that
 * left the caller's view, so the device asks the Data API, with the caller's own
 * rights, which of ITS keys still exist. The sweep is owed (`sweepPending`, kept
 * with the cursor) when a pull says keys may have left (`sweep`), and every
 * `SWEEP_INTERVAL_MS` regardless. It goes in chunks of `SWEEP_CHUNK` keys, at most
 * `SWEEP_MAX_CHUNKS` requests per table per run, and records how far it got
 * (`sweepAfter`) with each chunk, so that a reload, a 429 or a lost connection resumes
 * where it stopped. It never drops a row that has a change waiting in the outbox
 * (an unsent creation, an edit, a delete): that change decides when it is sent.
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
  private readonly clock = inject(ServerClock);
  private readonly account = inject(AccountStateService);
  private readonly budget = inject(StorageBudgetService);
  private readonly injector = inject(Injector);

  /** The tables that are synchronised (the ones the offline copy caches). */
  readonly tables: readonly string[] = OFFLINE_TABLES;

  private readonly statuses = signal<TableSyncStatus[]>(this.tables.map((table) => blank(table)));
  readonly status = this.statuses.asReadonly();
  /** True while a run is going. */
  readonly running = signal(false);

  private current: Promise<void> | null = null;
  private again = false;
  private halted = false;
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
        this.clock.tick();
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
    this.halted = false;
    this.current = (async () => {
      try {
        do {
          this.again = false;
          for (const table of this.tables) {
            if (only === undefined || only === table) {
              await this.syncTable(table);
            }
            if (this.halted) {
              return;
            }
          }
        } while (this.again && this.canRun());
        if (only === undefined) {
          await this.catchUpChat();
        }
      } finally {
        this.current = null;
        this.running.set(false);
        await this.refresh();
        // Room and hygiene after a run: measured, and given back in a defined order when over budget.
        void this.budget.afterSync();
      }
    })();
    return this.current;
  }

  /**
   * The chat is not a table of the journal (it is served by /api/chat, see ChatOfflineService): once the chat was
   * opened on this device, a run of the synchronisation also catches its copy up (the channels the account still
   * belongs to, the messages written or changed since). It never fails a run.
   */
  private async catchUpChat(): Promise<void> {
    try {
      await this.injector.get(ChatOfflineService).catchUp();
    } catch {
      // Not reachable now: the next run tries again.
    }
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
          ready: state.ready,
          sweeping: state.sweepPending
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
    return this.auth.user() !== null && this.connectivity.online() && !this.account.suspended();
  }

  private patch(table: string, change: Partial<TableSyncStatus>): void {
    this.statuses.update((lines) => lines.map((line) => (line.table === table ? { ...line, ...change } : line)));
  }

  private async syncTable(table: string): Promise<void> {
    this.patch(table, { syncing: true });
    // The user the request in flight was made for (read before it leaves): a refusal of the account is for THAT user.
    const sent: { owner: CopyOwner | null } = { owner: null };
    try {
      await this.pull(table, sent);
      this.patch(table, { error: null });
    } catch (error) {
      // The account changed while the device was away (blocked, banned, a table no longer allowed)?
      const refusal = await this.account.onRefusal(error, { table, owner: sent.owner }).catch(() => null);
      if (refusal !== null && (refusal.reason === 'blocked' || refusal.reason === 'banned' || refusal.reason === 'signed_out')) {
        // Nothing else will be accepted: no other table is tried, no timer retries.
        this.halted = true;
      }
      this.patch(table, { error: refusal !== null ? refusal.reason : describe(error) });
    } finally {
      this.patch(table, { syncing: false });
    }
  }

  private async pull(table: string, sent: { owner: CopyOwner | null }): Promise<void> {
    let resyncs = 0;

    for (let page = 0; page < MAX_PAGES; page++) {
      // The user and the clear-count BEFORE the request leaves.
      const owner = this.cache.captureOwner();
      sent.owner = owner;
      if (owner === null) {
        return;
      }
      const state = await this.readState(table, owner.userId);
      // Given up to free room a moment ago: not copied again straight away (it would be given up again).
      if (state.evictedAt !== null && state.cursor === null && this.cache.timestamp() - state.evictedAt < EVICT_COOLDOWN_MS) {
        return;
      }

      let params = new HttpParams().set('tables', table).set('limit', String(SYNC_PAGE_SIZE));
      if (state.cursor !== null) {
        params = params.set('cursor', state.cursor);
      }
      const response = await firstValueFrom(
        this.http.get<PullResponse>(`${this.baseUrl}/pull`, { params, withCredentials: true })
      );
      // The server's clock: every age window of the copy is measured with it, not with the device's.
      this.clock.observe(response.server_time);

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

      const now = this.cache.timestamp();
      const upserts: TableRow[] = part.upserts.map((row) => ({ table, key: String(row[part.primary_key]), row }));
      const ready = response.mode === 'changes' && !response.has_more ? true : state.ready && response.mode === 'changes';
      const next: SyncTableState = {
        ...state,
        epoch: response.epoch,
        cursor: response.next_cursor,
        // A snapshot is not a copy until its replay has been applied.
        ready,
        primaryKey: part.primary_key,
        lastPullAt: now,
        // An old server does not say: the device then checks (cheap, and the safe side).
        visibility: part.visibility ?? 'row_scoped',
        // The keys held may have changed under a running sweep: it starts again from the first key.
        sweepPending: state.sweepPending || part.sweep === true,
        sweepAfter: part.sweep === true ? null : state.sweepAfter,
        // A fresh copy is as visible-correct as a sweep can make it.
        lastSweepAt: ready && !state.ready ? now : state.lastSweepAt,
        lastUsedAt: this.budget.lastUsed(table) ?? state.lastUsedAt,
        evictedAt: null
      };

      const applied = await this.cache.commit(owner, () =>
        this.store.applyPage(table, {
          upserts,
          remove: [...(part.deleted ?? []), ...(part.removed ?? [])],
          state: JSON.stringify(next)
        }, owner.userId)
      );
      if (!applied) {
        // Signed out, or another user signed in, while the request was out (or the browser had no room: see `OfflineCache.commit`).
        return;
      }
      if (!response.has_more) {
        // Owed after a pull that said keys left, and at least every SWEEP_INTERVAL_MS for a row-scoped table.
        let due = next;
        if (due.ready && due.visibility !== 'shared' && !due.sweepPending && now - (due.lastSweepAt ?? 0) >= SWEEP_INTERVAL_MS) {
          due = { ...due, sweepPending: true, sweepAfter: null };
        }
        if (due.sweepPending && due.ready) {
          await this.sweep(table, owner, due);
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
   * on the primary, under the caller's rights), and the ones it no longer returns are
   * dropped.
   *
   *  - chunked: `SWEEP_CHUNK` keys per request, at most `SWEEP_MAX_CHUNKS` requests per run;
   *    a chunk the server cut short (its own row cap) is split until the answer is
   *    complete, so that a cap is never taken for a loss;
   *  - resumable: the keys are checked in key order and `sweepAfter` is written with each
   *    chunk, in the same transaction as its removals; the state says `sweepPending` until
   *    the last chunk is done. A reload, a refusal (429) or a lost connection leaves it owed;
   *  - never destructive for what is not on the server yet: the keys of rows with a live change
   *    in the outbox are not even asked about, and the store refuses to drop them (`keepLive`).
   */
  private async sweep(table: string, owner: CopyOwner, state: SyncTableState): Promise<void> {
    const key = state.primaryKey;
    if (key === null) {
      return;
    }
    // Only a change that is really about to be sent protects its row (not a conflict, not a change too old to go):
    // the others are asked about, and the row goes when the server no longer shows it.
    const now = this.cache.timestamp();
    const waiting = new Set(
      (await this.store.listOutbox(owner.userId).catch(() => []))
        .filter((entry) => entry.table === table && protectsRow(entry, now))
        .map((entry) => entry.key)
    );
    const after = state.sweepAfter;
    const candidates = (await this.store.listRows(table))
      .map((entry) => entry.key)
      .filter((candidate) => !waiting.has(candidate) && (after === null || candidate > after))
      .sort();

    const check = async (keys: string[]): Promise<string[]> => {
      if (keys.length === 0) {
        return [];
      }
      if (SERVED_BY_APPLICATION.includes(table)) {
        // A table the application serves itself has no Data API route: the sync endpoint answers which of THESE keys
        // the caller still sees (never a key that was not asked about).
        const answer = await firstValueFrom(
          this.http.get<{ keys?: unknown }>(`${this.baseUrl}/visible`, {
            params: new HttpParams().set('table', table).set('keys', keys.join(',')),
            withCredentials: true
          })
        );
        const still = new Set(Array.isArray(answer.keys) ? answer.keys.map((item) => String(item)) : []);
        return keys.filter((candidate) => !still.has(candidate));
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
        return [...(await check(keys.slice(0, middle))), ...(await check(keys.slice(middle)))];
      }
      const seen = new Set(rows.map((row) => String(row[key])));
      return keys.filter((candidate) => !seen.has(candidate));
    };

    let chunks = 0;
    for (let i = 0; i < candidates.length; i += SWEEP_CHUNK) {
      if (chunks >= SWEEP_MAX_CHUNKS) {
        // Bounded cost per run: the progress is on disk, the next run goes on.
        return;
      }
      const chunk = candidates.slice(i, i + SWEEP_CHUNK);
      const gone = await check(chunk);
      chunks++;
      const progress = chunk[chunk.length - 1];
      const ok = await this.cache.commit(owner, async () => {
        const fresh = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${table}`));
        await this.store.applyPage(
          table,
          { upserts: [], remove: gone, state: JSON.stringify({ ...fresh, sweepPending: true, sweepAfter: progress } satisfies SyncTableState) },
          owner.userId,
          { keepLive: true, now }
        );
      });
      if (!ok) {
        return;
      }
    }

    await this.cache.commit(owner, async () => {
      const fresh = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${table}`));
      await this.store.applyPage(
        table,
        {
          upserts: [],
          remove: [],
          state: JSON.stringify({ ...fresh, sweepPending: false, sweepAfter: null, lastSweepAt: this.cache.timestamp() } satisfies SyncTableState)
        },
        owner.userId,
        { keepLive: true, now }
      );
    });
  }
}

function blank(table: string): TableSyncStatus {
  const state = emptySyncState();
  return { table, rows: 0, lastPullAt: state.lastPullAt, cursor: 'none', ready: false, syncing: false, error: null, sweeping: false };
}

function describe(error: unknown): string {
  if (error instanceof HttpErrorResponse) {
    return isNetworkFailure(error.status) ? 'network' : `HTTP ${error.status}`;
  }
  return error instanceof Error ? error.message : 'error';
}
