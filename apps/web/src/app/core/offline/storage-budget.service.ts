import { Injectable, Injector, computed, inject, signal } from '@angular/core';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateService } from '@ngx-translate/core';
import { OfflineStore, StorageMeasure } from './offline-store';
import { ServerClock } from './server-clock.service';
import { parseSyncState } from './sync-state';

/**
 * Room the local copy may take: the per-table copy, the per-query caches and the
 * history (the outbox and the reserved ids are NOT counted: they are never given
 * up, the outbox has its own cap). Config constants, not per user.
 */
export const STORAGE_BUDGET_BYTES = 40 * 1024 * 1024;

/** One table's share of it: a table above this is the first to be given up. */
export const TABLE_BUDGET_BYTES = 20 * 1024 * 1024;

/** Of the browser's own quota (`navigator.storage.estimate()`): a warning at 80 %, new offline writes refused at 95 %. */
export const QUOTA_WARN_RATIO = 0.8;
export const QUOTA_FULL_RATIO = 0.95;

/** After the copy is trimmed it must be under this share of the budget (no trimming again at once). */
const TARGET_RATIO = 0.8;

/** Days the recent-history list is kept (besides its count cap per user, `HISTORY_CAP`). */
export const HISTORY_MAX_AGE_DAYS = 30;
export const HISTORY_MAX_AGE_MS = HISTORY_MAX_AGE_DAYS * 24 * 60 * 60 * 1000;

/** Queued changes of OTHER users are forgotten after this long (their owner never came back). */
export const FOREIGN_OUTBOX_MAX_AGE_MS = 90 * 24 * 60 * 60 * 1000;

/** A table given up is not copied again before this long. */
export const EVICT_COOLDOWN_MS = 60 * 60 * 1000;

/** How often a measure may be taken after a pull. */
const MEASURE_EVERY_MS = 30_000;

/** What the storage block of the sync centre shows. */
export interface StorageReport {
  /** What the app's copy takes (estimate), what the budget allows. */
  used: number;
  budget: number;
  /** The browser's own figures, when it gives them. */
  usage: number | null;
  quota: number | null;
  /** Per table, bytes. */
  byTable: Record<string, number>;
  outbox: number;
  pool: number;
  /** Files waiting to be uploaded (own cap, never given up) and files kept offline (own cap, least recently used first). */
  uploads: number;
  files: number;
  /** The chat kept on the device: channels, recent messages and what waits to be sent. */
  chat: number;
}

/** What was given up to make room, in the order it is given up. */
export interface Degradation {
  /** `caches` (per-query copies and cached HTTP answers) then `history`, then `table`: the least recently used copy. */
  step: 'caches' | 'history' | 'table';
  table: string | null;
  at: number;
}

/** Whether an error is the browser saying it has no room left. */
export function isQuotaError(error: unknown): boolean {
  const e = error as { name?: string; code?: number; message?: string } | null;
  return (
    e?.name === 'QuotaExceededError' ||
    e?.code === 22 ||
    e?.code === 1014 ||
    (typeof e?.message === 'string' && /quota/i.test(e.message))
  );
}

/**
 * The room the local copy takes, and what is given up when there is not enough
 * (step 6).
 *
 * Order, always the same, stopping as soon as the copy is under 80 % of the budget
 * and the browser under 80 % of its quota:
 *  1. the per-query caches and the cached HTTP answers (the copy of step 1, rebuilt on use);
 *  2. the recent-history list;
 *  3. whole table copies, the least recently used first (a table above its own budget
 *     first), KEEPING the rows a queued change stands for. A table given up is copied
 *     again by the next pull, but not before `EVICT_COOLDOWN_MS`.
 * NEVER given up: the outbox, the flag of a sign-out the server has not heard of
 * (`localStorage`, outside this store), the reserved ids, the session snapshot.
 *
 * It runs after every pull (at most every 30 s) and at once when a write fails with
 * `QuotaExceededError`. The person is told what was given up. `persist()` is asked
 * for once the copy exists, so that the browser does not purge the origin by itself
 * (never guaranteed: Safari and mobile browsers decide on their own).
 */
@Injectable({ providedIn: 'root' })
export class StorageBudgetService {
  private readonly store = inject(OfflineStore);
  private readonly clock = inject(ServerClock);
  private readonly injector = inject(Injector);

  readonly report = signal<StorageReport | null>(null);
  /** `true`/`false` once known; null when the browser cannot say. */
  readonly persisted = signal<boolean | null>(null);
  readonly persistSupported = signal(typeof navigator !== 'undefined' && typeof navigator.storage?.persist === 'function');
  /** What was last given up to make room (the sync centre says so until the person has seen it). */
  readonly degraded = signal<Degradation | null>(null);
  /** A write failed for lack of room since the last trim. */
  readonly quotaHit = signal(false);
  /** New offline writes are refused: the browser is at 95 % of its quota, or the copy cannot be trimmed under the budget. */
  readonly full = signal(false);
  /** 80 % of the browser's quota or of the budget. */
  readonly warning = computed(() => {
    const report = this.report();
    if (report === null) {
      return false;
    }
    const ratio = report.quota !== null && report.usage !== null && report.quota > 0 ? report.usage / report.quota : 0;
    return ratio >= QUOTA_WARN_RATIO || report.used >= STORAGE_BUDGET_BYTES * QUOTA_WARN_RATIO;
  });

  private readonly touched = new Map<string, number>();
  private lastMeasureAt = -Infinity;
  private working: Promise<void> | null = null;
  private persistAsked = false;

  /** A table's copy answered a read: the "recently used" of the order above. */
  touch(table: string): void {
    this.touched.set(table, this.clock.now());
  }

  lastUsed(table: string): number | null {
    return this.touched.get(table) ?? null;
  }

  /** The browser's figures, the app's own measure, the persistence flag. */
  async refresh(): Promise<StorageReport | null> {
    let usage: number | null = null;
    let quota: number | null = null;
    try {
      const estimate = await navigator.storage?.estimate?.();
      if (estimate && typeof estimate.usage === 'number' && typeof estimate.quota === 'number') {
        usage = estimate.usage;
        quota = estimate.quota;
      }
    } catch {
      // No estimate: only the app's own figures.
    }
    try {
      if (this.persistSupported()) {
        this.persisted.set(await navigator.storage.persisted());
      }
    } catch {
      this.persisted.set(null);
    }
    try {
      const measure = await this.store.measure();
      const report = this.toReport(measure, usage, quota);
      this.report.set(report);
      this.lastMeasureAt = performance.now();
      this.full.set(this.isFull(report));
      return report;
    } catch {
      return null;
    }
  }

  /** "Ask for persistent storage": the person pressed the button, or the app asks once at start. */
  async persist(): Promise<boolean | null> {
    if (!this.persistSupported()) {
      return null;
    }
    try {
      const granted = await navigator.storage.persist();
      this.persisted.set(granted);
      return granted;
    } catch {
      return null;
    }
  }

  /** After a pull: measure (throttled), ask for persistence once, trim when over. */
  async afterSync(): Promise<void> {
    if (!this.persistAsked && this.persistSupported()) {
      this.persistAsked = true;
      await this.persist();
    }
    if (performance.now() - this.lastMeasureAt < MEASURE_EVERY_MS) {
      return;
    }
    await this.maintain();
  }

  /** A write failed with `QuotaExceededError`: give up what can be given up, now. */
  onQuotaExceeded(): Promise<void> {
    this.quotaHit.set(true);
    return this.maintain(true);
  }

  /** Measure, prune old history, trim in the defined order while over budget. Never two at once. */
  maintain(force = false): Promise<void> {
    this.working ??= this.run(force).finally(() => {
      this.working = null;
    });
    return this.working;
  }

  private async run(force: boolean): Promise<void> {
    try {
      await this.store.pruneHistory(this.clock.now() - HISTORY_MAX_AGE_MS);
    } catch {
      // Nothing to prune with.
    }
    let report = await this.refresh();
    let acted = false;
    const needed = (): boolean => report !== null && (this.isOver(report) || (force && !acted));
    for (const step of ['caches', 'history', 'table'] as const) {
      for (let guard = 0; guard < 50 && needed(); guard++) {
        const done = await this.giveUp(step, report as StorageReport);
        if (!done) {
          break;
        }
        acted = true;
        report = await this.refresh();
      }
    }
    if (acted) {
      this.quotaHit.set(false);
      this.tell();
    }
  }

  /** One step of the order; false when there is nothing left of that kind to give up. */
  private async giveUp(step: Degradation['step'], report: StorageReport): Promise<boolean> {
    const at = this.clock.now();
    if (step === 'caches') {
      const before = (await this.store.measure()).queries + (await this.store.measure()).responses;
      if (before === 0) {
        return false;
      }
      await this.store.dropQueryCaches();
      this.degraded.set({ step, table: null, at });
      return true;
    }
    if (step === 'history') {
      if ((await this.store.measure()).history === 0) {
        return false;
      }
      await this.store.clearHistory();
      this.degraded.set({ step, table: null, at });
      return true;
    }
    // The least recently used first; a table that has nothing to free (every row stands for a waiting change) is passed over.
    for (const table of await this.leastRecentlyUsed(report)) {
      if ((await this.store.evictTable(table, JSON.stringify({ ...parseSyncState(undefined), evictedAt: at }), at)) > 0) {
        this.degraded.set({ step, table, at });
        return true;
      }
    }
    return false;
  }

  /** The tables whose copy may be given up, best candidate first: one above its own budget, then the least recently used. */
  private async leastRecentlyUsed(report: StorageReport): Promise<string[]> {
    const states = await this.store.listSyncState();
    const candidates = Object.entries(report.byTable)
      .filter(([table, bytes]) => bytes > 0 && !(parseSyncState(states[table]).evictedAt !== null && parseSyncState(states[table]).cursor === null))
      .map(([table, bytes]) => {
        const state = parseSyncState(states[table]);
        const used = Math.max(this.touched.get(table) ?? 0, state.lastUsedAt ?? 0, state.lastPullAt ?? 0);
        return { table, bytes, used, over: bytes > TABLE_BUDGET_BYTES };
      })
      .sort((a, b) => Number(b.over) - Number(a.over) || a.used - b.used);
    return candidates.map((candidate) => candidate.table);
  }

  private isOver(report: StorageReport): boolean {
    const ratio = report.quota !== null && report.usage !== null && report.quota > 0 ? report.usage / report.quota : 0;
    return report.used > STORAGE_BUDGET_BYTES * TARGET_RATIO || ratio >= QUOTA_WARN_RATIO;
  }

  private isFull(report: StorageReport): boolean {
    const ratio = report.quota !== null && report.usage !== null && report.quota > 0 ? report.usage / report.quota : 0;
    return ratio >= QUOTA_FULL_RATIO || report.used >= STORAGE_BUDGET_BYTES;
  }

  private toReport(measure: StorageMeasure, usage: number | null, quota: number | null): StorageReport {
    return {
      used: measure.rows + measure.queries + measure.responses + measure.history,
      budget: STORAGE_BUDGET_BYTES,
      usage,
      quota,
      byTable: measure.byTable,
      outbox: measure.outbox,
      pool: measure.pool,
      uploads: measure.uploads,
      files: measure.files,
      chat: measure.chat
    };
  }

  /** Tells the person, once per trim, what was given up. */
  private tell(): void {
    const last = this.degraded();
    if (last === null) {
      return;
    }
    try {
      const translate = this.injector.get(TranslateService);
      const key = last.step === 'table' ? 'offline.storage.degraded_table' : last.step === 'history' ? 'offline.storage.degraded_history' : 'offline.storage.degraded_caches';
      this.injector.get(MatSnackBar).open(translate.instant(key, { table: last.table ?? '' }), translate.instant('global.close'), { duration: 10000 });
    } catch {
      // No UI services (a spec): the signal says it.
    }
  }
}
