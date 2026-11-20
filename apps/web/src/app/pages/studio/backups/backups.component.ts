import { DOCUMENT, DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { BackupService } from 'src/app/services/BackupService';
import { BackupComponent } from '../../backup/backup.component';
import { OpsError } from '../ops/ops-http';
import { formatBytes } from '../storage/file-size.pipe';
import { BackupArchive, BackupArchivesService, BackupOverview } from './backup-archives.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › backups: the archives of the backup disk (download through a
 * temporary signed link), run a backup now (the former settings card, with
 * its live status), the schedule and the retention read from the config,
 * and how to restore. Restoring is a console operation, never the browser.
 */
@Component({
  selector: 'vex-studio-backups',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,DatePipe, MatButtonModule, MatProgressBarModule, TranslateModule, BackupComponent],
  templateUrl: './backups.component.html'
})
export class BackupsComponent implements OnInit {
  private readonly archivesApi = inject(BackupArchivesService);
  private readonly backup = inject(BackupService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly formatBytes = formatBytes;

  readonly overview = signal<BackupOverview | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Name of the archive a link is being asked for. */
  readonly busy = signal<string | null>(null);

  ngOnInit(): void {
    void this.load();

    // A backup that just finished wrote a new archive: list it.
    this.backup.uiState$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((state) => {
      if (state.status === 'completed') {
        void this.load();
      }
    });
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.archivesApi.overview();
    this.error.set(error);
    if (data) {
      this.overview.set(data);
    }
    this.loading.set(false);
  }

  async download(archive: BackupArchive): Promise<void> {
    this.busy.set(archive.name);
    const { data, error } = await this.archivesApi.link(archive.name);
    this.busy.set(null);
    if (error || !data) {
      const message = this.translate.instant('studio_backups.download_error');
      this.snackbar.open(error ? `${message} ${error.message}` : message, undefined, { duration: 4000 });
      return;
    }
    this.document.defaultView?.open(data.url, '_self');
  }
}
