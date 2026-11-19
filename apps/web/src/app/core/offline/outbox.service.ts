import { Injectable, Injector, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Observable, from, of, switchMap } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RestError, RestRequest, RestResponse } from '../data-client/rest-types';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { OFFLINE_ERROR_WRITE, OfflineCache } from './offline-cache.service';
import { OfflineStore, SYNC_META_PREFIX } from './offline-store';
import { StorageBudgetService } from './storage-budget.service';
import {
  Choice,
  HistoryItem,
  OUTBOX_DELETE_TABLES,
  OUTBOX_INSERT_TABLES,
  OUTBOX_MAX_BYTES,
  OUTBOX_MAX_ENTRIES,
  OutboxEntry,
  OutboxKind,
  isMerged,
  isStaleEntry,
  kindOf
} from './outbox-model';
import { isTransientRejection } from './rejection-messages';
import { parseSyncState } from './sync-state';
import { UploadQueueService } from './upload-queue.service';

/**
 * The tables whose single-row updates are queued when the server cannot be
 * reached. MUST match `sync.push.tables` of the API: the server refuses the
 * others (the edit is then rolled back and shown as rejected).
 */
export const OUTBOX_TABLES: readonly string[] = ['categories'];

/** The error code of a creation that found no reserved id left (offline, pool empty). */
export const OFFLINE_ERROR_POOL_EMPTY = 'offline_pool_empty';

/** The queue is at its cap (count or bytes): reconnect to send what waits before queuing more. */
export const OFFLINE_ERROR_OUTBOX_FULL = 'offline_outbox_full';

/** The browser has no room left for another offline write. */
export const OFFLINE_ERROR_STORAGE_FULL = 'offline_storage_full';

const COLUMN = /^[A-Za-z_][A-Za-z0-9_]{0,62}$/;
const KEY = /^[A-Za-z0-9_-]{1,64}$/;

/**
 * What `target()` understood of a request: the update of one existing row
 * (`changes`), the creation of one row (`changes` are its values, no key yet)
 * or the deletion of one row.
 */
export interface QueueTarget {
  kind: OutboxKind;
  table: string;
  /** The column the request filters on (`id` in `id=eq.5`): it must be the primary key. Empty for a creation. */
  column: string;
  /** Empty for a creation: the key comes from the pool of reserved ids (or is made on the device). */
  key: string;
  changes: Record<string, unknown>;
}

const FALLBACK_MESSAGES: Record<string, string> = {
  'outbox.gone': 'This row no longer exists or you can no longer see it.',
  'outbox.pool_empty': 'No identifiers left to create rows offline: reconnect to get some.',
  'outbox.dependency': 'This change depends on a creation that was not accepted.',
  'outbox.too_many': 'Too many changes are waiting: reconnect so that they can be sent.',
  'outbox.storage_full': 'The storage of this device is full: reconnect so that your changes can be sent.',
  'outbox.confirm_signout': '{{count}} unsynchronised change(s) will be lost. Sign out anyway?'
};

/**
 * The outbox of the updates made without a network (step 3): the queue itself
 * and what the user does with its entries. Sending is `PushService`.
 *
 * `DataClient` hands it a PATCH of ONE existing row of a push-enabled table
 * (`id=eq.<key>`). Offline, or when the request fails on the network, or when
 * the row already waits in the queue (order matters), the edit is applied to
 * the local copy and queued, and the caller gets a success-shaped answer
 * flagged `queued`. Everything else that writes still fails fast.
 *
 * Everything is bound to the signed-in user, captured BEFORE anything is
 * sent (`OfflineCache.captureOwner`): an entry is never read, sent or shown
 * under another account.
 */
@Injectable({ providedIn: 'root' })
export class OutboxService {
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly connectivity = inject(ConnectivityService);
  private readonly auth = inject(AuthClient);
  private readonly injector = inject(Injector);
  private readonly budget = inject(StorageBudgetService);
  private readonly uploads = inject(UploadQueueService);

  /** The entries of the signed-in user, in order of recording. */
  readonly entries = signal<OutboxEntry[]>([]);
  /** Moves with every reload: the age of the entries is judged again then. */
  private readonly reloaded = signal(0);
  /**
   * Waiting changes older than the ledger retention (`OUTBOX_STALE_DAYS`): never sent on their own, because the
   * server could no longer recognise them if their first answer was lost. The person sends them or drops them.
   */
  readonly stale = computed(() => {
    this.reloaded();
    const now = this.cache.timestamp();
    return this.entries().filter((entry) => isStaleEntry(entry, now));
  });
  /** Waiting for the network: `pending` or `sending`, and not too old to be sent. */
  readonly pending = computed(() => {
    const stale = new Set(this.stale().map((entry) => entry.id));
    return this.entries().filter((entry) => (entry.state === 'pending' || entry.state === 'sending') && !stale.has(entry.id));
  });
  /** The pending entries by what they do: edits, creations, deletions. */
  readonly pendingEdits = computed(() => this.pending().filter((entry) => kindOf(entry) === 'update'));
  readonly pendingCreations = computed(() => this.pending().filter((entry) => kindOf(entry) === 'insert'));
  readonly pendingDeletions = computed(() => this.pending().filter((entry) => kindOf(entry) === 'delete'));
  readonly conflicts = computed(() => this.entries().filter((entry) => entry.state === 'conflict'));
  /** Conflicts where the server already applied some columns of the same edit (step 5). */
  readonly merged = computed(() => this.conflicts().filter((entry) => isMerged(entry)));
  /** Conflicts where nothing of the edit went through. */
  readonly wholeConflicts = computed(() => this.conflicts().filter((entry) => !isMerged(entry)));
  /** Entries that failed for a reason that may not last (a busy server): they can be tried again. */
  readonly retryable = computed(() => this.entries().filter((entry) => isTransientRejection(entry)));
  /** The last changes the server applied for this user, newest first (capped by the store). */
  readonly history = signal<HistoryItem[]>([]);
  /** Something waits for the person: a conflict to resolve or a change that was refused. */
  readonly attention = computed(() => this.conflicts().length + this.rejected().length);
  readonly rejected = computed(() => this.entries().filter((entry) => entry.state === 'rejected'));
  /** Changes not yet on the server (what a sign-out would lose). */
  readonly unsynced = computed(() => this.pending().length + this.stale().length + this.conflicts().length + this.loneUploads());

  /** Files waiting for the network that no change refers to (yet): a sign-out would lose them too. */
  private readonly loneUploads = computed(() => {
    const named = new Set(this.entries().flatMap((entry) => entry.dependsOn ?? []));
    return this.uploads.pending().filter((upload) => !named.has(upload.id)).length;
  });

  constructor() {
    // Follows the session and the copy (a queued edit, a settled one, a clear).
    effect(() => {
      this.auth.user();
      this.cache.revision();
      untracked(() => void this.refresh());
    });
  }

  /** Reloads the entries of the signed-in user from the store. */
  async refresh(): Promise<void> {
    const userId = this.cache.currentUserId();
    // Both reads at once: a refresh is on the path of every send.
    const [entries, history] = await Promise.all([
      userId === null ? [] : this.store.listOutbox(userId).catch(() => []),
      userId === null ? [] : this.store.listHistory(userId).catch(() => [])
    ]);
    this.entries.set(entries);
    this.history.set(history);
    this.reloaded.update((value) => value + 1);
  }

  /** Entries waiting for a row, for the marker of a grid. */
  forRow(table: string, key: string): OutboxEntry | undefined {
    return this.entries().find((entry) => entry.table === table && entry.key === key && entry.state !== 'rejected');
  }

  // ---------------------------------------------------------------------
  // The edit
  // ---------------------------------------------------------------------

  /**
   * The request as a change a push-enabled table accepts offline, or null
   * (anything else: another method or table, a filter that is not a single
   * key, a value that is not a plain one, an upsert).
   *
   *  - PATCH one row (`id=eq.<key>`): an update;
   *  - POST one object: a creation (a body that names the key itself is not
   *    queued: the key of a created row is the one reserved for it);
   *  - DELETE one row (`id=eq.<key>`): a deletion.
   */
  target(request: RestRequest): QueueTarget | null {
    if (request.method === 'PATCH' && OUTBOX_TABLES.includes(request.table)) {
      const changes = plainValues(request.body);
      const filter = changes === null ? null : keyFilter(request.query);
      return changes === null || filter === null ? null : { kind: 'update', table: request.table, column: filter.column, key: filter.key, changes };
    }
    if (request.method === 'POST' && Object.hasOwn(OUTBOX_INSERT_TABLES, request.table)) {
      const values = plainValues(request.body);
      const prefer = Object.entries(request.headers).find(([name]) => name.toLowerCase() === 'prefer')?.[1] ?? '';
      if (values === null || /resolution=/.test(prefer) || !onlySelect(request.query)) {
        return null;
      }
      return { kind: 'insert', table: request.table, column: '', key: '', changes: values };
    }
    if (request.method === 'DELETE' && OUTBOX_DELETE_TABLES.includes(request.table)) {
      const filter = keyFilter(request.query);
      return filter === null ? null : { kind: 'delete', table: request.table, column: filter.column, key: filter.key, changes: {} };
    }
    return null;
  }

  /** Runs the update: straight to the network when it can be, through the queue otherwise. */
  execute(
    request: RestRequest,
    target: QueueTarget,
    network: () => Observable<RestResponse<unknown>>
  ): Observable<RestResponse<unknown>> {
    // The user and the clear-count BEFORE anything is sent or stored.
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return this.cache.execute(request, network);
    }
    return from(this.mode(owner.userId, target)).pipe(
      switchMap((mode) => {
        if (mode === 'direct') {
          return this.cache.execute(request, network);
        }
        if (mode === 'queue') {
          return from(this.queue(owner, request, target));
        }
        return network().pipe(
          switchMap((response) =>
            response.error !== null && isNetworkFailure(response.status)
              ? from(this.queue(owner, request, target))
              : of(response)
          )
        );
      })
    );
  }

  private async mode(userId: string, target: QueueTarget): Promise<'direct' | 'queue' | 'try'> {
    try {
      // A table that is not completely copied has no base to compare with.
      const state = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${target.table}`));
      if (!state.ready || state.primaryKey === null || (target.kind !== 'insert' && state.primaryKey !== target.column)) {
        return 'direct';
      }
      if (target.kind === 'insert') {
        // A body that names the key is a key the server did not reserve: not ours to queue.
        if (state.primaryKey in target.changes) {
          return 'direct';
        }
        return this.connectivity.offline() ? 'queue' : 'try';
      }
      if (this.connectivity.offline()) {
        return 'queue';
      }
      // Online, but the row already waits: this edit goes behind it.
      return (await this.store.hasLiveEntry(userId, target.table, target.key)) ? 'queue' : 'try';
    } catch {
      return 'direct';
    }
  }

  /**
   * Step 7: queues a change of a table the application serves itself (the records of a runtime module), which
   * does not come as a Data API request. The same cap, the same coalescing, the same reserved ids and the same
   * answers as `execute` when it queues: the row is applied to the local copy and the change waits for the push.
   * `extra.local` holds the columns of the new local row that are not values to send, `extra.scope` the module.
   *
   * Offline (or when the server cannot be reached) only: the caller sends the change itself while online and
   * falls back on this when the network fails.
   */
  async submit(target: QueueTarget, extra?: { local?: Record<string, unknown>; scope?: string }): Promise<RestResponse<unknown>> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return this.failure();
    }
    // Behind a change of the same row that is still waiting: order matters.
    const request: RestRequest = { method: 'PATCH', table: target.table, query: '', headers: { Prefer: 'return=representation' } };
    return this.queue(owner, request, target, extra);
  }

  /**
   * The ids of the queued files (`UploadQueueService`) a set of values names, written `<bucket>/<path>` (a value, or
   * the items of a list). A change that names one must go through the queue even online, and waits for it.
   */
  async dependenciesOf(userId: string, values: Record<string, unknown>): Promise<string[]> {
    const texts: string[] = [];
    for (const value of Object.values(values)) {
      for (const item of Array.isArray(value) ? value : [value]) {
        if (typeof item === 'string' && item.includes('/')) {
          texts.push(item);
        }
      }
    }
    if (texts.length === 0) {
      return [];
    }
    return this.store.uploadIdsFor(userId, texts).catch(() => []);
  }

  /** Whether the copy of a table is complete enough to queue changes against it (it has a base to compare with). */
  async canQueue(table: string): Promise<boolean> {
    try {
      const state = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${table}`));
      return state.ready && state.primaryKey !== null;
    } catch {
      return false;
    }
  }

  private async queue(
    owner: { userId: string; epoch: number },
    request: RestRequest,
    target: QueueTarget,
    extra?: { local?: Record<string, unknown>; scope?: string }
  ): Promise<RestResponse<unknown>> {
    // The queue has a cap, and the browser may have no room left: refused clearly, never an unbounded queue.
    const refusal = await this.refusalToQueue(owner.userId, target);
    if (refusal !== null) {
      return refusal;
    }
    const holder: {
      update: Awaited<ReturnType<OfflineStore['stageUpdate']>>;
      insert: Awaited<ReturnType<OfflineStore['stageInsert']>>;
      remove: Awaited<ReturnType<OfflineStore['stageDelete']>>;
    } = { update: { kind: 'missing' }, insert: { kind: 'empty' }, remove: { kind: 'missing' } };
    const primaryKey = parseSyncState(await this.store.getMeta(`${SYNC_META_PREFIX}${target.table}`).catch(() => undefined)).primaryKey;

    // The files this change names that are still on the device: it is not sent before they were uploaded.
    const dependsOn = target.kind === 'delete' ? [] : await this.dependenciesOf(owner.userId, target.changes);

    const kept = await this.cache
      .commit(owner, async () => {
        const common = { userId: owner.userId, table: target.table, newId: crypto.randomUUID(), now: this.cache.timestamp() };
        if (target.kind === 'insert' && primaryKey !== null) {
          holder.insert = await this.store.stageInsert({
            ...common,
            primaryKey,
            keyKind: OUTBOX_INSERT_TABLES[target.table],
            uuid: crypto.randomUUID(),
            values: target.changes,
            local: extra?.local,
            scope: extra?.scope,
            dependsOn
          });
        } else if (target.kind === 'delete') {
          holder.remove = await this.store.stageDelete({ ...common, key: target.key });
        } else if (target.kind === 'update') {
          holder.update = await this.store.stageUpdate({ ...common, key: target.key, changes: target.changes, dependsOn });
        }
      })
      .catch(() => false);
    await this.refresh();
    if (!kept) {
      // A write the browser refused for lack of room is not "offline": say so.
      return this.budget.quotaHit() ? this.failure(OFFLINE_ERROR_STORAGE_FULL, this.message('outbox.storage_full')) : this.failure();
    }

    const wantsRow = /(^|[,\s])return=representation\b/.test(
      Object.entries(request.headers).find(([name]) => name.toLowerCase() === 'prefer')?.[1] ?? ''
    );
    if (target.kind === 'insert') {
      const staged = holder.insert;
      if (staged.kind === 'empty') {
        // Never a locally invented id: the create fails, and says why.
        return this.failure(OFFLINE_ERROR_POOL_EMPTY, this.message('outbox.pool_empty'));
      }
      return { data: wantsRow ? [staged.row] : null, error: null, count: null, status: 201, queued: true };
    }
    if (target.kind === 'delete') {
      const removed = holder.remove;
      if (removed.kind === 'missing') {
        return this.failure();
      }
      return { data: wantsRow ? [removed.row] : null, error: null, count: null, status: wantsRow ? 200 : 204, queued: true };
    }
    const staged = holder.update;
    if (staged.kind === 'missing') {
      return this.failure();
    }
    return {
      data: wantsRow ? [staged.row] : null,
      error: null,
      count: null,
      status: wantsRow ? 200 : 204,
      queued: staged.kind === 'queued'
    };
  }

  /**
   * Whether a new change may join the queue: not when the browser is nearly full (95 %), not when
   * the queue holds `OUTBOX_MAX_ENTRIES` changes or `OUTBOX_MAX_BYTES` (an edit of a row that already has a
   * waiting change joins it, so it does not add an entry, but it is refused all the same once the bytes are gone).
   */
  private async refusalToQueue(userId: string, target: QueueTarget): Promise<RestResponse<unknown> | null> {
    if (this.budget.full()) {
      return this.failure(OFFLINE_ERROR_STORAGE_FULL, this.message('outbox.storage_full'));
    }
    try {
      const stats = await this.store.outboxStats(userId);
      const joins = target.kind === 'update' && (await this.store.hasLiveEntry(userId, target.table, target.key));
      if (stats.bytes >= OUTBOX_MAX_BYTES || (stats.count >= OUTBOX_MAX_ENTRIES && !joins)) {
        return this.failure(OFFLINE_ERROR_OUTBOX_FULL, this.message('outbox.too_many'));
      }
    } catch {
      // Unreadable store: the write fails below like any other.
    }
    return null;
  }

  private failure(code: string = OFFLINE_ERROR_WRITE, message: string = this.cache.offlineMessage('write')): RestResponse<unknown> {
    const error: RestError = { code, message, details: null, hint: null };
    return { data: null, error, count: null, status: 0 };
  }

  // ---------------------------------------------------------------------
  // What the user does with an entry
  // ---------------------------------------------------------------------

  /** "Keep mine": goes again, with the server's value as its base, under a new id. */
  keepMine(id: string): Promise<boolean> {
    return this.act((userId) => this.store.keepMine(userId, id, crypto.randomUUID()));
  }

  /**
   * Resolves the conflicting columns one by one (step 5): what is kept goes as ONE
   * new mutation whose base is the server's value that was shown.
   */
  resolve(id: string, choices: Record<string, Choice>): Promise<boolean> {
    return this.act((userId) => this.store.resolve(userId, id, crypto.randomUUID(), choices));
  }

  /** Puts a refused change (a lock, a timeout) back in the queue under a new id. */
  retry(id: string): Promise<boolean> {
    return this.act((userId) => this.store.retry(userId, id, crypto.randomUUID()));
  }

  /** "Send anyway": a change older than the ledger retention that the person accepts to send. */
  sendStale(id: string): Promise<boolean> {
    return this.act((userId) => this.store.allowStale(userId, id));
  }

  /** "Take the server's": the entry is dropped, the copy shows the server's values. */
  takeTheirs(id: string): Promise<boolean> {
    return this.act((userId) => this.store.takeTheirs(userId, id));
  }

  /** Drops an entry (a rejected one is only a message). */
  discard(id: string): Promise<boolean> {
    return this.act((userId) => this.store.discard(userId, id));
  }

  /** Drops everything the signed-in user has queued (the "clear" button, a confirmed sign-out). */
  async discardAll(): Promise<void> {
    const userId = this.cache.currentUserId();
    if (userId !== null) {
      await this.store.clearOutbox(userId).catch(() => undefined);
      await Promise.all([this.refresh(), this.uploads.refresh()]);
    }
  }

  private async act(job: (userId: string) => Promise<boolean>): Promise<boolean> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return false;
    }
    let done = false;
    const kept = await this.cache.commit(owner, async () => {
      done = await job(owner.userId);
    });
    await this.refresh();
    return kept && done;
  }

  /**
   * Before a sign-out the person asked for: with changes that are not on the
   * server yet it asks "N modifications non synchronisées seront perdues",
   * then discards them. False: the person changed their mind, stay signed in.
   * (A session that ends by itself — a 401, an idle lock — keeps the queue.)
   */
  async confirmSignOut(): Promise<boolean> {
    await this.refresh();
    const count = this.unsynced();
    if (count === 0) {
      await this.discardAll();
      return true;
    }
    if (!window.confirm(this.message('outbox.confirm_signout', { count }))) {
      return false;
    }
    await this.discardAll();
    return true;
  }

  message(key: string, params?: Record<string, unknown>): string {
    try {
      return this.injector.get(TranslateService).instant(key, params);
    } catch {
      return (FALLBACK_MESSAGES[key] ?? key).replace(/\{\{(\w+)\}\}/g, (_, name: string) => String(params?.[name] ?? ''));
    }
  }
}

function safeDecode(text: string): string | null {
  try {
    return decodeURIComponent(text.replace(/\+/g, ' '));
  } catch {
    return null;
  }
}

/** The plain column => value pairs of a request body, null when it is anything else (or empty). */
function plainValues(body: unknown): Record<string, unknown> | null {
  if (typeof body !== 'object' || body === null || Array.isArray(body)) {
    return null;
  }
  const values: Record<string, unknown> = {};
  for (const [column, value] of Object.entries(body)) {
    if (!COLUMN.test(column) || (typeof value === 'object' && value !== null) || typeof value === 'undefined') {
      return null;
    }
    values[column] = value;
  }
  return Object.keys(values).length === 0 ? null : values;
}

/** Whether the query string holds nothing but `select` (and is readable). */
function onlySelect(query: string): boolean {
  for (const part of query.split('&')) {
    if (part === '') {
      continue;
    }
    const name = safeDecode(part.split('=')[0]);
    if (name !== 'select') {
      return false;
    }
  }
  return true;
}

/** The single `column=eq.key` of a query string (`select` aside), null when it holds anything else. */
function keyFilter(query: string): { column: string; key: string } | null {
  let filter: { column: string; key: string } | null = null;
  for (const part of query.split('&')) {
    if (part === '') {
      continue;
    }
    const separator = part.indexOf('=');
    if (separator < 0) {
      return null;
    }
    const name = safeDecode(part.slice(0, separator));
    const value = safeDecode(part.slice(separator + 1));
    if (name === null || value === null) {
      return null;
    }
    if (name === 'select') {
      continue;
    }
    const match = /^eq\.(.+)$/.exec(value);
    if (filter !== null || !COLUMN.test(name) || match === null || !KEY.test(match[1])) {
      return null;
    }
    filter = { column: name, key: match[1] };
  }
  return filter;
}
