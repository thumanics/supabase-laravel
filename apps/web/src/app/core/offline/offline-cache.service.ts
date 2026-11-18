import { Injectable, Injector, computed, inject, signal } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Observable, from, map, of, switchMap } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RestError, RestRequest, RestResponse } from '../data-client/rest-types';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { OFFLINE_MAX_AGE_DAYS, OFFLINE_MAX_AGE_MS } from './offline-cache.constants';
import { SessionSnapshotService } from './session-snapshot.service';
import { clearPersonalStorage } from './local-state';
import { ServerClock } from './server-clock.service';
import { FOREIGN_OUTBOX_MAX_AGE_MS, HISTORY_MAX_AGE_MS, StorageBudgetService, isQuotaError } from './storage-budget.service';
import { evaluateLocalQuery, parseLocalQuery } from './local-query';
import { CachedQuery, CachedResponse, OfflineStore, SYNC_META_PREFIX, queryKey } from './offline-store';
import { parseSyncState } from './sync-state';

/**
 * Tables whose reads are kept in the local copy (step 1: read only). The
 * reference tables of the Data API; `categories` is the pilot business table.
 * `users` is deliberately absent: an administrator reads every account through
 * the Data API and none of that belongs in a browser store.
 */
export const OFFLINE_TABLES: readonly string[] = ['countries', 'categories', 'menus', 'roles', 'permissions', 'module_records'];

/** The pilot business table of step 1. */
export const OFFLINE_PILOT_TABLE = 'categories';

export { OFFLINE_MAX_AGE_DAYS, OFFLINE_MAX_AGE_MS };

/** While the server is unreachable, one request in this period tries the network again. */
export const OFFLINE_PROBE_MS = 15_000;

export const OFFLINE_ERROR_WRITE = 'OFFLINE_WRITE';
export const OFFLINE_ERROR_UNAVAILABLE = 'OFFLINE_UNAVAILABLE';

const FALLBACK_MESSAGES: Record<string, string> = {
  'offline.online_only': 'Available online only.',
  'offline.not_available': 'Not available offline.'
};

/** The user and the clear-count the copy had when a request was sent. */
export interface CopyOwner {
  userId: string;
  epoch: number;
}

/** One line of the synchronisation screen. */
export interface CachedTableSummary {
  table: string;
  queries: number;
  /** Rows of the largest cached answer of the table (answers overlap, rows are not summed). */
  rows: number;
  /** Most recent fetch (epoch ms). */
  fetchedAt: number;
  bytes: number;
}

/**
 * The cache policy of the Data API reads: network first, local copy when the
 * network fails or the browser is offline.
 *
 * - online: the request goes to the server; a successful answer replaces the
 *   local copy of that query (with its `fetched_at`);
 * - network failure (status 0 / 502 / 503 / 504) or browser offline: the copy
 *   of the same query, marked `fromCache`; nothing cached = a clear error;
 * - any other error (401, 403, 422, 500...) is the server's verdict and passes
 *   through, the copy is neither read nor touched;
 * - writes are never queued in step 1: offline they fail at once with a
 *   translated message.
 *
 * The copy only holds what the API returned to the signed-in user, and is
 * dropped when that user signs out or another one signs in.
 */
@Injectable({ providedIn: 'root' })
export class OfflineCache {
  private readonly store = inject(OfflineStore);
  private readonly connectivity = inject(ConnectivityService);
  private readonly auth = inject(AuthClient);
  private readonly snapshot = inject(SessionSnapshotService);
  private readonly clock = inject(ServerClock);
  private readonly budget = inject(StorageBudgetService);
  // Resolved when a message is needed, not at construction: the service is
  // reached by every DataClient, including those of specs with no i18n.
  private readonly injector = inject(Injector);

  /** Serialises the writes to the store, in the order they were asked. */
  private queue: Promise<void> = Promise.resolve();
  /** Raised by every clear: an in-flight write started before it is dropped. */
  private epoch = 0;
  /** When the network was last tried while the server was known unreachable. */
  private lastProbeAt = -Infinity;

  /** When the newest cached answer was fetched; null with an empty copy. */
  readonly lastFetchAt = signal<number | null>(null);
  /** An answer older than the maximum age was served from the copy. */
  readonly servedStale = signal(false);
  /** Bumped when the copy changes, so the synchronisation screen reloads. */
  readonly revision = signal(0);

  /** Offline with data the user must not trust without reconnecting. */
  readonly stale = computed(() => {
    if (this.connectivity.online()) {
      return false;
    }
    const at = this.lastFetchAt();
    return this.servedStale() || (at !== null && this.now() - at > OFFLINE_MAX_AGE_MS);
  });

  /**
   * Clock, overridable in tests. The TRUSTED time (`ServerClock`): the server's, carried
   * by every pull, push and reservation, moved on by a monotonic timer; the device's own
   * clock only before the server has ever answered. A device clock set back extends nothing.
   */
  protected now(): number {
    return this.clock.now();
  }

  /** Waits for the pending writes to the store (tests, sign-out). */
  idle(): Promise<void> {
    return this.queue;
  }

  isCacheable(request: RestRequest): boolean {
    return request.method === 'GET' && OFFLINE_TABLES.includes(request.table);
  }

  /** Applies the policy to `request`; `network` sends it for real. */
  execute(
    request: RestRequest,
    network: () => Observable<RestResponse<unknown>>
  ): Observable<RestResponse<unknown>> {
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      return this.writeThrough(network);
    }
    if (!this.isCacheable(request)) {
      return this.readWithoutCopy(network);
    }

    const userId = this.userId();
    if (userId === null) {
      // No known session: nothing to attribute a copy to, nothing to serve.
      return this.readWithoutCopy(network);
    }
    const key = queryKey(request.table, request.query, request.headers);

    if (this.connectivity.browserOffline()) {
      return this.fromCopy(request, key, userId);
    }
    // Read now, not when the answer arrives (see `remember`).
    const epoch = this.epoch;
    return network().pipe(
      switchMap((response) => {
        if (response.error === null) {
          this.remember(request, key, userId, epoch, response);
          return of(response);
        }
        if (isNetworkFailure(response.status)) {
          return this.fromCopy(request, key, userId);
        }
        return of(response);
      })
    );
  }

  // ---------------------------------------------------------------------
  // Owner of the copy
  // ---------------------------------------------------------------------

  /** A user is signed in: drop the copy of anyone else, remember who owns it. */
  bindUser(userId: string): Promise<void> {
    return this.enqueue(async () => {
      const owner = await this.store.getMeta('owner');
      if (owner !== undefined && owner !== userId) {
        this.epoch++;
        clearPersonalStorage();
        await this.store.clearForNewOwner();
        this.lastFetchAt.set(null);
        this.servedStale.set(false);
      }
      await this.store.setMeta('owner', userId);
      // Hygiene of a sign-in: what other users left queued for ever, and a history that grew old.
      await this.clock.ready();
      await this.store.purgeForeignOutbox(userId, this.now() - FOREIGN_OUTBOX_MAX_AGE_MS).catch(() => 0);
      await this.store.pruneHistory(this.now() - HISTORY_MAX_AGE_MS).catch(() => 0);
      const newest = [...(await this.store.listQueries()), ...(await this.store.listResponses())].reduce<number | null>(
        (max, entry) => (max === null || entry.fetchedAt > max ? entry.fetchedAt : max),
        null
      );
      this.lastFetchAt.set(newest);
      this.revision.update((value) => value + 1);
    });
  }

  /** Signed out: the copy goes with the session. */
  onSignedOut(): Promise<void> {
    return this.clear();
  }

  /** Drops the whole local copy (sign-out, user switch, the "clear" button). */
  clear(): Promise<void> {
    this.epoch++;
    // The small things kept outside IndexedDB (an administrator's last SQL, upload and job states).
    clearPersonalStorage();
    // The whole store is wiped below, the session snapshot with it.
    this.snapshot.discardPending();
    this.lastFetchAt.set(null);
    this.servedStale.set(false);
    return this.enqueue(async () => {
      await this.store.clearAll();
      this.revision.update((value) => value + 1);
    });
  }

  /** Cached tables for the synchronisation screen. */
  async summary(): Promise<CachedTableSummary[]> {
    await this.queue;
    const userId = this.userId();
    try {
      if (userId === null || (await this.store.getMeta('owner')) !== userId) {
        return [];
      }
      const byTable = new Map<string, CachedTableSummary>();
      for (const entry of await this.store.listQueries()) {
        const line = byTable.get(entry.table) ?? {
          table: entry.table,
          queries: 0,
          rows: 0,
          fetchedAt: 0,
          bytes: 0
        };
        line.queries++;
        line.rows = Math.max(line.rows, entry.rows);
        line.fetchedAt = Math.max(line.fetchedAt, entry.fetchedAt);
        line.bytes += entry.bytes;
        byTable.set(entry.table, line);
      }
      // The legacy HTTP reads: one line per endpoint, named `api/<endpoint>`.
      for (const entry of await this.store.listResponses()) {
        const table = `api/${entry.group}`;
        const line = byTable.get(table) ?? { table, queries: 0, rows: 0, fetchedAt: 0, bytes: 0 };
        line.queries++;
        line.rows = Math.max(line.rows, entry.rows);
        line.fetchedAt = Math.max(line.fetchedAt, entry.fetchedAt);
        line.bytes += entry.bytes;
        byTable.set(table, line);
      }
      return [...byTable.values()].sort((a, b) => a.table.localeCompare(b.table));
    } catch {
      return [];
    }
  }

  // ---------------------------------------------------------------------
  // Internals
  // ---------------------------------------------------------------------

  /**
   * True when the server is known to be unreachable and a probe is not due:
   * the caller answers from the copy at once instead of trying the network.
   * One call in `OFFLINE_PROBE_MS` returns false (and is the probe), so the
   * return of the server is noticed without every request paying for a try.
   */
  skipNetwork(): boolean {
    if (!this.connectivity.offline()) {
      return false;
    }
    const now = this.now();
    if (now - this.lastProbeAt >= OFFLINE_PROBE_MS) {
      this.lastProbeAt = now;
      return false;
    }
    return true;
  }

  /** Who the copy belongs to right now, to be read BEFORE a request is sent. */
  captureOwner(): CopyOwner | null {
    const userId = this.userId();
    return userId === null ? null : { userId, epoch: this.epoch };
  }

  /** Id of the signed-in user as text (the API sends a number), null with no session. */
  currentUserId(): string | null {
    return this.userId();
  }

  /**
   * Keeps an allow-listed HTTP answer for the signed-in user. Dropped when the
   * user changed, or the copy was cleared, between the request and now.
   */
  rememberHttp(entry: CachedResponse, owner: CopyOwner | null): void {
    // `owner` was captured BEFORE the request left: an answer that arrives
    // after a sign-out or a user switch is never stored under the new user.
    if (owner === null) {
      return;
    }
    const { userId, epoch } = owner;
    void this.enqueue(async () => {
      if (epoch !== this.epoch || this.userId() !== userId) {
        return;
      }
      const stored = await this.store.getMeta('owner');
      if (stored !== undefined && stored !== userId) {
        await this.store.clearForNewOwner();
      }
      if (stored !== userId) {
        await this.store.setMeta('owner', userId);
      }
      await this.store.putResponse(entry);
      this.lastFetchAt.update((value) => (value === null || entry.fetchedAt > value ? entry.fetchedAt : value));
      this.servedStale.set(false);
      this.revision.update((value) => value + 1);
    });
  }

  /** The stored HTTP answer of `key` for the signed-in user; null when none (or another owner). */
  async readHttp(key: string): Promise<{ entry: CachedResponse; stale: boolean } | null> {
    const userId = this.userId();
    if (userId === null) {
      return null;
    }
    await this.queue;
    try {
      if ((await this.store.getMeta('owner')) !== userId) {
        return null;
      }
      const entry = await this.store.getResponse(key);
      if (!entry) {
        return null;
      }
      const stale = this.now() - entry.fetchedAt > OFFLINE_MAX_AGE_MS;
      if (stale) {
        this.servedStale.set(true);
      }
      return { entry, stale };
    } catch {
      return null;
    }
  }

  /**
   * Runs `job` (a write to the store) only if the copy still belongs to the
   * user and the clear-count `owner` was captured with BEFORE the request left:
   * an answer that arrives after a sign-out or a user switch is dropped. The
   * store's owner is claimed first, like `rememberHttp` does. Resolves false
   * when the job was dropped.
   */
  commit(owner: CopyOwner | null, job: () => Promise<void>): Promise<boolean> {
    if (owner === null) {
      return Promise.resolve(false);
    }
    let ran = false;
    return this.enqueue(async () => {
      if (owner.epoch !== this.epoch || this.userId() !== owner.userId) {
        return;
      }
      const stored = await this.store.getMeta('owner');
      if (stored !== undefined && stored !== owner.userId) {
        await this.store.clearForNewOwner();
      }
      if (stored !== owner.userId) {
        await this.store.setMeta('owner', owner.userId);
      }
      await job();
      ran = true;
      this.revision.update((value) => value + 1);
    }).then(() => ran);
  }

  /** The translated "available online only" / "not available offline" message. */
  offlineMessage(kind: 'write' | 'read'): string {
    return this.message(kind === 'write' ? 'offline.online_only' : 'offline.not_available');
  }

  /** Wall clock used for `fetchedAt` (overridable in tests through `now`). */
  timestamp(): number {
    return this.now();
  }

  private userId(): string | null {
    // The API sends the id as a number, the types say string: both are
    // accepted, and compared as text with the owner of the copy.
    const id: unknown = this.auth.user()?.id;
    if (typeof id === 'number' && Number.isFinite(id)) {
      return String(id);
    }
    return typeof id === 'string' && id !== '' ? id : null;
  }

  private enqueue(job: () => Promise<void>): Promise<void> {
    const next = this.queue.then(job).catch((error: unknown) => {
      // The browser has no room left: give up what can be given up, in the defined order (see StorageBudgetService).
      if (isQuotaError(error)) {
        void this.budget.onQuotaExceeded();
      }
    });
    this.queue = next;
    return next;
  }

  /** A write: never queued in step 1, fails at once when the network is not there. */
  private writeThrough(network: () => Observable<RestResponse<unknown>>): Observable<RestResponse<unknown>> {
    if (this.connectivity.browserOffline()) {
      return of(this.failure(OFFLINE_ERROR_WRITE, 'offline.online_only'));
    }
    return network().pipe(
      map((response) =>
        response.error !== null && isNetworkFailure(response.status)
          ? this.failure(OFFLINE_ERROR_WRITE, 'offline.online_only')
          : response
      )
    );
  }

  /** A read with no local copy (other table, HEAD, no session): friendly error offline. */
  private readWithoutCopy(network: () => Observable<RestResponse<unknown>>): Observable<RestResponse<unknown>> {
    if (this.connectivity.browserOffline()) {
      return of(this.failure(OFFLINE_ERROR_UNAVAILABLE, 'offline.not_available'));
    }
    return network().pipe(
      map((response) =>
        response.error !== null && response.status === 0
          ? this.failure(OFFLINE_ERROR_UNAVAILABLE, 'offline.not_available')
          : response
      )
    );
  }

  private remember(
    request: RestRequest,
    key: string,
    userId: string,
    epoch: number,
    response: RestResponse<unknown>
  ): void {
    const fetchedAt = this.now();
    const data = response.data;
    const entry: CachedQuery = {
      key,
      table: request.table,
      query: request.query,
      fetchedAt,
      rows: Array.isArray(data) ? data.length : data === null || data === undefined ? 0 : 1,
      bytes: estimateBytes(data),
      count: response.count,
      data
    };
    void this.enqueue(async () => {
      // Signed out, or someone else signed in, since the answer arrived.
      if (epoch !== this.epoch || this.userId() !== userId) {
        return;
      }
      const owner = await this.store.getMeta('owner');
      if (owner !== undefined && owner !== userId) {
        await this.store.clearForNewOwner();
      }
      if (owner !== userId) {
        await this.store.setMeta('owner', userId);
      }
      await this.store.putQuery(entry);
      this.lastFetchAt.update((value) => (value === null || fetchedAt > value ? fetchedAt : value));
      this.servedStale.set(false);
      this.revision.update((value) => value + 1);
    });
  }

  private fromCopy(request: RestRequest, key: string, userId: string): Observable<RestResponse<unknown>> {
    return from(this.readTableCopy(request, userId).then((answer) => answer ?? this.readCopy(key, userId))).pipe(
      map((entry) => {
        if (entry === null) {
          return this.failure(OFFLINE_ERROR_UNAVAILABLE, 'offline.not_available');
        }
        const stale = this.now() - entry.fetchedAt > OFFLINE_MAX_AGE_MS;
        if (stale) {
          this.servedStale.set(true);
        }
        return {
          data: entry.data,
          error: null,
          count: entry.count,
          status: 200,
          fromCache: { fetchedAt: entry.fetchedAt, stale }
        } satisfies RestResponse<unknown>;
      })
    );
  }

  /**
   * The answer of a read from the per-table copy kept by the pull (step 2), or
   * null when it cannot give one faithfully: the table is not synchronised yet
   * or not complete, the copy belongs to someone else, or the query is out of
   * what the local evaluator supports (see `local-query.ts`).
   */
  private async readTableCopy(request: RestRequest, userId: string): Promise<CachedQuery | null> {
    const query = parseLocalQuery(request);
    if (query === null) {
      return null;
    }
    await this.queue;
    try {
      if ((await this.store.getMeta('owner')) !== userId) {
        return null;
      }
      const state = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${request.table}`));
      if (!state.ready || state.primaryKey === null || state.lastPullAt === null) {
        return null;
      }
      this.budget.touch(request.table);
      const rows = (await this.store.listRows(request.table)).map((entry) => entry.row);
      const answer = evaluateLocalQuery(rows, query, state.primaryKey);
      if (answer === null) {
        return null;
      }
      return {
        key: '',
        table: request.table,
        query: request.query,
        fetchedAt: state.lastPullAt,
        rows: answer.data.length,
        bytes: 0,
        count: answer.count,
        data: answer.data
      };
    } catch {
      return null;
    }
  }

  private async readCopy(key: string, userId: string): Promise<CachedQuery | null> {
    await this.queue;
    try {
      if ((await this.store.getMeta('owner')) !== userId) {
        return null;
      }
      return (await this.store.getQuery(key)) ?? null;
    } catch {
      return null;
    }
  }

  private message(key: string): string {
    try {
      return this.injector.get(TranslateService).instant(key);
    } catch {
      return FALLBACK_MESSAGES[key] ?? key;
    }
  }

  private failure(code: string, messageKey: string): RestResponse<unknown> {
    const error: RestError = { code, message: this.message(messageKey), details: null, hint: null };
    return { data: null, error, count: null, status: 0 };
  }
}

function estimateBytes(data: unknown): number {
  try {
    // Two bytes per character: what a JS string costs, close to what IndexedDB stores.
    return (JSON.stringify(data) ?? '').length * 2;
  } catch {
    return 0;
  }
}
