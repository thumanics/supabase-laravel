import { Injectable, Injector, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Observable, from, of, switchMap } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RestError, RestRequest, RestResponse } from '../data-client/rest-types';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { OFFLINE_ERROR_WRITE, OfflineCache } from './offline-cache.service';
import { OfflineStore, SYNC_META_PREFIX } from './offline-store';
import { OutboxEntry } from './outbox-model';
import { parseSyncState } from './sync-state';

/**
 * The tables whose single-row updates are queued when the server cannot be
 * reached. MUST match `sync.push.tables` of the API: the server refuses the
 * others (the edit is then rolled back and shown as rejected).
 */
export const OUTBOX_TABLES: readonly string[] = ['categories'];

const COLUMN = /^[A-Za-z_][A-Za-z0-9_]{0,62}$/;
const KEY = /^[A-Za-z0-9_-]{1,64}$/;

/** What `target()` understood of a request: one existing row, the columns to change. */
export interface QueueTarget {
  table: string;
  /** The column the request filters on (`id` in `id=eq.5`): it must be the primary key. */
  column: string;
  key: string;
  changes: Record<string, unknown>;
}

const FALLBACK_MESSAGES: Record<string, string> = {
  'outbox.gone': 'This row no longer exists or you can no longer see it.',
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

  /** The entries of the signed-in user, in order of recording. */
  readonly entries = signal<OutboxEntry[]>([]);
  readonly pending = computed(() => this.entries().filter((entry) => entry.state === 'pending' || entry.state === 'sending'));
  readonly conflicts = computed(() => this.entries().filter((entry) => entry.state === 'conflict'));
  readonly rejected = computed(() => this.entries().filter((entry) => entry.state === 'rejected'));
  /** Changes not yet on the server (what a sign-out would lose). */
  readonly unsynced = computed(() => this.pending().length + this.conflicts().length);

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
    try {
      this.entries.set(userId === null ? [] : await this.store.listOutbox(userId));
    } catch {
      this.entries.set([]);
    }
  }

  /** Entries waiting for a row, for the marker of a grid. */
  forRow(table: string, key: string): OutboxEntry | undefined {
    return this.entries().find((entry) => entry.table === table && entry.key === key && entry.state !== 'rejected');
  }

  // ---------------------------------------------------------------------
  // The edit
  // ---------------------------------------------------------------------

  /**
   * The request as an update of one row of a push-enabled table, or null
   * (anything else: another method, another table, a filter that is not a
   * single key, a value that is not a plain one).
   */
  target(request: RestRequest): QueueTarget | null {
    if (request.method !== 'PATCH' || !OUTBOX_TABLES.includes(request.table)) {
      return null;
    }
    const body = request.body;
    if (typeof body !== 'object' || body === null || Array.isArray(body)) {
      return null;
    }
    const changes: Record<string, unknown> = {};
    for (const [column, value] of Object.entries(body)) {
      if (!COLUMN.test(column) || (typeof value === 'object' && value !== null) || typeof value === 'undefined') {
        return null;
      }
      changes[column] = value;
    }
    if (Object.keys(changes).length === 0) {
      return null;
    }

    let filter: { column: string; key: string } | null = null;
    for (const part of request.query.split('&')) {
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
    return filter === null ? null : { table: request.table, column: filter.column, key: filter.key, changes };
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
      if (!state.ready || state.primaryKey === null || state.primaryKey !== target.column) {
        return 'direct';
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

  private async queue(
    owner: { userId: string; epoch: number },
    request: RestRequest,
    target: QueueTarget
  ): Promise<RestResponse<unknown>> {
    const holder: { staged: Awaited<ReturnType<OfflineStore['stageUpdate']>> } = { staged: { kind: 'missing' } };
    const kept = await this.cache
      .commit(owner, async () => {
        holder.staged = await this.store.stageUpdate({
          userId: owner.userId,
          table: target.table,
          key: target.key,
          changes: target.changes,
          newId: crypto.randomUUID(),
          now: this.cache.timestamp()
        });
      })
      .catch(() => false);
    await this.refresh();

    const staged = holder.staged;
    if (!kept || staged.kind === 'missing') {
      return this.failure();
    }
    const wantsRow = /(^|[,\s])return=representation\b/.test(
      Object.entries(request.headers).find(([name]) => name.toLowerCase() === 'prefer')?.[1] ?? ''
    );
    return {
      data: wantsRow ? [staged.row] : null,
      error: null,
      count: null,
      status: wantsRow ? 200 : 204,
      queued: staged.kind === 'queued'
    };
  }

  private failure(): RestResponse<unknown> {
    const error: RestError = { code: OFFLINE_ERROR_WRITE, message: this.cache.offlineMessage('write'), details: null, hint: null };
    return { data: null, error, count: null, status: 0 };
  }

  // ---------------------------------------------------------------------
  // What the user does with an entry
  // ---------------------------------------------------------------------

  /** "Keep mine": goes again, with the server's value as its base, under a new id. */
  keepMine(id: string): Promise<boolean> {
    return this.act((userId) => this.store.keepMine(userId, id, crypto.randomUUID()));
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
      await this.refresh();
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
