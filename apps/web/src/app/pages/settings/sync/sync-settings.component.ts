import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, effect, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { SyncService } from 'src/app/core/offline/sync.service';
import { SyncCenterComponent } from './sync-center.component';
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
  imports: [DatePipe, DecimalPipe, MatButtonModule, SyncCenterComponent, TranslateModule],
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

        <vex-sync-center />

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
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly maxAgeDays = OFFLINE_MAX_AGE_DAYS;
  protected readonly tables = signal<CachedTableSummary[]>([]);
  protected readonly storage = signal<StorageUsage | null>(null);
  protected readonly busy = signal(false);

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
