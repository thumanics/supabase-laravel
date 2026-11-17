import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, output, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops-http';
import { DatabaseRemoteDialogComponent, DatabaseRemoteDialogData } from './database-remote-dialog.component';
import { DatabaseStatusService, RemoteStorage, RemoteStorages, remoteTone } from './database-status.service';

/** The list reloads itself this often while the tab is shown. */
export const REMOTES_REFRESH_MS = 30_000;

/** And this often while the backup service has not answered for a storage. */
export const REMOTES_PENDING_POLL_MS = 5_000;

/**
 * Studio › database › remote storage: the S3-compatible storages the
 * backups are also sent to, each one more repository of the backup service
 * of the database stack. Adding, changing, switching off and removing only
 * write rows that service picks up; it writes the state of each storage
 * back, which is why the list is reloaded — every 30 seconds, and every few
 * seconds while a storage is still `pending`.
 */
@Component({
  selector: 'vex-studio-database-remotes',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatIconModule,
    MatProgressBarModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './database-remotes.component.html',
  styles: `
    :host {
      display: flex;
      flex-direction: column;
      gap: 16px;
      min-width: 0;
    }

    .dbr-bar {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;
    }

    .dbr-lead {
      flex: 1 1 320px;
      min-width: 0;
    }

    .dbr-box {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      min-width: 0;
      overflow: hidden;
    }

    .dbr-empty {
      display: flex;
      flex-direction: column;
      gap: 6px;
      padding: 24px 20px;
    }

    .dbr-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .dbr-code {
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

    .dbr-state {
      max-width: 360px;
      min-width: 160px;
    }

    td {
      vertical-align: top;
    }
  `
})
export class DatabaseRemotesComponent implements OnInit {
  private readonly api = inject(DatabaseStatusService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly remoteTone = remoteTone;

  /** A storage was added, changed or removed: the overview has to count again. */
  readonly changed = output<void>();

  readonly remotes = signal<RemoteStorages | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** The storage a write is running for. */
  readonly busy = signal<number | null>(null);

  /** The backup service has not answered for one of them yet. */
  readonly waiting = computed(() => (this.remotes()?.items ?? []).some((remote) => remote.state === 'pending'));
  /** No repository is left for another storage. */
  readonly full = computed(() => {
    const remotes = this.remotes();
    return remotes !== null && remotes.items.length >= remotes.max;
  });

  ngOnInit(): void {
    void this.load();

    const timer = setInterval(() => {
      if (!this.loading()) {
        void this.load();
      }
    }, REMOTES_REFRESH_MS);
    // A storage just saved turns `ok` or `error` within about a minute.
    const pendingTimer = setInterval(() => {
      if (this.waiting() && !this.loading()) {
        void this.load();
      }
    }, REMOTES_PENDING_POLL_MS);
    this.destroyRef.onDestroy(() => {
      clearInterval(timer);
      clearInterval(pendingTimer);
    });
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.remotes();
    this.error.set(error);
    // On failure the last known list stays on screen, under the alert.
    if (data) {
      this.remotes.set(data);
    }
    this.loading.set(false);
  }

  /** The form of a new storage (`null`) or of a stored one; the dialog saves by itself. */
  async edit(remote: RemoteStorage | null): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<DatabaseRemoteDialogComponent, DatabaseRemoteDialogData, RemoteStorage>(DatabaseRemoteDialogComponent, {
          width: '720px',
          maxWidth: '95vw',
          disableClose: true,
          data: { remote }
        })
        .afterClosed()
    );
    if (saved) {
      this.apply(saved, remote ? 'studio_database.remotes.saved' : 'studio_database.remotes.created');
    }
  }

  /** Switches a storage on or off, its settings unchanged. */
  async setEnabled(remote: RemoteStorage, change: MatSlideToggleChange): Promise<void> {
    const enabled = change.checked;
    this.busy.set(remote.id);
    const { data, error } = await this.api.updateRemote(remote.id, { enabled });
    this.busy.set(null);
    if (error) {
      this.fail(error);
      // The switch goes back to what is stored.
      change.source.checked = remote.enabled;
    } else if (data) {
      this.apply(data, enabled ? 'studio_database.remotes.switched_on' : 'studio_database.remotes.switched_off');
    }
  }

  async remove(remote: RemoteStorage): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_database.remotes.delete_confirm', { name: remote.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(remote.id);
    const { error } = await this.api.deleteRemote(remote.id);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    this.remotes.update((remotes) =>
      remotes ? { ...remotes, items: remotes.items.filter((item) => item.id !== remote.id) } : remotes
    );
    this.notify('studio_database.remotes.deleted');
    this.changed.emit();
    void this.load();
  }

  /** Shown at once, in the order of the repositories; the polling then follows its state. */
  private apply(saved: RemoteStorage, message: string): void {
    this.remotes.update((remotes) =>
      remotes
        ? {
            ...remotes,
            items: [...remotes.items.filter((item) => item.id !== saved.id), saved].sort((a, b) => a.repo_key - b.repo_key)
          }
        : remotes
    );
    this.notify(message);
    this.changed.emit();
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
