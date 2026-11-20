import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { formatSeconds } from '../ops/database/database-status.service';
import { OpsError } from '../ops/ops-http';
import { ConnectionKillDialogComponent, ConnectionKillDialogData } from './connection-kill-dialog.component';
import {
  ConnectionAction,
  ConnectionItem,
  ConnectionsReport,
  ConnectionsService,
  SESSION_FILTERS,
  SessionFilter,
  shortQuery,
  stateTone,
  usageTone
} from './connections.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** The list reloads itself this often while the page is shown and the tab visible. */
export const CONNECTIONS_REFRESH_MS = 5_000;

/**
 * Studio › Connections: the sessions of the database (pg_stat_activity)
 * sorted by duration, with a summary bar, filters (all / active / idle in
 * transaction / blocked / by application) and, per row, "cancel the query"
 * and "terminate the connection" after a confirmation. The API decides what
 * may be stopped (`protected_reason`): the buttons of a protected row are
 * disabled with the reason.
 *
 * Reloaded every 5 seconds, but only while the browser tab is visible; the
 * timer is gone when the page is left, and a return to the tab reloads at once.
 */
@Component({
  selector: 'vex-studio-connections',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatProgressBarModule,
    MatSelectModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './connections.component.html',
  styles: `
    .cx-summary {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      padding: 0 24px;
    }

    @media (min-width: 720px) {
      .cx-summary {
        grid-template-columns: repeat(4, minmax(0, 1fr));
      }
    }

    @media (min-width: 1200px) {
      .cx-summary {
        grid-template-columns: repeat(8, minmax(0, 1fr));
      }
    }

    .cx-stat {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      display: flex;
      flex-direction: column;
      gap: 4px;
      min-width: 0;
      padding: 10px 14px;
    }

    .cx-stat__value {
      font-size: 18px;
      font-weight: 600;
    }

    .cx-bar {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;
      padding: 0 24px;

      mat-form-field {
        min-width: 200px;
      }
    }

    .cx-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .cx-query {
      display: block;
      max-width: 420px;
      overflow-wrap: anywhere;
      white-space: normal;
    }

    .cx-actions {
      display: flex;
      gap: 4px;
      white-space: nowrap;
    }
  `
})
export class ConnectionsComponent implements OnInit {
  private readonly api = inject(ConnectionsService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly filters = SESSION_FILTERS;
  protected readonly stateTone = stateTone;
  protected readonly usageTone = usageTone;
  protected readonly shortQuery = shortQuery;

  readonly report = signal<ConnectionsReport | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly filter = signal<SessionFilter>('all');
  readonly application = signal('');
  /** The pid an action is running on. */
  readonly busy = signal<number | null>(null);

  readonly items = computed(() => this.report()?.items ?? []);

  ngOnInit(): void {
    void this.load();

    const timer = setInterval(() => {
      // Nothing is asked of a hidden tab, nor while a reload is still running.
      if (!this.document.hidden && !this.loading()) {
        void this.load();
      }
    }, CONNECTIONS_REFRESH_MS);
    const onVisible = (): void => {
      if (!this.document.hidden && !this.loading()) {
        void this.load();
      }
    };
    this.document.addEventListener('visibilitychange', onVisible);
    this.destroyRef.onDestroy(() => {
      clearInterval(timer);
      this.document.removeEventListener('visibilitychange', onVisible);
    });
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list(this.filter(), this.application());
    this.error.set(error);
    // On failure the last list stays on screen, under the alert.
    if (data) {
      this.report.set(data);
    }
    this.loading.set(false);
  }

  setFilter(filter: SessionFilter): void {
    if (this.filter() !== filter) {
      this.filter.set(filter);
      void this.load();
    }
  }

  setApplication(application: string | null): void {
    this.application.set(application ?? '');
    void this.load();
  }

  /** Cancel the query or terminate the connection, once the confirmation says yes. */
  async kill(item: ConnectionItem, action: ConnectionAction): Promise<void> {
    if (item.protected_reason !== null || this.busy() !== null) {
      return;
    }
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConnectionKillDialogComponent, ConnectionKillDialogData, boolean>(ConnectionKillDialogComponent, {
          width: '560px',
          maxWidth: '95vw',
          data: { action, item }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }

    this.busy.set(item.pid);
    const { error } = await (action === 'cancel' ? this.api.cancel(item.pid) : this.api.terminate(item.pid));
    this.busy.set(null);
    if (error) {
      this.fail(error);
    } else {
      this.snackbar.open(this.translate.instant(`studio_connections.done_${action}`, { pid: item.pid }), undefined, {
        duration: 4000
      });
    }
    void this.load();
  }

  /** "12.0 s", "3 h 12 min", "5 d". */
  protected seconds(value: number | null | undefined): string {
    return formatSeconds(value, this.translate.instant('studio_database.units.day'));
  }

  protected waiting(item: ConnectionItem): string {
    return [item.wait_event_type, item.wait_event].filter(Boolean).join(': ');
  }

  private fail(error: OpsError): void {
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_database.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }
}
