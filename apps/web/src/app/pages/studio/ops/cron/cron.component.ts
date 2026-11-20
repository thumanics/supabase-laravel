import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError, statusTone, trackById } from '../ops-http';
import { CronJobDialogComponent, CronJobDialogData } from './cron-job-dialog.component';
import { CronRunsDialogComponent } from './cron-runs-dialog.component';
import { CronAllowList, CronJob, CronService } from './cron.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › scheduled tasks (Supabase Cron, https://supabase.com/docs/guides/cron):
 * the jobs of /api/cron/jobs (create, edit, enable, delete, run now), their
 * runs and the allow list of what may be scheduled.
 */
@Component({
  selector: 'vex-studio-cron',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatPaginatorModule,
    MatProgressBarModule,
    MatSelectModule,
    MatSlideToggleModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './cron.component.html'
})
export class CronComponent implements OnInit {
  private readonly cron = inject(CronService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly fb = inject(FormBuilder);

  protected readonly columns = ['name', 'schedule', 'target', 'active', 'last_status', 'next_run_at', 'actions'];
  protected readonly trackById = trackById;
  protected readonly statusTone = statusTone;

  readonly rows = signal<CronJob[]>([]);
  readonly total = signal(0);
  readonly page = signal(1);
  readonly perPage = signal(25);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly allowList = signal<CronAllowList>({ commands: [], jobs: [] });
  /** Id of the job a write is running on (its controls are disabled meanwhile). */
  readonly busy = signal<number | null>(null);

  readonly filters = this.fb.group({
    search: this.fb.control<string | null>(null),
    active: this.fb.control<boolean | null>(null)
  });

  /** Number of the last listing asked: an older answer that arrives late is dropped. */
  private request = 0;

  ngOnInit(): void {
    void this.loadAllowList();
    void this.load();
  }

  async load(): Promise<void> {
    const request = ++this.request;
    this.loading.set(true);
    const { search, active } = this.filters.getRawValue();
    const { data, error } = await this.cron.list({
      search: search?.trim() || null,
      active,
      page: this.page(),
      per_page: this.perPage()
    });
    if (request !== this.request) {
      // A newer listing (other source, filter or page) was asked meanwhile.
      return;
    }
    this.error.set(error);
    this.rows.set(data?.items ?? []);
    this.total.set(data?.total ?? 0);
    this.loading.set(false);
  }

  applyFilters(): void {
    this.page.set(1);
    void this.load();
  }

  onPage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    this.perPage.set(event.pageSize);
    void this.load();
  }

  async openEditor(job?: CronJob): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<CronJobDialogComponent, CronJobDialogData, CronJob>(CronJobDialogComponent, {
          width: '720px',
          data: { job, allowList: this.allowList() }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(job ? 'studio_ops.cron.updated' : 'studio_ops.cron.created');
      await this.load();
    }
  }

  openRuns(job: CronJob): void {
    this.dialog.open<CronRunsDialogComponent, CronJob>(CronRunsDialogComponent, { width: '860px', data: job });
  }

  async toggle(job: CronJob, active: boolean): Promise<void> {
    this.busy.set(job.id);
    const { data, error } = await this.cron.update(job.id, { active });
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', error);
    }
    // On failure the row is written back as it was, so the toggle snaps back.
    this.replace(data ?? { ...job });
  }

  async runNow(job: CronJob): Promise<void> {
    this.busy.set(job.id);
    const { error } = await this.cron.runNow(job.id);
    this.busy.set(null);
    this.notify(error ? 'studio_ops.common.error' : 'studio_ops.cron.queued', error ?? undefined);
  }

  async remove(job: CronJob): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_ops.cron.delete_confirm', { name: job.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(job.id);
    const { error } = await this.cron.remove(job.id);
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', error);
      return;
    }
    this.notify('studio_ops.cron.deleted');
    await this.load();
  }

  private async loadAllowList(): Promise<void> {
    const { data } = await this.cron.allowList();
    if (data) {
      this.allowList.set(data);
    }
  }

  private replace(job: CronJob): void {
    this.rows.update((rows) => rows.map((row) => (row.id === job.id ? job : row)));
  }

  private notify(key: string, error?: OpsError): void {
    const message = this.translate.instant(key);
    this.snackbar.open(error ? `${message} ${error.message}` : message, undefined, { duration: 4000 });
  }
}
