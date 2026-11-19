import { Injectable, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Observable, catchError, from, switchMap, throwError } from 'rxjs';

import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { AuthClient } from '../auth-client';
import { ConnectivityService, isNetworkFailure } from '../offline/connectivity.service';
import { OfflineCache } from '../offline/offline-cache.service';
import { OfflineStore } from '../offline/offline-store';
import { MODULE_RECORDS_TABLE } from '../offline/outbox-model';
import { OutboxService, QueueTarget } from '../offline/outbox.service';
import { SyncService } from '../offline/sync.service';
import { LocalRecordQuery, queryLocalRecords, rowOf, toColumns } from './module-local-query';
import { ModuleRow } from './module-record.mapper';
import { ModuleDefinition } from './module.model';

/** The answer of a change that was kept on the device to be sent later. */
export interface QueuedChange {
  message: string;
  queued: true;
}

/**
 * The records of the runtime modules without a network (step 7). The same machinery as the other synchronised
 * tables, not a parallel one: the records are in the local copy of `module_records` (filled by the pull), a change
 * is an entry of the SAME outbox (`OutboxService.submit`) and is sent by the same `PushService`, judged by the
 * server with the rules of the record endpoints.
 *
 * Online, the network answers as it always did; this service only steps in when the server cannot be reached (or
 * when the record already has a change waiting: the new one goes behind it, order matters). A module whose copy is
 * not complete yet cannot be read or changed offline: the original error is given back, nothing is invented.
 */
@Injectable({ providedIn: 'root' })
export class ModuleRecordsOffline {
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly outbox = inject(OutboxService);
  private readonly connectivity = inject(ConnectivityService);
  private readonly auth = inject(AuthClient);
  private readonly translate = inject(TranslateService);
  private readonly sync = inject(SyncService);

  /**
   * Moves when what a list of module records shows may be out of date: the outbox settled or changed an entry of
   * the records (applied, merged, conflict, rejected), a pull changed the local copy of `module_records`, or the
   * server became reachable again. Built from the signals the offline services already keep, never a poll. A
   * screen reloads its page when it moves (see `RefreshGate`); the first reading of each signal is a baseline.
   */
  readonly changes = signal(0);

  private outboxSignature: string | null = null;
  private copySignature: string | null = null;
  private wasOnline: boolean | null = null;

  constructor() {
    effect(() => {
      const signature = this.outbox
        .entries()
        .filter((entry) => entry.table === MODULE_RECORDS_TABLE)
        .map((entry) => `${entry.id}:${entry.state}:${entry.attempts}:${entry.merged?.length ?? 0}`)
        .join('|');
      untracked(() => this.moved('outboxSignature', signature));
    });
    effect(() => {
      const line = this.sync.status().find((candidate) => candidate.table === MODULE_RECORDS_TABLE);
      const signature = line === undefined ? '' : `${line.rows}:${line.lastPullAt}:${line.cursor}:${line.ready}`;
      untracked(() => this.moved('copySignature', signature));
    });
    effect(() => {
      const online = this.connectivity.online();
      untracked(() => {
        if (this.wasOnline === false && online) {
          this.changes.update((count) => count + 1);
        }
        this.wasOnline = online;
      });
    });
  }

  private moved(field: 'outboxSignature' | 'copySignature', signature: string): void {
    if (this[field] !== null && this[field] !== signature) {
      this.changes.update((count) => count + 1);
    }
    this[field] = signature;
  }

  /** A list, with the local copy as the fallback when the network fails (or at once when offline). */
  list(
    module: ModuleDefinition,
    query: LocalRecordQuery,
    network: () => Observable<ResponseGenericApi<ModuleRow[]> | null>
  ): Observable<ResponseGenericApi<ModuleRow[]> | null> {
    const local = () => from(this.localList(module, query));
    if (this.connectivity.offline()) {
      return local().pipe(
        switchMap((answer) => (answer === null ? throwError(() => offlineError(this.text('module_offline.unavailable'))) : [answer]))
      );
    }
    // What waits in the queue is laid over the server's answer, as the offline path shows it: a record created or
    // edited without a network does not vanish from the list before it is sent (nor does a deleted one come back).
    return network().pipe(
      switchMap((answer) => from(this.overlay(module, query, answer))),
      catchError((error) =>
        isNetworkFailure(error?.status ?? 0)
          ? local().pipe(switchMap((answer) => (answer === null ? throwError(() => error) : [answer])))
          : throwError(() => error)
      )
    );
  }

  create<T>(module: ModuleDefinition, model: Record<string, unknown>, network: () => Observable<T>): Observable<T | QueuedChange> {
    const now = new Date().toISOString();
    // A creation sends the values that are there, not a null for every field of the module: a module may have a hundred.
    const changes = Object.fromEntries(Object.entries(toColumns(model, module.fields)).filter(([, value]) => value !== null && value !== undefined));
    const target: QueueTarget = { kind: 'insert', table: MODULE_RECORDS_TABLE, column: '', key: '', changes };
    const extra = {
      scope: module.slug,
      local: { module_id: module.id, created_by: Number(this.auth.user()?.id ?? 0) || null, created_at: now, updated_at: now }
    };
    return this.run(null, network, () => this.outbox.submit(target, extra), [], changes);
  }

  update<T>(module: ModuleDefinition, row: ModuleRow, model: Record<string, unknown>, network: () => Observable<T>): Observable<T | QueuedChange> {
    const changes = toColumns(model, module.fields);
    const target: QueueTarget = { kind: 'update', table: MODULE_RECORDS_TABLE, column: 'id', key: String(row.id), changes };
    return this.run(String(row.id), network, () => this.outbox.submit(target), undefined, changes);
  }

  remove<T>(ids: string[], network: () => Observable<T>): Observable<T | QueuedChange> {
    const queue = async () => {
      let answer = await this.outbox.submit({ kind: 'delete', table: MODULE_RECORDS_TABLE, column: 'id', key: ids[0], changes: {} });
      for (const id of ids.slice(1)) {
        if (answer.error !== null) {
          break;
        }
        answer = await this.outbox.submit({ kind: 'delete', table: MODULE_RECORDS_TABLE, column: 'id', key: id, changes: {} });
      }
      return answer;
    };
    return this.run(ids.length === 1 ? ids[0] : null, network, queue, ids);
  }

  // ---------------------------------------------------------------------

  private run<T>(
    key: string | null,
    network: () => Observable<T>,
    queue: () => Promise<Awaited<ReturnType<OutboxService['submit']>>>,
    keys: string[] = key === null ? [] : [key],
    values: Record<string, unknown> = {}
  ): Observable<T | QueuedChange> {
    const queued = () => from(queue()).pipe(switchMap((answer) => this.answer(answer.error?.message ?? null)));
    return from(this.mustQueue(keys, values)).pipe(
      switchMap((mustQueue) =>
        mustQueue
          ? queued()
          : network().pipe(catchError((error) => (isNetworkFailure(error?.status ?? 0) ? queued() : throwError(() => error))))
      )
    );
  }

  private answer(failure: string | null): Observable<QueuedChange> {
    return failure === null
      ? from([{ message: this.text('module_offline.queued'), queued: true as const }])
      : throwError(() => offlineError(failure));
  }

  /**
   * Offline, or the record already waits in the queue (a change goes behind it), or it names a file that is still on
   * the device: the server must not hear of an object that does not exist yet, the change waits for the upload.
   */
  private async mustQueue(keys: string[], values: Record<string, unknown> = {}): Promise<boolean> {
    if (this.connectivity.offline()) {
      return true;
    }
    const userId = this.cache.currentUserId();
    if (userId === null) {
      return false;
    }
    if ((await this.outbox.dependenciesOf(userId, values)).length > 0) {
      return true;
    }
    for (const key of keys) {
      if (await this.store.hasLiveEntry(userId, MODULE_RECORDS_TABLE, key).catch(() => false)) {
        return true;
      }
    }
    return false;
  }

  /** The records of the module in the copy of the signed-in user; null when the copy is not complete (or not theirs). */
  private async localList(module: ModuleDefinition, query: LocalRecordQuery): Promise<ResponseGenericApi<ModuleRow[]> | null> {
    const userId = this.cache.currentUserId();
    try {
      if (userId === null || (await this.store.getMeta('owner')) !== userId || !(await this.outbox.canQueue(MODULE_RECORDS_TABLE))) {
        return null;
      }
      const rows = (await this.store.listRows(MODULE_RECORDS_TABLE)).map((entry) => entry.row);
      const { data, total } = queryLocalRecords(rows, module, query);
      const pagination = { current_page: query.page, per_page: query.perPage, total };
      return { data, pagination, meta: pagination } as unknown as ResponseGenericApi<ModuleRow[]>;
    } catch {
      return null;
    }
  }

  /**
   * The server's page with the live changes of the queue laid over it: deletions take their rows out, edits put their
   * values on theirs, and the records created here (that match the same search and filters) come first on the first
   * page. The total follows the creations and the deletions seen. Never throws: anything unreadable leaves the answer as it is.
   */
  private async overlay(
    module: ModuleDefinition,
    query: LocalRecordQuery,
    answer: ResponseGenericApi<ModuleRow[]> | null
  ): Promise<ResponseGenericApi<ModuleRow[]> | null> {
    const userId = this.cache.currentUserId();
    if (answer === null || userId === null || !Array.isArray(answer.data)) {
      return answer;
    }
    try {
      const live = (await this.store.listOutbox(userId)).filter((entry) => entry.table === MODULE_RECORDS_TABLE && entry.state !== 'rejected');
      if (live.length === 0) {
        return answer;
      }
      const stored = new Map((await this.store.listRows(MODULE_RECORDS_TABLE)).map((entry) => [entry.key, entry.row]));
      const deleted = new Set(live.filter((entry) => (entry.kind ?? 'update') === 'delete').map((entry) => entry.key));
      let rows = (answer.data as ModuleRow[]).filter((row) => !deleted.has(String(row.id)));
      const removed = (answer.data as ModuleRow[]).length - rows.length;
      rows = rows.map((row) => {
        const local = stored.get(String(row.id));
        const edited = live.some((entry) => entry.key === String(row.id) && (entry.kind ?? 'update') === 'update');
        return local !== undefined && edited ? { ...row, ...rowOf(local, module) } : row;
      });
      let added = 0;
      if (query.page <= 1) {
        const created = live
          .filter((entry) => entry.kind === 'insert')
          .map((entry) => stored.get(entry.key))
          .filter((local): local is Record<string, unknown> => local !== undefined);
        const shown = new Set(rows.map((row) => String(row.id)));
        const mine = queryLocalRecords(created, module, { ...query, page: 1, perPage: created.length + 1 }).data.filter((row) => !shown.has(String(row.id)));
        added = mine.length;
        rows = [...mine, ...rows];
      }
      const pagination = { ...(answer.pagination ?? { current_page: query.page, per_page: query.perPage, total: rows.length }) };
      pagination.total = Math.max(0, Number(pagination.total ?? rows.length) + added - removed);
      return { ...answer, data: rows, pagination, meta: pagination } as unknown as ResponseGenericApi<ModuleRow[]>;
    } catch {
      return answer;
    }
  }

  private text(key: string): string {
    return this.translate.instant(key);
  }
}

/** An error shaped like the HTTP one the module screen already reads (`err.error.message`). */
function offlineError(message: string): { status: number; error: { message: string } } {
  return { status: 0, error: { message } };
}
