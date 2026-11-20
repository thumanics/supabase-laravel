import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, effect, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { StorageBudgetService } from 'src/app/core/offline/storage-budget.service';
import { SyncService } from 'src/app/core/offline/sync.service';
import { PushService } from 'src/app/core/offline/push.service';
import { UploadQueueService } from 'src/app/core/offline/upload-queue.service';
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
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';

/** `navigator.storage.estimate()` when the browser has it. */
export interface StorageUsage {
  usage: number;
  quota: number;
}

/**
 * "Synchronisation" screen: the title, "send now" and "clear the local copy"
 * sit in the secondary toolbar, then a row of tiles (network, waiting, conflicts,
 * refused, files, storage) and cards: the data kept on the device, the sync centre
 * (changes, conflicts, refusals, files, chat) and the device storage.
 */
@Component({
  selector: 'vex-sync-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, DecimalPipe, MatButtonModule, MatProgressBarModule, PageToolbarComponent, SyncCenterComponent, TranslateModule],
  styles: `
    .sy-stack {
      display: flex;
      flex-direction: column;
      gap: 24px;
      padding: 24px;

      @media (max-width: 599px) {
        padding: 16px;
      }
    }
  `,
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'offline.sync.title' | translate">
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
        <button mat-stroked-button type="button" data-testid="sync-clear" [disabled]="busy() || tables().length === 0" (click)="clear()">
          {{ 'offline.sync.clear' | translate }}
        </button>
      </vex-page-toolbar>

      <div class="sy-stack">
        <p class="m-0 text-secondary text-sm">{{ 'offline.sync.intro' | translate: { days: maxAgeDays } }}</p>

        <div class="sp-kpis" data-testid="sync-kpis">
          <div class="sp-kpi" data-testid="kpi-network">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.network' | translate }}</span>
            <span class="sp-kpi__value">
              @if (connectivity.online()) {
                <span class="sp-pill sp-pill--ok" data-testid="sync-status">{{ 'offline.sync.online' | translate }}</span>
              } @else {
                <span class="sp-pill sp-pill--warn" data-testid="sync-status">{{ 'offline.sync.offline' | translate }}</span>
              }
            </span>
            <span class="sp-kpi__note">
              @if (cache.lastFetchAt(); as fetchedAt) {
                <span data-testid="sync-last">{{ 'offline.sync.last_fetch' | translate: { date: (fetchedAt | date: 'medium') } }}</span>
              } @else {
                {{ 'offline.sync.kpi.never' | translate }}
              }
              @if (cache.stale()) {
                <span class="sp-pill sp-pill--danger" data-testid="sync-stale">{{ 'offline.banner.stale' | translate: { days: maxAgeDays } }}</span>
              }
            </span>
          </div>
          <div class="sp-kpi" data-testid="kpi-pending">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.pending' | translate }}</span>
            <span class="sp-kpi__value">{{ outbox.pending().length }}</span>
          </div>
          <div class="sp-kpi" data-testid="kpi-conflicts">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.conflicts' | translate }}</span>
            <span class="sp-kpi__value">{{ outbox.conflicts().length }}</span>
          </div>
          <div class="sp-kpi" data-testid="kpi-refused">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.refused' | translate }}</span>
            <span class="sp-kpi__value">{{ outbox.rejected().length }}</span>
          </div>
          <div class="sp-kpi" data-testid="kpi-files">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.files' | translate }}</span>
            <span class="sp-kpi__value">{{ uploads.uploads().length }}</span>
          </div>
          <div class="sp-kpi" data-testid="kpi-storage">
            <span class="sp-kpi__label">{{ 'offline.sync.kpi.storage' | translate }}</span>
            @if (budget.report(); as report) {
              <span class="sp-kpi__value">{{ format(report.used) }}</span>
              <mat-progress-bar mode="determinate" [value]="quotaPercent()" [attr.aria-label]="'offline.sync.kpi.storage' | translate" />
              <span class="sp-kpi__note">
                @if (report.usage !== null && report.quota !== null) {
                  {{ 'offline.sync.kpi.storage_of' | translate: { usage: format(report.usage), quota: format(report.quota) } }}
                } @else {
                  {{ 'offline.storage.used' | translate: { used: format(report.used), budget: format(report.budget) } }}
                }
              </span>
            } @else {
              <span class="sp-kpi__value">–</span>
            }
          </div>
        </div>

        <section class="sp-card sp-card--flush" data-testid="pull-section">
          <header class="sp-card__head">
            <h2 class="sp-section__title">{{ 'offline.sync.cards.data' | translate }}</h2>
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
          </header>
          <div class="sp-card__body">
            <p class="m-0 text-secondary text-sm">{{ 'offline.sync.pull.intro' | translate }}</p>
            <div class="overflow-x-auto">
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
            </div>

            <h3 class="m-0 text-sm font-medium">{{ 'offline.sync.cards.cached' | translate }}</h3>
            @if (tables().length === 0) {
              <p class="m-0 text-secondary text-sm" data-testid="sync-empty">{{ 'offline.sync.empty' | translate }}</p>
            } @else {
              <div class="overflow-x-auto">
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
              </div>
            }
          </div>
        </section>

        <vex-sync-center />

        <section class="sp-card sp-card--flush" data-testid="storage-section" aria-labelledby="storage-title">
          <header class="sp-card__head">
            <h2 class="sp-section__title" id="storage-title">{{ 'offline.storage.title' | translate }}</h2>
            @if (budget.persistSupported() && budget.persisted() !== true) {
              <button mat-stroked-button type="button" data-testid="storage-persist" (click)="askPersist()">
                {{ 'offline.storage.persist' | translate }}
              </button>
            }
          </header>
          <div class="sp-card__body">
            @if (budget.report(); as report) {
              <ul class="m-0 flex list-none flex-wrap gap-2 p-0 text-sm">
                <li class="sp-pill" [class.sp-pill--warn]="budget.warning()" [class.sp-pill--danger]="budget.full()" data-testid="storage-used">
                  {{ 'offline.storage.used' | translate: { used: format(report.used), budget: format(report.budget) } }}
                </li>
                @if (report.usage !== null && report.quota !== null) {
                  <li class="sp-pill" data-testid="storage-browser">
                    {{ 'offline.storage.browser' | translate: { usage: format(report.usage), quota: format(report.quota) } }}
                  </li>
                }
                <li class="sp-pill" data-testid="storage-outbox">{{ 'offline.storage.outbox' | translate: { size: format(report.outbox) } }}</li>
                <li class="sp-pill" data-testid="storage-uploads">{{ 'offline.storage.uploads' | translate: { size: format(report.uploads) } }}</li>
                <li class="sp-pill" data-testid="storage-chat">{{ 'offline.storage.chat' | translate: { size: format(report.chat) } }}</li>
                <li class="sp-pill" data-testid="storage-files">{{ 'offline.storage.files' | translate: { size: format(report.files) } }}</li>
                <li
                  class="sp-pill"
                  [class.sp-pill--ok]="budget.persisted() === true"
                  [class.sp-pill--warn]="budget.persisted() === false"
                  data-testid="storage-persisted"
                >
                  {{
                    (budget.persisted() === true ? 'offline.storage.persisted_yes' : budget.persisted() === false ? 'offline.storage.persisted_no' : 'offline.storage.persisted_unknown')
                      | translate
                  }}
                </li>
              </ul>
              @if (budget.full()) {
                <p class="m-0 sp-pill sp-pill--danger" data-testid="storage-full">{{ 'offline.storage.full' | translate }}</p>
              } @else if (budget.warning()) {
                <p class="m-0 sp-pill sp-pill--warn" data-testid="storage-warning">{{ 'offline.storage.warning' | translate }}</p>
              }
              @if (budget.degraded(); as given) {
                <p class="m-0 text-sm" data-testid="storage-degraded">
                  {{ 'offline.storage.degraded_' + given.step | translate: { table: given.table ?? '' } }} ({{ given.at | date: 'medium' }})
                </p>
              }
              <ul class="m-0 flex list-none flex-wrap gap-2 p-0 text-sm" data-testid="storage-tables">
                @for (entry of byTable(report.byTable); track entry[0]) {
                  <li class="sp-pill">{{ entry[0] }}: {{ format(entry[1]) }}</li>
                }
              </ul>
            }
            <p class="m-0 text-secondary text-sm">{{ 'offline.storage.intro' | translate }}</p>
          </div>
        </section>
      </div>
    </div>
  `
})
export class SyncSettingsComponent {
  protected readonly cache = inject(OfflineCache);
  protected readonly sync = inject(SyncService);
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly outbox = inject(OutboxService);
  protected readonly budget = inject(StorageBudgetService);
  protected readonly push = inject(PushService);
  protected readonly uploads = inject(UploadQueueService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly maxAgeDays = OFFLINE_MAX_AGE_DAYS;
  protected readonly tables = signal<CachedTableSummary[]>([]);
  protected readonly busy = signal(false);

  /** How much of the device quota is taken (the browser's, else the app's own budget), 0 to 100. */
  protected readonly quotaPercent = computed(() => {
    const report = this.budget.report();
    if (report === null) {
      return 0;
    }
    const [used, total] = report.usage !== null && report.quota !== null ? [report.usage, report.quota] : [report.used, report.budget];
    return total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
  });

  constructor() {
    // Reloads whenever the copy changes (a read refreshed it, it was cleared).
    effect(() => {
      this.cache.revision();
      void this.load();
    });
  }

  protected isStale(line: CachedTableSummary): boolean {
    return this.cache.timestamp() - line.fetchedAt > OFFLINE_MAX_AGE_MS;
  }

  protected byTable(sizes: Record<string, number>): [string, number][] {
    return Object.entries(sizes).sort((a, b) => b[1] - a[1]);
  }

  protected async askPersist(): Promise<void> {
    const granted = await this.budget.persist();
    this.snackBar.open(
      this.translate.instant(granted === true ? 'offline.storage.persist_granted' : 'offline.storage.persist_refused'),
      this.translate.instant('global.close'),
      { duration: 6000 }
    );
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
    await this.budget.refresh();
  }
}
