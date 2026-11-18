import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, effect, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { IdPoolService } from 'src/app/core/offline/id-pool.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { DEPENDENCY_CODE, OutboxEntry, OutboxKind, kindOf, sameValue } from 'src/app/core/offline/outbox-model';
import { PushService } from 'src/app/core/offline/push.service';
import { SyncService } from 'src/app/core/offline/sync.service';
import {
  CachedTableSummary,
  OFFLINE_MAX_AGE_DAYS,
  OFFLINE_MAX_AGE_MS,
  OfflineCache
} from 'src/app/core/offline/offline-cache.service';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';

/** `navigator.storage.estimate()` when the browser has it. */
export interface StorageUsage {
  usage: number;
  quota: number;
}

/**
 * "Synchronisation" screen (step 1): what the local copy holds, table by
 * table, when it was fetched, how much room it takes, and a button to throw it
 * away. Nothing is pending or in conflict yet: writes are online only.
 */
@Component({
  selector: 'vex-sync-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, DecimalPipe, MatButtonModule, TranslateModule],
  template: `
    <div class="sp-page">
      <header class="sp-header">
        <h1 class="sp-title">{{ 'offline.sync.title' | translate }}</h1>
        <span class="sp-grow"></span>
        <button mat-stroked-button type="button" data-testid="sync-clear" [disabled]="busy() || tables().length === 0" (click)="clear()">
          {{ 'offline.sync.clear' | translate }}
        </button>
      </header>

      <div class="sp-stack flex flex-col gap-4 p-6">
        <p class="m-0 text-secondary text-sm">{{ 'offline.sync.intro' | translate: { days: maxAgeDays } }}</p>

        <div class="flex flex-wrap items-center gap-3 text-sm">
          @if (connectivity.online()) {
            <span class="sp-pill sp-pill--ok" data-testid="sync-status">{{ 'offline.sync.online' | translate }}</span>
          } @else {
            <span class="sp-pill sp-pill--warn" data-testid="sync-status">{{ 'offline.sync.offline' | translate }}</span>
          }
          @if (cache.lastFetchAt(); as fetchedAt) {
            <span data-testid="sync-last">{{ 'offline.sync.last_fetch' | translate: { date: (fetchedAt | date: 'medium') } }}</span>
          }
          @if (cache.stale()) {
            <span class="sp-pill sp-pill--danger" data-testid="sync-stale">{{ 'offline.banner.stale' | translate: { days: maxAgeDays } }}</span>
          }
          @if (storage(); as estimate) {
            <span class="text-secondary" data-testid="sync-storage">
              {{ 'offline.sync.storage' | translate: { usage: format(estimate.usage), quota: format(estimate.quota) } }}
            </span>
          }
        </div>

        <section class="flex flex-col gap-3" data-testid="outbox-section">
          <div class="flex flex-wrap items-center gap-3">
            <h2 class="m-0 text-base">{{ 'outbox.title' | translate }}</h2>
            <span class="sp-grow"></span>
            <button
              mat-flat-button
              color="primary"
              type="button"
              data-testid="outbox-send-now"
              [disabled]="push.running() || outbox.pending().length === 0 || !connectivity.online()"
              (click)="push.sendNow()"
            >
              {{ (push.running() ? 'outbox.sending' : 'outbox.send_now') | translate }}
            </button>
          </div>
          <p class="m-0 text-secondary text-sm">{{ 'outbox.intro' | translate }}</p>
          @if (push.paused() === 'session') {
            <p class="m-0 sp-pill sp-pill--danger" data-testid="outbox-paused">{{ 'outbox.paused.session' | translate }}</p>
          } @else if (push.paused() === 'account') {
            <p class="m-0 sp-pill sp-pill--danger" data-testid="outbox-paused">{{ 'outbox.paused.account' | translate }}</p>
          }

          @if (outbox.entries().length === 0) {
            <p class="m-0 text-secondary text-sm" data-testid="outbox-empty">{{ 'outbox.empty' | translate }}</p>
          }

          @if (pool.tables().length > 0) {
            <div class="flex flex-wrap items-center gap-3 text-sm" data-testid="pool-section">
              <span class="text-secondary">{{ 'outbox.pool.title' | translate }}</span>
              @for (table of pool.tables(); track table) {
                <span class="sp-pill" [class.sp-pill--warn]="(pool.levels()[table] ?? 0) === 0" [attr.data-testid]="'pool-' + table">
                  {{ 'outbox.pool.level' | translate: { table: table, count: pool.levels()[table] ?? 0 } }}
                </span>
              }
            </div>
          }

          @for (group of pendingGroups(); track group.kind) {
            <h3 class="m-0 text-sm">{{ 'outbox.pending.' + group.kind | translate: { count: group.entries.length } }}</h3>
            <table class="sp-table" [attr.data-testid]="'outbox-pending-table-' + group.kind">
              <tbody>
                @for (entry of group.entries; track entry.id) {
                  <tr [attr.data-testid]="'outbox-pending-' + entry.id">
                    <td>{{ entry.table }} #{{ entry.key }}</td>
                    <td>
                      @if (group.kind === 'delete') {
                        <div>{{ 'outbox.kind.delete' | translate }}</div>
                      } @else if (group.kind === 'insert') {
                        @for (column of columns(entry); track column) {
                          <div>{{ column }}: {{ show(entry.changes[column]) }}</div>
                        }
                      } @else {
                        @for (column of columns(entry); track column) {
                          <div>{{ column }}: {{ show(entry.base[column]) }} → {{ show(entry.changes[column]) }}</div>
                        }
                      }
                    </td>
                    <td>{{ entry.createdAt | date: 'medium' }}</td>
                    <td>
                      <span class="sp-pill sp-pill--warn">{{ 'outbox.state.' + entry.state | translate }}</span>
                      @if (entry.lastError; as failure) {
                        <span class="text-secondary ml-2">{{ failure.message }}</span>
                      }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          }

          @if (outbox.conflicts().length > 0) {
            <h3 class="m-0 text-sm">{{ 'outbox.conflicts.title' | translate: { count: outbox.conflicts().length } }}</h3>
            <p class="m-0 text-secondary text-sm">{{ 'outbox.conflicts.intro' | translate }}</p>
            @for (entry of outbox.conflicts(); track entry.id) {
              <div class="flex flex-col gap-2 border p-3" [attr.data-testid]="'outbox-conflict-' + entry.id">
                <strong>{{ entry.table }} #{{ entry.key }}</strong>
                @if (entry.server === null) {
                  <p class="m-0 text-secondary text-sm" data-testid="conflict-inaccessible">{{ 'outbox.conflicts.inaccessible' | translate }}</p>
                  <div class="flex flex-wrap gap-2">
                    <button mat-stroked-button type="button" data-testid="conflict-drop" (click)="outbox.discard(entry.id)">
                      {{ 'outbox.rejected.dismiss' | translate }}
                    </button>
                  </div>
                } @else {
                @if (kind(entry) === 'delete') {
                  <p class="m-0 text-secondary text-sm">{{ 'outbox.conflicts.delete_intro' | translate }}</p>
                }
                <table class="sp-table">
                  <thead>
                    <tr>
                      <th>{{ 'outbox.conflicts.column' | translate }}</th>
                      <th>{{ 'outbox.conflicts.mine' | translate }}</th>
                      <th>{{ 'outbox.conflicts.theirs' | translate }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    @for (column of columns(entry); track column) {
                      <tr>
                        <td>{{ column }}</td>
                        <td data-testid="conflict-mine">{{ show(kind(entry) === 'delete' ? entry.base[column] : entry.changes[column]) }}</td>
                        <td data-testid="conflict-theirs">{{ show(entry.server?.[column]) }}</td>
                      </tr>
                    }
                  </tbody>
                </table>
                <div class="flex flex-wrap gap-2">
                  <button mat-flat-button color="primary" type="button" data-testid="conflict-keep" (click)="outbox.keepMine(entry.id)">
                    {{ (kind(entry) === 'delete' ? 'outbox.conflicts.delete_anyway' : 'outbox.conflicts.keep_mine') | translate }}
                  </button>
                  <button mat-stroked-button type="button" data-testid="conflict-take" (click)="outbox.takeTheirs(entry.id)">
                    {{ (kind(entry) === 'delete' ? 'outbox.conflicts.keep_server_row' : 'outbox.conflicts.take_theirs') | translate }}
                  </button>
                </div>
                }
              </div>
            }
          }

          @if (outbox.rejected().length > 0) {
            <h3 class="m-0 text-sm">{{ 'outbox.rejected.title' | translate: { count: outbox.rejected().length } }}</h3>
            <table class="sp-table" data-testid="outbox-rejected-table">
              <tbody>
                @for (entry of outbox.rejected(); track entry.id) {
                  <tr [attr.data-testid]="'outbox-rejected-' + entry.id">
                    <td>{{ entry.table }} #{{ entry.key }}</td>
                    <td>
                      @for (column of columns(entry); track column) {
                        <div>{{ column }}: {{ show(entry.changes[column]) }}</div>
                      }
                    </td>
                    <td>
                      <span class="sp-pill">{{ 'outbox.kind.' + kind(entry) | translate }}</span>
                      @if (entry.lastError?.code === dependencyCode) {
                        {{ 'outbox.dependency' | translate }}
                      } @else {
                        {{ entry.lastError?.message }}
                      }
                    </td>
                    <td>
                      <button mat-stroked-button type="button" data-testid="rejected-dismiss" (click)="outbox.discard(entry.id)">
                        {{ 'outbox.rejected.dismiss' | translate }}
                      </button>
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          }
        </section>

        <section class="flex flex-col gap-3" data-testid="pull-section">
          <div class="flex flex-wrap items-center gap-3">
            <h2 class="m-0 text-base">{{ 'offline.sync.pull.title' | translate }}</h2>
            <span class="sp-grow"></span>
            <button
              mat-flat-button
              color="primary"
              type="button"
              data-testid="pull-now"
              [disabled]="sync.running() || !connectivity.online()"
              (click)="sync.syncAll()"
            >
              {{ (sync.running() ? 'offline.sync.pull.syncing' : 'offline.sync.pull.now') | translate }}
            </button>
          </div>
          <p class="m-0 text-secondary text-sm">{{ 'offline.sync.pull.intro' | translate }}</p>
          <table class="sp-table" data-testid="pull-table">
            <thead>
              <tr>
                <th>{{ 'offline.sync.pull.columns.table' | translate }}</th>
                <th>{{ 'offline.sync.pull.columns.rows' | translate }}</th>
                <th>{{ 'offline.sync.pull.columns.last_pull' | translate }}</th>
                <th>{{ 'offline.sync.pull.columns.cursor' | translate }}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              @for (line of sync.status(); track line.table) {
                <tr [attr.data-testid]="'pull-' + line.table">
                  <td>{{ line.table }}</td>
                  <td>{{ line.rows | number }}</td>
                  <td>
                    @if (line.lastPullAt; as at) {
                      {{ at | date: 'medium' }}
                    } @else {
                      {{ 'offline.sync.pull.never' | translate }}
                    }
                  </td>
                  <td>
                    {{ 'offline.sync.pull.cursor.' + line.cursor | translate }}
                    @if (line.error; as reason) {
                      <span class="sp-pill sp-pill--danger ml-2">{{ 'offline.sync.pull.error' | translate: { reason: reason } }}</span>
                    }
                  </td>
                  <td>
                    <button
                      mat-stroked-button
                      type="button"
                      [attr.data-testid]="'pull-now-' + line.table"
                      [disabled]="sync.running() || !connectivity.online()"
                      (click)="sync.syncAll(line.table)"
                    >
                      {{ 'offline.sync.pull.now_table' | translate }}
                    </button>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </section>

        @if (tables().length === 0) {
          <p class="m-0" data-testid="sync-empty">{{ 'offline.sync.empty' | translate }}</p>
        } @else {
          <table class="sp-table" data-testid="sync-table">
            <thead>
              <tr>
                <th>{{ 'offline.sync.columns.table' | translate }}</th>
                <th>{{ 'offline.sync.columns.rows' | translate }}</th>
                <th>{{ 'offline.sync.columns.queries' | translate }}</th>
                <th>{{ 'offline.sync.columns.fetched_at' | translate }}</th>
                <th>{{ 'offline.sync.columns.size' | translate }}</th>
              </tr>
            </thead>
            <tbody>
              @for (line of tables(); track line.table) {
                <tr>
                  <td>
                    {{ line.table }}
                    @if (isStale(line)) {
                      <span class="sp-pill sp-pill--danger ml-2">{{ 'offline.sync.stale' | translate }}</span>
                    }
                  </td>
                  <td>{{ line.rows | number }}</td>
                  <td>{{ line.queries | number }}</td>
                  <td>{{ line.fetchedAt | date: 'medium' }}</td>
                  <td>{{ format(line.bytes) }}</td>
                </tr>
              }
            </tbody>
          </table>
        }
      </div>
    </div>
  `
})
export class SyncSettingsComponent {
  protected readonly cache = inject(OfflineCache);
  protected readonly sync = inject(SyncService);
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly outbox = inject(OutboxService);
  protected readonly push = inject(PushService);
  protected readonly pool = inject(IdPoolService);
  protected readonly dependencyCode = DEPENDENCY_CODE;
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly maxAgeDays = OFFLINE_MAX_AGE_DAYS;
  protected readonly tables = signal<CachedTableSummary[]>([]);
  protected readonly storage = signal<StorageUsage | null>(null);
  protected readonly busy = signal(false);

  /** The waiting changes, edits, creations and deletions apart. */
  protected readonly pendingGroups = computed<{ kind: OutboxKind; entries: OutboxEntry[] }[]>(() =>
    [
      { kind: 'update' as const, entries: this.outbox.pendingEdits() },
      { kind: 'insert' as const, entries: this.outbox.pendingCreations() },
      { kind: 'delete' as const, entries: this.outbox.pendingDeletions() }
    ].filter((group) => group.entries.length > 0)
  );

  constructor() {
    // Reloads whenever the copy changes (a read refreshed it, it was cleared).
    effect(() => {
      this.cache.revision();
      void this.load();
    });
  }

  protected isStale(line: CachedTableSummary): boolean {
    return Date.now() - line.fetchedAt > OFFLINE_MAX_AGE_MS;
  }

  protected kind(entry: OutboxEntry): OutboxKind {
    return kindOf(entry);
  }

  /** The columns an entry is about; for a delete in conflict, the ones that differ on the server. */
  protected columns(entry: OutboxEntry): string[] {
    if (kindOf(entry) === 'delete') {
      const server = entry.server ?? {};
      return Object.keys(entry.base).filter((column) => !sameValue(entry.base[column], server[column]));
    }
    return Object.keys(entry.changes);
  }

  protected show(value: unknown): string {
    if (value === null || value === undefined) {
      return '∅';
    }
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
  }

  protected format(bytes: number): string {
    if (bytes < 1024) {
      return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
      return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
  }

  protected async clear(): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: {
            message:
              this.translate.instant('offline.sync.confirm_clear') +
              (this.outbox.unsynced() > 0 ? ' ' + this.translate.instant('outbox.confirm_clear', { count: this.outbox.unsynced() }) : '')
          }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(true);
    await this.cache.clear();
    await this.outbox.discardAll();
    this.busy.set(false);
    this.snackBar.open(this.translate.instant('offline.sync.cleared'), this.translate.instant('global.close'), {
      duration: 4000
    });
  }

  private async load(): Promise<void> {
    this.tables.set(await this.cache.summary());
    try {
      const estimate = await navigator.storage?.estimate?.();
      this.storage.set(
        estimate && typeof estimate.usage === 'number' && typeof estimate.quota === 'number'
          ? { usage: estimate.usage, quota: estimate.quota }
          : null
      );
    } catch {
      this.storage.set(null);
    }
  }
}
