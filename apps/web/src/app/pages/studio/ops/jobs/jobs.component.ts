import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsDetailData, OpsDetailDialogComponent } from '../ops-detail-dialog.component';
import { OpsError, dayBoundary, formatDuration, shortClass, statusTone, trackById } from '../ops-http';
import { JOB_STATUSES, JobHistoryEntry, JobStatusName, JobsService } from './jobs.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › jobs: the history of every queued job (GET /api/admin/jobs)
 * filtered by queue, status, class and period, the detail of a job (error,
 * duration, attempts, payload summary), the retry of a failed one and a
 * link to the Horizon dashboard.
 */
@Component({
  selector: 'vex-studio-jobs',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    ReactiveFormsModule,
    MatButtonModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatPaginatorModule,
    MatProgressBarModule,
    MatSelectModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './jobs.component.html'
})
export class JobsComponent implements OnInit {
  private readonly jobs = inject(JobsService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly fb = inject(FormBuilder);

  protected readonly statuses = JOB_STATUSES;
  protected readonly columns = ['type', 'queue', 'status', 'attempts', 'duration', 'created_at', 'actions'];
  protected readonly trackById = trackById;
  protected readonly horizonUrl = this.jobs.horizonUrl;
  protected readonly statusTone = statusTone;
  protected readonly shortClass = shortClass;
  protected readonly formatDuration = formatDuration;

  readonly rows = signal<JobHistoryEntry[]>([]);
  readonly total = signal(0);
  readonly page = signal(1);
  readonly perPage = signal(25);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Id of the job being retried (its button is disabled meanwhile). */
  readonly retrying = signal<number | null>(null);

  readonly filters = this.fb.group({
    status: this.fb.control<JobStatusName | null>(null),
    queue: this.fb.control<string | null>(null),
    type: this.fb.control<string | null>(null),
    from: this.fb.control<unknown>(null),
    to: this.fb.control<unknown>(null)
  });

  /** Number of the last listing asked: an older answer that arrives late is dropped. */
  private request = 0;

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    const request = ++this.request;
    this.loading.set(true);
    const { status, queue, type, from, to } = this.filters.getRawValue();
    const { data, error } = await this.jobs.list({
      status,
      queue: queue?.trim(),
      type: type?.trim(),
      from: dayBoundary(from),
      to: dayBoundary(to, true),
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

  resetFilters(): void {
    this.filters.reset();
    this.applyFilters();
  }

  onPage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    this.perPage.set(event.pageSize);
    void this.load();
  }

  async openDetail(row: JobHistoryEntry): Promise<void> {
    // The row of the listing may be stale: the detail is read again (the row is the fallback).
    const job = (await this.jobs.get(row.id)).data ?? row;
    this.dialog.open<OpsDetailDialogComponent, OpsDetailData>(OpsDetailDialogComponent, {
      width: '720px',
      data: {
        title: `${shortClass(job.type)} #${job.id}`,
        rows: [
          { label: 'studio_ops.jobs.columns.type', value: job.type },
          { label: 'studio_ops.jobs.columns.status', value: job.status },
          { label: 'studio_ops.jobs.columns.queue', value: job.queue },
          { label: 'studio_ops.jobs.detail.connection', value: job.connection },
          { label: 'studio_ops.jobs.columns.attempts', value: job.attempts },
          { label: 'studio_ops.jobs.columns.duration', value: formatDuration(job.duration_ms) },
          { label: 'studio_ops.jobs.detail.started_at', value: job.started_at },
          { label: 'studio_ops.jobs.detail.finished_at', value: job.finished_at },
          { label: 'studio_ops.jobs.detail.uuid', value: job.uuid },
          { label: 'studio_ops.jobs.detail.owner', value: job.user ? `${job.user.name} <${job.user.email}>` : null }
        ],
        blocks: [
          { label: 'studio_ops.jobs.detail.error', content: job.error },
          { label: 'studio_ops.jobs.detail.payload', content: job.payload },
          { label: 'studio_ops.jobs.detail.output', content: job.output }
        ]
      }
    });
  }

  async retry(job: JobHistoryEntry): Promise<void> {
    if (job.status !== 'failed' || this.retrying() !== null) {
      return;
    }
    this.retrying.set(job.id);
    const { error } = await this.jobs.retry(job.id);
    this.retrying.set(null);

    if (error) {
      const key = error.status === 409 ? 'studio_ops.jobs.retry_conflict' : 'studio_ops.common.error';
      this.snackbar.open(this.translate.instant(key), undefined, { duration: 5000 });
      return;
    }
    this.snackbar.open(this.translate.instant('studio_ops.jobs.retried'), undefined, { duration: 4000 });
    await this.load();
  }
}
