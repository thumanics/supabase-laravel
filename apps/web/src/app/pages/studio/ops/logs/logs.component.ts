import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';
import { CronJobRun, CronService } from '../cron/cron.service';
import { OpsDetailData, OpsDetailDialogComponent } from '../ops-detail-dialog.component';
import { OpsError, dayBoundary, formatDuration, statusTone, trackById } from '../ops-http';
import { WebhookDelivery, WebhooksService } from '../webhooks/webhooks.service';
import {
  ActivityLogRow,
  LOG_SOURCES,
  LOG_STATUSES,
  LogEntry,
  LogSource,
  LogUser,
  LogsService
} from './logs.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

interface ParentOption {
  id: number;
  label: string;
}

/**
 * Studio › journal: one table over the three journals of the platform (the
 * activity log, the deliveries of a webhook, the runs of a scheduled job)
 * with the same filters (period, user, type, status) and a detail dialog.
 */
@Component({
  selector: 'vex-studio-logs',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    ReactiveFormsModule,
    MatButtonModule,
    MatButtonToggleModule,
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
  templateUrl: './logs.component.html'
})
export class LogsComponent implements OnInit {
  private readonly logs = inject(LogsService);
  private readonly webhooks = inject(WebhooksService);
  private readonly cron = inject(CronService);
  private readonly dialog = inject(MatDialog);
  private readonly fb = inject(FormBuilder);

  protected readonly sources = LOG_SOURCES;
  protected readonly columns = ['at', 'title', 'status', 'actor', 'duration', 'actions'];
  protected readonly trackById = trackById;
  protected readonly statusTone = statusTone;
  protected readonly formatDuration = formatDuration;

  readonly source = signal<LogSource>('activity');
  readonly rows = signal<LogEntry[]>([]);
  readonly total = signal(0);
  readonly page = signal(1);
  readonly perPage = signal(25);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);

  readonly users = signal<LogUser[]>([]);
  readonly webhookOptions = signal<ParentOption[]>([]);
  readonly cronOptions = signal<ParentOption[]>([]);

  /** Webhooks or scheduled jobs to pick the history of (none for the activity log). */
  readonly parents = computed<ParentOption[]>(() => {
    switch (this.source()) {
      case 'webhook':
        return this.webhookOptions();
      case 'cron':
        return this.cronOptions();
      default:
        return [];
    }
  });
  readonly statuses = computed(() => LOG_STATUSES[this.source()]);

  readonly filters = this.fb.group({
    parentId: this.fb.control<number | null>(null),
    userId: this.fb.control<number | null>(null),
    status: this.fb.control<string | null>(null),
    search: this.fb.control<string | null>(null),
    from: this.fb.control<unknown>(null),
    to: this.fb.control<unknown>(null)
  });

  /** Number of the last listing asked: an older answer that arrives late is dropped. */
  private request = 0;

  ngOnInit(): void {
    void this.loadOptions();
    void this.load();
  }

  async setSource(source: LogSource): Promise<void> {
    if (source === this.source()) {
      return;
    }
    this.source.set(source);
    // Statuses, users and parents do not carry over from one journal to another.
    this.filters.patchValue({
      parentId: this.parents()[0]?.id ?? null,
      userId: null,
      status: null,
      search: null
    });
    this.page.set(1);
    await this.load();
  }

  async load(): Promise<void> {
    const request = ++this.request;
    this.loading.set(true);
    const { parentId, userId, status, search, from, to } = this.filters.getRawValue();
    const { data, error } = await this.logs.list({
      source: this.source(),
      parentId,
      userId,
      status: status?.trim() || null,
      search: search?.trim() || null,
      from: dayBoundary(from),
      to: dayBoundary(to, true),
      page: this.page(),
      perPage: this.perPage()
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
    this.filters.reset({ parentId: this.filters.controls.parentId.value });
    this.applyFilters();
  }

  onPage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    this.perPage.set(event.pageSize);
    void this.load();
  }

  async openDetail(entry: LogEntry): Promise<void> {
    let data = detailOf(entry);

    // The listing of the deliveries carries neither the payload nor the answer.
    if (entry.source === 'webhook') {
      const delivery = entry.raw as WebhookDelivery;
      const full = await this.webhooks.delivery(delivery.webhook_id, delivery.id);
      if (full.data) {
        data = detailOf({ ...entry, raw: full.data });
      }
    }

    this.dialog.open<OpsDetailDialogComponent, OpsDetailData>(OpsDetailDialogComponent, { width: '720px', data });
  }

  private async loadOptions(): Promise<void> {
    const [users, webhooks, jobs] = await Promise.all([
      this.logs.users(),
      this.webhooks.list(),
      this.cron.list({ per_page: 100 })
    ]);
    this.users.set(users.data ?? []);
    this.webhookOptions.set((webhooks.data ?? []).map((hook) => ({ id: hook.id, label: hook.name })));
    this.cronOptions.set((jobs.data?.items ?? []).map((job) => ({ id: job.id, label: job.name })));
  }
}

/** What the detail dialog shows for a line of each journal. */
export function detailOf(entry: LogEntry): OpsDetailData {
  const common = [
    { label: 'studio_ops.common.date', value: entry.at },
    { label: 'studio_ops.common.status', value: entry.status }
  ];

  switch (entry.source) {
    case 'activity': {
      const row = entry.raw as ActivityLogRow;
      return {
        title: `#${row.id} · ${row.description}`,
        rows: [
          ...common,
          { label: 'studio_ops.logs.columns.actor', value: row.causer_type },
          { label: 'studio_ops.logs.detail.subject', value: row.subject_type ? `${row.subject_type} #${row.subject_id}` : null },
          { label: 'studio_ops.logs.detail.log_name', value: row.log_name }
        ],
        blocks: [{ label: 'studio_ops.logs.detail.properties', content: row.properties }]
      };
    }
    case 'webhook': {
      const row = entry.raw as WebhookDelivery;
      return {
        title: `#${row.id} · ${row.type} ${row.table}`,
        rows: [
          ...common,
          { label: 'studio_ops.webhooks.deliveries.code', value: row.response_status },
          { label: 'studio_ops.common.duration', value: formatDuration(row.duration_ms) },
          { label: 'studio_ops.webhooks.deliveries.attempt', value: row.attempt },
          { label: 'studio_ops.webhooks.deliveries.event_id', value: row.event_id }
        ],
        blocks: [
          { label: 'studio_ops.common.error_label', content: row.error },
          { label: 'studio_ops.webhooks.deliveries.payload', content: row.payload },
          { label: 'studio_ops.webhooks.deliveries.response_body', content: row.response_body }
        ]
      };
    }
    case 'cron': {
      const row = entry.raw as CronJobRun;
      return {
        title: `#${row.id} · ${row.trigger}`,
        rows: [
          ...common,
          { label: 'studio_ops.common.duration', value: formatDuration(row.duration_ms) },
          { label: 'studio_ops.cron.runs.exit_code', value: row.exit_code },
          { label: 'studio_ops.cron.runs.finished_at', value: row.finished_at }
        ],
        blocks: [
          { label: 'studio_ops.common.error_label', content: row.error },
          { label: 'studio_ops.cron.runs.output', content: row.output }
        ]
      };
    }
  }
}
