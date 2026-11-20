import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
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
} from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import { LogDrainDialogComponent, LogDrainDialogData } from './log-drain-dialog.component';
import { LogDrain, LogDrainsList, LogDrainsService, TestResult, drainTarget, drainTone } from './log-drains.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** The list reloads itself this often while the page is shown and the tab visible. */
export const LOG_DRAINS_REFRESH_MS = 30_000;

/**
 * Studio › Log drains: the destinations the application logs, the activity
 * log and the sign-in audit trail are exported to (HTTP JSON, Grafana Loki,
 * Sentry, S3 files). Per drain: its state (last delivery, last error,
 * backlog), a switch, "send a test event" (the result stays under the row),
 * change and delete (after a confirmation). Secrets are write-only: the API
 * only says which ones are set.
 */
@Component({
  selector: 'vex-studio-log-drains',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    MatButtonModule,
    MatIconModule,
    MatProgressBarModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './log-drains.component.html',
  styles: `
    .ld-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .ld-lead {
      padding: 0 24px;
    }

    .ld-box {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      margin: 0 24px;
      min-width: 0;
      overflow: hidden;
    }

    .ld-status {
      max-width: 360px;
      min-width: 180px;
    }

    td {
      vertical-align: top;
    }
  `
})
export class LogDrainsComponent implements OnInit {
  private readonly api = inject(LogDrainsService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly drainTone = drainTone;
  protected readonly drainTarget = drainTarget;

  readonly list = signal<LogDrainsList | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** The drain a write is running for. */
  readonly busy = signal<number | null>(null);
  /** The result of the last test event, per drain, until the page is left. */
  readonly tests = signal<Record<number, TestResult>>({});

  ngOnInit(): void {
    void this.load();

    const timer = setInterval(() => {
      if (!document.hidden && !this.loading() && this.busy() === null) {
        void this.load();
      }
    }, LOG_DRAINS_REFRESH_MS);
    this.destroyRef.onDestroy(() => clearInterval(timer));
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list();
    this.error.set(error);
    // On failure the last list stays on screen, under the alert.
    if (data) {
      this.list.set(data);
    }
    this.loading.set(false);
  }

  /** The form of a new drain (`null`) or of a stored one; the dialog saves by itself. */
  async edit(drain: LogDrain | null): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<LogDrainDialogComponent, LogDrainDialogData, LogDrain>(LogDrainDialogComponent, {
          width: '720px',
          maxWidth: '95vw',
          disableClose: true,
          data: { drain }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(drain ? 'studio_log_drains.saved' : 'studio_log_drains.created');
      void this.load();
    }
  }

  /** Switches a drain on or off, its settings unchanged. */
  async setEnabled(drain: LogDrain, change: MatSlideToggleChange): Promise<void> {
    const enabled = change.checked;
    this.busy.set(drain.id);
    const { data, error } = await this.api.update(drain.id, { enabled });
    this.busy.set(null);
    if (error) {
      this.fail(error);
      // The switch goes back to what is stored.
      change.source.checked = drain.enabled;
    } else if (data) {
      this.notify(enabled ? 'studio_log_drains.switched_on' : 'studio_log_drains.switched_off');
      void this.load();
    }
  }

  /** Sends one test event to the stored destination and shows what came back. */
  async test(drain: LogDrain): Promise<void> {
    this.busy.set(drain.id);
    const { data, error } = await this.api.test(drain.id);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    if (data) {
      this.tests.update((results) => ({ ...results, [drain.id]: data }));
      this.notify(data.ok ? 'studio_log_drains.test_ok' : 'studio_log_drains.test_failed');
    }
  }

  async remove(drain: LogDrain): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_log_drains.delete_confirm', { name: drain.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(drain.id);
    const { error } = await this.api.remove(drain.id);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    this.list.update((list) => (list ? { ...list, items: list.items.filter((item) => item.id !== drain.id) } : list));
    this.notify('studio_log_drains.deleted');
    void this.load();
  }

  private fail(error: OpsError): void {
    const detail = error.details ? Object.values(error.details)[0]?.[0] : null;
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_log_drains.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${detail ?? error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }
}
