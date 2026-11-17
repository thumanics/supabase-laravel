import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { formatBytes } from '../../storage/file-size.pipe';
import { OpsError } from '../ops-http';
import {
  ArchivingState,
  DatabaseStatus,
  DatabaseStatusService,
  archivingState,
  archivingTone,
  formatSeconds,
  replicaTone
} from './database-status.service';

/** The page reloads itself this often while it is shown. */
export const DATABASE_REFRESH_MS = 30_000;

/**
 * Studio › database: replica and restore to a point in time. A read-only
 * state of what PostgreSQL tells (settings, pg_stat_archiver,
 * pg_stat_replication, the read connection), reloaded every 30 seconds
 * until the page is left, and how to restore — a console operation, the
 * database being stopped, never the browser.
 */
@Component({
  selector: 'vex-studio-database-status',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatIconModule, MatProgressBarModule, MatTooltipModule, TranslateModule],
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
  `
})
export class DatabaseStatusComponent implements OnInit {
  private readonly api = inject(DatabaseStatusService);
  private readonly clipboard = inject(Clipboard);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly formatBytes = formatBytes;
  protected readonly replicaTone = replicaTone;

  readonly status = signal<DatabaseStatus | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly copied = signal(false);

  readonly archivingState = computed<ArchivingState | null>(() => {
    const status = this.status();
    return status ? archivingState(status.archiving, status.primary.archive_timeout) : null;
  });
  readonly archivingTone = computed(() => archivingTone(this.archivingState() ?? 'unavailable'));

  ngOnInit(): void {
    void this.load();

    const timer = setInterval(() => {
      // A reload still running (a replica that does not answer) is not doubled.
      if (!this.loading()) {
        void this.load();
      }
    }, DATABASE_REFRESH_MS);
    this.destroyRef.onDestroy(() => clearInterval(timer));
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

  /** "12.0 s", "3 h 12 min", "5 d" (the letter of the day is translated). */
  protected seconds(value: number | null | undefined): string {
    return formatSeconds(value, this.translate.instant('studio_database.units.day'));
  }
}
