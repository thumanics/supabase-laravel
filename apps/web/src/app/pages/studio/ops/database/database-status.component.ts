import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { formatBytes } from '../../storage/file-size.pipe';
import { OpsError } from '../ops-http';
import { DatabaseRemoteDialogComponent, DatabaseRemoteDialogData } from './database-remote-dialog.component';
import { DatabaseRestoreDialogComponent, DatabaseRestoreDialogData } from './database-restore-dialog.component';
import {
  ArchivingState,
  DatabaseStatus,
  DatabaseStatusService,
  RemoteSettings,
  RemoteState,
  RestoreRequest,
  RestoreWindow,
  TargetProblem,
  archivingState,
  archivingTone,
  formatSeconds,
  fromLocalInput,
  isOpenRestore,
  remoteInput,
  remoteState,
  remoteTone,
  replicaTone,
  restoreTone,
  restoreWindow,
  targetProblem,
  toLocalInput
} from './database-status.service';

/** The page reloads itself this often while it is shown. */
export const DATABASE_REFRESH_MS = 30_000;

/** And this often while a restore asked from here is not finished. */
export const DATABASE_RESTORE_POLL_MS = 5_000;

/**
 * Studio › database: replica and restore to a point in time. The state of
 * what PostgreSQL tells (settings, pg_stat_archiver, pg_stat_replication,
 * the read connection) and of what the backup companion of the database
 * stack reported (backups, remote repository), reloaded every 30 seconds
 * until the page is left.
 *
 * Two things are asked of that companion from here, both by writing a row
 * it picks up: the S3-compatible repository of the backups, and a restore
 * to a point in time (when the API allows it), whose progress is then
 * polled. The commands to restore by hand stay shown as the fallback.
 */
@Component({
  selector: 'vex-studio-database-status',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './database-status.component.html',
  styles: `
    .db-grid {
      display: grid;
      gap: 24px;
      grid-template-columns: minmax(0, 1fr);
    }

    @media (min-width: 1100px) {
      .db-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
    }

    .db-card {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      display: flex;
      flex-direction: column;
      gap: 14px;
      min-width: 0;
      padding: 16px 20px 20px;
    }

    .db-card--wide {
      grid-column: 1 / -1;
    }

    .db-card__head {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .db-card .sp-scroll {
      margin: 0 -20px;
    }

    .db-lead {
      font-size: 18px;
      font-weight: 600;
      line-height: 1.3;
      margin: 0;
      overflow-wrap: anywhere;
    }

    .db-facts {
      gap: 8px 16px;
    }

    @media (max-width: 480px) {
      .db-facts {
        grid-template-columns: minmax(0, 1fr);

        dd {
          margin-bottom: 6px;
        }
      }
    }

    .db-code {
      background: var(--vex-background-app-bar);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      line-height: 1.7;
      margin: 0;
      overflow-x: auto;
      padding: 12px 14px;
      white-space: pre;
    }

    .db-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .db-actions {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .db-target {
      align-items: flex-start;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 12px;

      mat-form-field {
        flex: 1 1 240px;
        max-width: 340px;
        min-width: 0;
      }
    }
  `
})
export class DatabaseStatusComponent implements OnInit {
  private readonly api = inject(DatabaseStatusService);
  private readonly clipboard = inject(Clipboard);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly formatBytes = formatBytes;
  protected readonly replicaTone = replicaTone;
  protected readonly remoteTone = remoteTone;
  protected readonly restoreTone = restoreTone;
  protected readonly toLocalInput = toLocalInput;

  readonly status = signal<DatabaseStatus | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly copied = signal(false);
  /** A write is running: the remote repository, or the restore request. */
  readonly busy = signal<'remote' | 'restore' | null>(null);
  /** Value of the date-time field of the restore (local time), as typed. */
  readonly targetInput = signal('');

  readonly archivingState = computed<ArchivingState | null>(() => {
    const status = this.status();
    return status ? archivingState(status.archiving, status.primary.archive_timeout) : null;
  });
  readonly archivingTone = computed(() => archivingTone(this.archivingState() ?? 'unavailable'));

  readonly remoteState = computed<RemoteState>(() => {
    const status = this.status();
    return status ? remoteState(status.remote, status.backups) : 'disabled';
  });
  /** The instants a restore can reach; null when there is none. */
  readonly window = computed<RestoreWindow | null>(() => {
    const status = this.status();
    return status ? restoreWindow(status) : null;
  });
  /** The instant chosen, as the API takes it. */
  readonly target = computed(() => fromLocalInput(this.targetInput()));
  readonly targetProblem = computed<TargetProblem | null>(() => {
    const window = this.window();
    return window ? targetProblem(this.target(), window) : 'missing';
  });
  /** The request the companion has not finished, if any. */
  readonly openRestore = computed<RestoreRequest | null>(
    () => this.status()?.restore_requests.items.find(isOpenRestore) ?? null
  );

  ngOnInit(): void {
    void this.load();

    const timer = setInterval(() => {
      // A reload still running (a replica that does not answer) is not doubled.
      if (!this.loading()) {
        void this.load();
      }
    }, DATABASE_REFRESH_MS);
    // The progress of a restore is followed more closely; the database
    // restarts meanwhile, so a reload that fails is simply tried again.
    const restoreTimer = setInterval(() => {
      if (this.openRestore() && !this.loading()) {
        void this.load();
      }
    }, DATABASE_RESTORE_POLL_MS);
    this.destroyRef.onDestroy(() => {
      clearInterval(timer);
      clearInterval(restoreTimer);
    });
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.status();
    this.error.set(error);
    // On failure the last known state stays on screen, under the alert.
    if (data) {
      this.status.set(data);
    }
    this.loading.set(false);
  }

  copy(command: string): void {
    this.copied.set(this.clipboard.copy(command));
  }

  /** The form of the remote repository; the dialog saves by itself. */
  async editRemote(remote: RemoteSettings): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<DatabaseRemoteDialogComponent, DatabaseRemoteDialogData, RemoteSettings>(DatabaseRemoteDialogComponent, {
          width: '720px',
          maxWidth: '95vw',
          disableClose: true,
          data: { remote }
        })
        .afterClosed()
    );
    if (saved) {
      this.applyRemote(saved, 'studio_database.remote.saved');
    }
  }

  /** Switches the remote repository on or off, its settings unchanged. */
  async setRemoteEnabled(remote: RemoteSettings, enabled: boolean): Promise<void> {
    this.busy.set('remote');
    const { data, error } = await this.api.saveRemote(remoteInput(remote, enabled));
    this.busy.set(null);
    if (error) {
      this.fail(error);
    } else if (data) {
      this.applyRemote(data, 'studio_database.remote.saved');
    }
  }

  async removeRemote(): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_database.remote.remove_confirm') }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set('remote');
    const { data, error } = await this.api.removeRemote();
    this.busy.set(null);
    if (error) {
      this.fail(error);
    } else if (data) {
      this.applyRemote(data, 'studio_database.remote.removed');
    }
  }

  /** The latest instant the archive reaches, as the field takes it. */
  useLatest(window: RestoreWindow): void {
    this.targetInput.set(toLocalInput(window.until));
  }

  /** Asks for the restore once the word was typed in the confirmation. */
  async askRestore(): Promise<void> {
    const target = this.target();
    if (target === null || this.targetProblem() !== null || this.openRestore() || this.busy()) {
      return;
    }
    const confirmed = await firstValueFrom(
      this.dialog
        .open<DatabaseRestoreDialogComponent, DatabaseRestoreDialogData, boolean>(DatabaseRestoreDialogComponent, {
          width: '520px',
          maxWidth: '95vw',
          data: { target }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set('restore');
    const { data, error } = await this.api.requestRestore(target);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    if (data) {
      // Shown at once; the polling then follows it.
      this.status.update((status) =>
        status
          ? {
              ...status,
              restore_requests: {
                ...status.restore_requests,
                items: [data, ...status.restore_requests.items.filter((item) => item.id !== data.id)].slice(0, 5)
              }
            }
          : status
      );
      this.targetInput.set('');
      this.notify('studio_database.pitr.requested');
    }
  }

  /** "12.0 s", "3 h 12 min", "5 d" (the letter of the day is translated). */
  protected seconds(value: number | null | undefined): string {
    return formatSeconds(value, this.translate.instant('studio_database.units.day'));
  }

  private applyRemote(remote: RemoteSettings, message: string): void {
    this.status.update((status) => (status ? { ...status, remote } : status));
    this.notify(message);
    void this.load();
  }

  private fail(error: OpsError): void {
    const detail = error.details ? Object.values(error.details)[0]?.[0] : null;
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_database.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${detail ?? error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }
}
