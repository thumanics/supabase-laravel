import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, Injector, inject, signal } from '@angular/core';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client/auth-client.service';
import { Refusal, RefusalReason, refusalOf } from './account-state';
import { CopyOwner, OfflineCache } from './offline-cache.service';
import { OfflineStore } from './offline-store';
import { OutboxError } from './outbox-model';

/** What the person was told last (the sync centre shows it while it matters). */
export interface AccountNotice {
  reason: 'blocked' | 'banned' | 'table_forbidden';
  /** Tables concerned (`table_forbidden`). */
  table: string | null;
  /** Queued changes that were discarded (`blocked`, `banned`) or rejected (`table_forbidden`). */
  changes: number;
}

const FALLBACKS: Record<string, string> = {
  'offline.account.banned': 'Your account is suspended until {{until}}. The offline copy was erased from this device.',
  'offline.account.blocked': 'Your account is suspended. The offline copy was erased from this device.',
  'offline.account.discarded': '{{count}} unsent change(s) were discarded.',
  'offline.account.table_forbidden': 'You can no longer use "{{table}}": its offline copy was removed.',
  'outbox.reason.table_forbidden': 'You no longer have access to this table.'
};

/**
 * What the device does when the server says the ACCOUNT changed while it was away
 * (step 6). Decided here, once:
 *
 *  - `blocked` / `banned`: the account is suspended. The local copy, the session
 *    snapshot, the id pool, the history AND the outbox of that user are erased, the
 *    session is ended in this browser (the server already dropped its own), and the
 *    person sees ONE message (their account is suspended, how many unsent changes
 *    went with the copy). Unsent changes are never kept readable on a possibly shared
 *    device after a suspension, and never sent later: nothing can be sent without a
 *    session, and a later sign-in finds no queue. No retry loop: with no session
 *    nothing is tried again.
 *  - `signed_out` (a 401): handled by the error interceptor (the session ended; the
 *    copy is wiped, the queue is kept bound to its user and sent only by the same
 *    user signing in again). Reported here so a caller stops trying.
 *  - `forbidden` for a table the account could use before (a pull answers 403): that
 *    table's rows leave the device, its queued changes become `rejected` with a clear
 *    reason, its reserved ids are dropped. Other tables keep working.
 */
@Injectable({ providedIn: 'root' })
export class AccountStateService {
  private readonly auth = inject(AuthClient);
  private readonly cache = inject(OfflineCache);
  private readonly store = inject(OfflineStore);
  private readonly router = inject(Router);
  private readonly snackBar = inject(MatSnackBar);
  private readonly injector = inject(Injector);

  /** The last thing the person was told about their account; null when nothing is going on. */
  readonly notice = signal<AccountNotice | null>(null);
  /** The account is suspended on this device until somebody signs in again. */
  readonly suspended = signal(false);

  private suspending: Promise<void> | null = null;
  private readonly told = new Set<string>();

  /**
   * An HTTP error came back from a synchronisation call: act on what it says
   * about the account. `table`: the table the call was about (a pull).
   * Returns the refusal read, or null when the error says nothing about the account.
   */
  async onRefusal(error: unknown, context: { table?: string; owner?: CopyOwner | null } = {}): Promise<Refusal | null> {
    const refusal = refusalOf(error);
    if (refusal === null) {
      return null;
    }
    if (refusal.reason === 'blocked' || refusal.reason === 'banned') {
      await this.suspend(refusal.reason, refusal.bannedUntil, context.owner);
    } else if (refusal.reason === 'forbidden' && context.table !== undefined) {
      await this.revokeTable(context.table, context.owner);
    }
    return refusal;
  }

  /** True for a refusal after which nothing must be retried: the account cannot sync until something changes. */
  static isFinal(reason: RefusalReason | null | undefined): boolean {
    return reason === 'blocked' || reason === 'banned' || reason === 'signed_out';
  }

  /** The account is suspended: erase what the device holds for it, end the session here, tell the person once. */
  suspend(reason: 'blocked' | 'banned', until: string | null = null, owner?: CopyOwner | null): Promise<void> {
    // The refusal answers a request made for `owner`: if somebody else holds the copy now (a sign-out and another
    // sign-in happened while it was out), it is not theirs to suffer. `owner` undefined = the caller has no request.
    if (owner !== undefined && !this.stillOwner(owner)) {
      return Promise.resolve();
    }
    this.suspending ??= this.doSuspend(reason, until).finally(() => {
      // The next sign-in starts from a clean slate.
      setTimeout(() => (this.suspending = null), 0);
    });
    return this.suspending;
  }

  /** Whether the copy still belongs to the user (and the clear-count) a request was sent for. */
  private stillOwner(owner: CopyOwner | null): boolean {
    const current = this.cache.captureOwner();
    return owner !== null && current !== null && current.userId === owner.userId && current.epoch === owner.epoch;
  }

  /** A new sign-in: forget what was said about the previous account. */
  reset(): void {
    this.suspended.set(false);
    this.notice.set(null);
    this.told.clear();
  }

  private async doSuspend(reason: 'blocked' | 'banned', until: string | null): Promise<void> {
    const owner = this.cache.captureOwner();
    this.suspended.set(true);

    let discarded = 0;
    if (owner !== null) {
      discarded = (await this.store.outboxStats(owner.userId).catch(() => ({ count: 0, bytes: 0 }))).count;
    }
    // The copy (and the clear-count, so that an answer still in flight is dropped), the snapshot, the pool, the history.
    await this.cache.clear();
    // The queue of that user: not kept readable, not sent later.
    if (owner !== null) {
      await this.store.clearOutbox(owner.userId).catch(() => undefined);
    }
    this.auth.notifySignedOut();

    this.notice.set({ reason, table: null, changes: discarded });
    const date = until === null ? '' : new Date(until).toLocaleString();
    let message = this.text(reason === 'banned' ? 'offline.account.banned' : 'offline.account.blocked', { until: date });
    if (discarded > 0) {
      message += ' ' + this.text('offline.account.discarded', { count: discarded });
    }
    if (reason === 'banned') {
      await this.router.navigate(['/login']).catch(() => false);
      this.snackBar.open(message, this.text('global.close'), { duration: 12000 });
    } else {
      if (!this.router.url.startsWith('/user-blocked')) {
        await this.router.navigate(['/user-blocked']).catch(() => false);
      }
      // The blocked-account page is the message; the snack bar only adds what happened to the unsent changes.
      if (discarded > 0) {
        this.snackBar.open(this.text('offline.account.discarded', { count: discarded }), this.text('global.close'), { duration: 12000 });
      }
    }
  }

  /** A permission was taken away: the table leaves the device, its queued changes are refused with a reason. */
  async revokeTable(table: string, requestOwner?: CopyOwner | null): Promise<void> {
    if (requestOwner !== undefined && !this.stillOwner(requestOwner)) {
      return;
    }
    const owner = requestOwner ?? this.cache.captureOwner();
    if (owner === null) {
      return;
    }
    const error: OutboxError = { code: 'table_forbidden', message: this.text('outbox.reason.table_forbidden'), details: null };
    let rejected = 0;
    await this.cache.commit(owner, async () => {
      rejected = await this.store.revokeTable(owner.userId, table, error);
    });
    // Said once per table and session: the pull would meet the refusal again every minute.
    if (!this.told.has(table)) {
      this.told.add(table);
      this.notice.set({ reason: 'table_forbidden', table, changes: rejected });
      this.snackBar.open(this.text('offline.account.table_forbidden', { table }), this.text('global.close'), { duration: 10000 });
    }
  }

  private text(key: string, params?: Record<string, unknown>): string {
    try {
      const translated = this.injector.get(TranslateService).instant(key, params);
      if (translated !== key) {
        return translated;
      }
    } catch {
      // No translation service (a spec): the fallback below.
    }
    return (FALLBACKS[key] ?? key).replace(/\{\{(\w+)\}\}/g, (_, name: string) => String(params?.[name] ?? ''));
  }
}

/** Convenience for callers that only need to know whether an error is a final refusal of the account. */
export function isFinalRefusal(error: unknown): boolean {
  return error instanceof HttpErrorResponse && AccountStateService.isFinal(refusalOf(error)?.reason);
}
