import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, Injector, NgZone, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { AccountStateService } from './account-state.service';
import { ChatOfflineService } from './chat-offline.service';
import { ServerClock } from './server-clock.service';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import { OfflineStore } from './offline-store';
import { ModuleRegistryService } from '../modules/module-registry.service';
import { ConflictDetail, MODULE_RECORDS_TABLE, OutboxEntry, OutboxError, kindOf } from './outbox-model';
import { OutboxService } from './outbox.service';
import { PendingSignOutService } from './pending-signout.service';
import { SYNC_API_URL, SyncService } from './sync.service';
import { UploadQueueService } from './upload-queue.service';

/** Mutations per request (the server takes 50). */
export const PUSH_BATCH_SIZE = 20;

/** First wait after a failure; doubled each time, up to the cap. */
export const PUSH_BACKOFF_BASE_MS = 2_000;
export const PUSH_BACKOFF_CAP_MS = 5 * 60_000;

/** `navigator.locks` name: one tab sends at a time. */
const LOCK = 'offline-push';

/** What the server answers to one mutation (`POST /sync/v1/push`). */
export interface PushResult {
  id: string;
  status: 'applied' | 'merged' | 'duplicate' | 'conflict' | 'rejected' | 'gone';
  row?: Record<string, unknown>;
  /** A conflict: the server's values as the caller may see them now; null when the row is no longer visible. */
  server?: Record<string, unknown> | null;
  columns?: string[];
  /**
   * `merged` (and a `conflict` of a merging table): per conflicting column, what the
   * device wanted and what the server holds. `applied` / `unchanged` (merged only):
   * the columns written, and the ones the server already had at the wanted value.
   */
  conflicts?: Record<string, ConflictDetail>;
  applied?: string[];
  unchanged?: string[];
  error?: { code: string; message: string; details: string | null };
  /** `duplicate` only: what was answered when the mutation was first handled. */
  outcome?: Omit<PushResult, 'id' | 'outcome'>;
}

export interface PushResponse {
  results: PushResult[];
  /** The server's clock when it answered (ISO 8601). */
  server_time?: string;
}

/** Why sending is stopped until something changes. */
export type PushPause = 'session' | 'account' | null;

/**
 * Sends the outbox to `POST /sync/v1/push`, then pulls.
 *
 * It sends only when the server can be reached AND the session is confirmed
 * by it: never during a session restored from the local snapshot
 * (`offlineSession`), never while a sign-out is owed to the server, never
 * while the tab is hidden, never for another account than the signed-in one.
 * The oldest `pending` entries go first, in batches; the user and the
 * clear-count are captured BEFORE a request leaves, and what comes back is
 * dropped if the person changed meanwhile.
 *
 * A request that gets no answer (network, 5xx, 429) puts its entries back to
 * `pending`: the next try sends the SAME ids, which the server recognises
 * (`duplicate`), so nothing is applied twice. Retries back off exponentially
 * up to a cap. Each outcome: `applied` / `duplicate` take the server's row and
 * leave the queue; `conflict` waits for the user with the server's values;
 * `rejected` / `gone` keep the message and roll the optimistic change back.
 */
@Injectable({ providedIn: 'root' })
export class PushService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = inject(SYNC_API_URL);
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly auth = inject(AuthClient);
  private readonly connectivity = inject(ConnectivityService);
  private readonly pendingSignOut = inject(PendingSignOutService);
  private readonly outbox = inject(OutboxService);
  private readonly uploads = inject(UploadQueueService);
  private readonly chat = inject(ChatOfflineService);
  private readonly sync = inject(SyncService);
  private readonly zone = inject(NgZone);
  private readonly clock = inject(ServerClock);
  private readonly account = inject(AccountStateService);
  private readonly injector = inject(Injector);

  readonly running = signal(false);
  /** The server said the session or the account cannot send: nothing goes until it changes. */
  readonly paused = signal<PushPause>(null);

  /** A batch was refused whole: the entries are sent one at a time until the offender is found. */
  private isolating = false;
  private failures = 0;
  private lastUser = '';
  private timer: ReturnType<typeof setTimeout> | null = null;
  private current: Promise<void> | null = null;

  constructor() {
    // Something is waiting and the conditions changed (queued, back online, session confirmed...).
    effect(() => {
      const waiting = this.outbox.pending().length + this.uploads.pending().length + this.chat.waiting();
      this.connectivity.online();
      const who = String(this.auth.user()?.id ?? '');
      this.auth.offlineSession();
      this.auth.signOutPending();
      untracked(() => {
        // Another sign-in (or none): what paused the queue was about the previous session.
        if (who !== this.lastUser) {
          this.lastUser = who;
          this.paused.set(null);
        }
        if (waiting > 0) {
          this.kick();
        }
      });
    });

    // The server came back: the backoff of the outage is over, try at once.
    effect(() => {
      if (this.connectivity.online()) {
        untracked(() => {
          if (this.failures > 0 && this.timer !== null) {
            this.cancelTimer();
            this.failures = 0;
          }
          if (this.outbox.pending().length + this.uploads.pending().length + this.chat.waiting() > 0) {
            this.kick();
          }
        });
      }
    });

    const onVisible = () => {
      if (!document.hidden) {
        this.kick();
      }
    };
    document.addEventListener('visibilitychange', onVisible);
    inject(DestroyRef).onDestroy(() => {
      document.removeEventListener('visibilitychange', onVisible);
      this.cancelTimer();
    });
  }

  /** Whether a request may leave now. */
  canPush(): boolean {
    return (
      this.auth.user() !== null &&
      this.auth.isAuthenticated() &&
      !this.auth.offlineSession() &&
      !this.auth.signOutPending() &&
      !this.pendingSignOut.isPending() &&
      !this.account.suspended() &&
      !this.connectivity.browserOffline() &&
      !document.hidden
    );
  }

  /**
   * Sends if it may. While the server is believed unreachable, a try is made
   * only when the backoff timer fires (that try is the probe: its answer tells
   * the connectivity service the server is back).
   */
  kick(): void {
    // Paused by a refusal of the account or the session: nothing is retried until "send now" or another sign-in.
    if (!this.canPush() || this.current !== null || this.timer !== null || this.paused() !== null) {
      return;
    }
    if (this.connectivity.online() && this.failures === 0) {
      void this.run();
    } else {
      this.schedule();
    }
  }

  /** "Send now": forgets the backoff and tries at once. */
  sendNow(): Promise<void> {
    this.cancelTimer();
    this.failures = 0;
    this.paused.set(null);
    return this.canPush() ? this.run() : Promise.resolve();
  }

  /** One pass over the outbox (one tab at a time); resolves when it stops. */
  run(): Promise<void> {
    if (this.current !== null) {
      return this.current;
    }
    this.running.set(true);
    this.current = this.exclusive(() => this.loop()).finally(() => {
      this.current = null;
      this.running.set(false);
    });
    return this.current;
  }

  private exclusive(job: () => Promise<void>): Promise<void> {
    const locks = typeof navigator === 'undefined' ? undefined : navigator.locks;
    if (locks === undefined) {
      return job();
    }
    return locks.request(LOCK, { ifAvailable: true }, (lock) => (lock === null ? Promise.resolve() : job())) as Promise<void>;
  }

  private async loop(): Promise<void> {
    // The user and the clear-count before the first request leaves.
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return;
    }
    const { userId } = owner;
    // We hold the lock: whatever is `sending` belongs to a request nobody waits for.
    await this.store.resetSending(userId).catch(() => undefined);
    let sent = 0;
    this.isolating = false;

    // The files chosen without a network go first (resumable upload): a change that names one waits for it.
    // A network failure leaves them queued, and the changes that depend on them with them.
    const filesSent = await this.uploads.flush(owner, () => this.canPush()).catch(() => false);
    // The chat goes next, in the order it was written, with the ids the device chose (a repeat never posts twice).
    const chatSent = this.chat.quiet() ? { clear: true, handled: 0 } : await this.chat.flush(owner, () => this.canPush()).catch(() => ({ clear: false, handled: 0 }));

    for (let batches = 0; batches < 1000; batches++) {
      if (!this.canPush() || this.cache.captureOwner()?.userId !== userId) {
        break;
      }
      // A change older than the ledger retention is not taken: it waits for the person (see OutboxService.stale).
      const taken = await this.store.takeBatch(userId, this.isolating ? 1 : PUSH_BATCH_SIZE, this.cache.timestamp());
      if (taken.length === 0) {
        break;
      }
      // Records of modules: the definitions are fetched again first (a module changed while the device was away).
      const batch = await this.checkModules(owner, taken);
      await this.outbox.refresh();
      if (batch.length === 0) {
        continue;
      }

      let response: PushResponse;
      try {
        response = await firstValueFrom(
          this.http.post<PushResponse>(
            `${this.baseUrl}/push`,
            // Whose outbox this is: the server applies it for nobody else (the
            // cookie is shared by every tab, whoever signed in last).
            { user: userId, mutations: batch.map(toWire) },
            { withCredentials: true }
          )
        );
      } catch (error) {
        if (await this.failed(owner, batch, error)) {
          continue;
        }
        break;
      }

      this.clock.observe(response.server_time);
      await this.apply(owner, batch, response);
      sent += batch.length;
      this.failures = 0;
      this.paused.set(null);
    }

    await this.outbox.refresh();
    if (((!filesSent && this.uploads.pending().length > 0) || (!chatSent.clear && this.chat.waiting() > 0)) && this.canPush()) {
      this.failures++;
      this.schedule();
    }
    if (sent > 0 || chatSent.handled > 0) {
      // The server's own state, including what the others changed.
      await this.sync.syncAll();
    }
  }

  /**
   * Before a batch that holds a record of a module leaves: the manifest is read again (it also picks up a change
   * of role or of a module's fields for the screens), and a creation for a module the server no longer lists for
   * this account is refused here, with the reason, instead of being sent. An empty or failed manifest decides
   * nothing: the server is the judge of everything else (it answers a change of a record of a closed module `gone`).
   */
  private async checkModules(owner: { userId: string; epoch: number }, batch: OutboxEntry[]): Promise<OutboxEntry[]> {
    if (!batch.some((entry) => entry.table === MODULE_RECORDS_TABLE)) {
      return batch;
    }
    let slugs: Set<string> | null = null;
    try {
      const modules = await firstValueFrom(this.injector.get(ModuleRegistryService).reload());
      slugs = modules.length === 0 ? null : new Set(modules.filter((module) => module.isEnabled).map((module) => module.slug));
    } catch {
      slugs = null;
    }
    if (slugs === null) {
      return batch;
    }
    const kept: OutboxEntry[] = [];
    for (const entry of batch) {
      if (entry.table === MODULE_RECORDS_TABLE && kindOf(entry) === 'insert' && entry.scope !== undefined && !slugs.has(entry.scope)) {
        const error: OutboxError = { code: 'module_unavailable', message: this.outbox.message('outbox.reason.module_unavailable'), details: entry.scope };
        await this.cache.commit(owner, async () => {
          await this.store.settle(owner.userId, entry.id, { kind: 'rejected', error }, this.cache.timestamp());
        });
      } else {
        kept.push(entry);
      }
    }
    return kept;
  }

  private async apply(owner: { userId: string; epoch: number }, batch: OutboxEntry[], response: PushResponse): Promise<void> {
    const byId = new Map((response.results ?? []).map((result) => [result.id, result]));
    for (const entry of batch) {
      const result = byId.get(entry.id);
      if (result === undefined) {
        await this.store.release(owner.userId, [entry.id], null);
        continue;
      }
      const outcome = this.outcomeOf(result, entry);
      await this.cache.commit(owner, async () => {
        await this.store.settle(owner.userId, entry.id, outcome, this.cache.timestamp());
      });
    }
  }

  private outcomeOf(result: PushResult, entry: OutboxEntry) {
    const inner = result.status === 'duplicate' && result.outcome !== undefined ? result.outcome : result;
    switch (inner.status) {
      case 'applied':
        return { kind: 'applied' as const, row: inner.row ?? null };
      case 'merged':
        // Some columns went through; the others wait for the user, with both values.
        return {
          kind: 'merged' as const,
          row: inner.row ?? null,
          applied: stringList(inner.applied),
          unchanged: stringList(inner.unchanged),
          conflicts: plainConflicts(inner.conflicts)
        };
      case 'conflict':
        // A delete: the server's whole row, so that "keep the server's row" can put it back.
        return { kind: 'conflict' as const, server: inner.server ?? null, conflicts: inner.conflicts === undefined ? undefined : plainConflicts(inner.conflicts) };
      case 'gone':
        // A row that is not there (or not visible) is what a delete wanted.
        if (kindOf(entry) === 'delete') {
          return { kind: 'applied' as const, row: null };
        }
        return { kind: 'rejected' as const, error: { code: 'gone', message: this.outbox.message('outbox.gone'), details: null } };
      default:
        return { kind: 'rejected' as const, error: toOutboxError(inner.error) };
    }
  }

  /** The request got no usable answer. The entries go back to `pending`, unchanged, same ids. */
  /** True when the loop goes on at once (the batch was split), false when it stops. */
  private async failed(owner: { userId: string; epoch: number }, batch: OutboxEntry[], error: unknown): Promise<boolean> {
    const status = error instanceof HttpErrorResponse ? error.status : 0;
    const ids = batch.map((entry) => entry.id);

    // The account changed while the device was away: blocked or banned (the copy and the queue are erased, see
    // AccountStateService), signed out (the interceptor ended the session). Nothing is retried: no loop, no timer.
    const refusal = await this.account.onRefusal(error, { owner }).catch(() => null);
    if (refusal !== null && (refusal.reason === 'blocked' || refusal.reason === 'banned' || refusal.reason === 'signed_out')) {
      if (refusal.reason === 'signed_out') {
        // The queue stays, bound to its user: the same account signing in again sends it.
        await this.store.release(owner.userId, ids, { code: 'HTTP 401', message: 'signed out', details: null }).catch(() => undefined);
        this.paused.set('session');
      } else {
        this.paused.set('account');
      }
      return false;
    }

    // The server refused the whole batch (400 / 413 / 422). One entry is the cause, not all of them: they go back to
    // `pending` and are sent ONE AT A TIME (the same ids), so that the offender is refused alone, with its reason,
    // and the valid changes that were next to it (of any table) stay and are sent.
    if ([400, 413, 422].includes(status)) {
      if (batch.length > 1) {
        await this.store.release(owner.userId, ids, null).catch(() => undefined);
        this.isolating = true;
        return true;
      }
      const refusal = toOutboxError((error as HttpErrorResponse).error);
      await this.cache.commit(owner, async () => {
        await this.store.settle(owner.userId, batch[0].id, { kind: 'rejected', error: refusal }, this.cache.timestamp());
      });
      // The offender is found: the rest goes in batches again.
      this.isolating = false;
      return true;
    }

    // 409: the session is another account's. Not ours to send: the entries stay
    // for their owner, nothing is retried, the session is checked again (that
    // updates the signed-in user, which decides what happens next).
    if (status === 409) {
      await this.store.release(owner.userId, ids, null).catch(() => undefined);
      void this.auth.refreshSession().catch(() => undefined);
      // Slowly: the same answer would come again until the session is the right one.
      this.failures++;
      this.schedule();
      return false;
    }

    await this.store.release(owner.userId, ids, { code: `HTTP ${status}`, message: describe(error), details: null }).catch(() => undefined);

    if (status === 401) {
      this.paused.set('session');
    } else if (status === 403 || status === 419) {
      this.paused.set('account');
    }
    this.failures++;
    this.schedule(retryAfterMs(error));
    return false;
  }

  private schedule(minimum = 0): void {
    this.cancelTimer();
    const wait = Math.max(minimum, Math.min(PUSH_BACKOFF_CAP_MS, PUSH_BACKOFF_BASE_MS * 2 ** Math.max(0, this.failures - 1)));
    this.zone.runOutsideAngular(() => {
      this.timer = setTimeout(() => {
        this.timer = null;
        this.zone.run(() => {
          if (this.canPush() && this.outbox.pending().length + this.uploads.pending().length > 0) {
            void this.run();
          }
        });
      }, wait);
    });
  }

  private cancelTimer(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }
}

function toWire(entry: OutboxEntry) {
  switch (kindOf(entry)) {
    case 'insert':
      return entry.scope === undefined
        ? { id: entry.id, kind: 'insert', table: entry.table, key: entry.key, values: entry.changes }
        : { id: entry.id, kind: 'insert', table: entry.table, key: entry.key, values: entry.changes, scope: entry.scope };
    case 'delete':
      // No base: delete whatever the row became (the user chose "delete anyway").
      return Object.keys(entry.base).length === 0
        ? { id: entry.id, kind: 'delete', table: entry.table, key: entry.key }
        : { id: entry.id, kind: 'delete', table: entry.table, key: entry.key, base: entry.base };
    default:
      return { id: entry.id, table: entry.table, key: entry.key, changes: entry.changes, base: entry.base };
  }
}

function stringList(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
}

/** The detail of the conflicting columns as the server sent it, only well-formed entries. */
function plainConflicts(value: unknown): Record<string, ConflictDetail> {
  const detail: Record<string, ConflictDetail> = {};
  if (typeof value === 'object' && value !== null) {
    for (const [column, side] of Object.entries(value).slice(0, 30)) {
      const item = (typeof side === 'object' && side !== null ? side : {}) as Record<string, unknown>;
      detail[column] = { mine: item['mine'], server: item['server'], exposed: item['exposed'] === true };
    }
  }
  return detail;
}

function toOutboxError(error: unknown): OutboxError {
  const value = (typeof error === 'object' && error !== null ? error : {}) as Record<string, unknown>;
  return {
    code: typeof value['code'] === 'string' ? value['code'] : 'rejected',
    message: typeof value['message'] === 'string' ? value['message'] : 'Rejected by the server.',
    details: typeof value['details'] === 'string' ? value['details'] : null
  };
}

function describe(error: unknown): string {
  if (error instanceof HttpErrorResponse) {
    return isNetworkFailure(error.status) ? 'network' : `HTTP ${error.status}`;
  }
  return error instanceof Error ? error.message : 'error';
}

function retryAfterMs(error: unknown): number {
  // 429 (too many requests) and 503 (a maintenance of the platform): the server says when to come back.
  if (error instanceof HttpErrorResponse && (error.status === 429 || error.status === 503)) {
    const seconds = Number(error.headers.get('Retry-After'));
    return Number.isFinite(seconds) && seconds > 0 ? Math.min(seconds * 1000, PUSH_BACKOFF_CAP_MS) : 0;
  }
  return 0;
}
