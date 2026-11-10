import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MAT_DIALOG_DATA, MatDialog, MatDialogModule } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsDetailData, OpsDetailDialogComponent } from '../ops-detail-dialog.component';
import { OpsError, formatDuration, statusTone, trackById } from '../ops-http';
import { DELIVERY_STATUSES, DeliveryStatus, Webhook, WebhookDelivery, WebhooksService } from './webhooks.service';

/** What the detail dialog shows for one delivery attempt. */
export function deliveryDetail(delivery: WebhookDelivery): OpsDetailData {
  return {
    title: `#${delivery.id} · ${delivery.type} ${delivery.table}`,
    rows: [
      { label: 'studio_ops.common.date', value: delivery.created_at },
      { label: 'studio_ops.common.status', value: delivery.status },
      { label: 'studio_ops.webhooks.deliveries.code', value: delivery.response_status },
      { label: 'studio_ops.common.duration', value: formatDuration(delivery.duration_ms) },
      { label: 'studio_ops.webhooks.deliveries.attempt', value: delivery.attempt },
      { label: 'studio_ops.webhooks.deliveries.event_id', value: delivery.event_id }
    ],
    blocks: [
      { label: 'studio_ops.common.error_label', content: delivery.error },
      { label: 'studio_ops.webhooks.deliveries.payload', content: delivery.payload },
      { label: 'studio_ops.webhooks.deliveries.response_body', content: delivery.response_body }
    ]
  };
}

/**
 * Delivery history of one webhook: status, HTTP code, duration and attempt
 * of every delivery, its detail (payload, answer) and the replay.
 */
@Component({
  selector: 'vex-webhook-deliveries-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatButtonToggleModule,
    MatDialogModule,
    MatIconModule,
    MatPaginatorModule,
    MatProgressBarModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './webhook-deliveries-dialog.component.html'
})
export class WebhookDeliveriesDialogComponent implements OnInit {
  private readonly webhooks = inject(WebhooksService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  protected readonly webhook = inject<Webhook>(MAT_DIALOG_DATA);

  protected readonly columns = ['created_at', 'type', 'status', 'code', 'duration', 'attempt', 'actions'];
  protected readonly trackById = trackById;
  protected readonly statuses = DELIVERY_STATUSES;
  protected readonly perPage = 10;
  protected readonly statusTone = statusTone;
  protected readonly formatDuration = formatDuration;

  readonly rows = signal<WebhookDelivery[]>([]);
  readonly total = signal(0);
  readonly page = signal(1);
  readonly status = signal<DeliveryStatus | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Id of the delivery being replayed. */
  readonly replaying = signal<number | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.webhooks.deliveries(this.webhook.id, {
      status: this.status(),
      page: this.page(),
      per_page: this.perPage
    });
    this.error.set(error);
    this.rows.set(data?.items ?? []);
    this.total.set(data?.total ?? 0);
    this.loading.set(false);
  }

  setStatus(status: DeliveryStatus | null): void {
    this.status.set(status);
    this.page.set(1);
    void this.load();
  }

  onPage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    void this.load();
  }

  /** The listing has neither the payload nor the answer: the detail is fetched. */
  async openDetail(delivery: WebhookDelivery): Promise<void> {
    const { data } = await this.webhooks.delivery(this.webhook.id, delivery.id);
    this.dialog.open<OpsDetailDialogComponent, OpsDetailData>(OpsDetailDialogComponent, {
      width: '720px',
      data: deliveryDetail(data ?? delivery)
    });
  }

  async replay(delivery: WebhookDelivery): Promise<void> {
    if (this.replaying() !== null) {
      return;
    }
    this.replaying.set(delivery.id);
    const { data, error } = await this.webhooks.replay(this.webhook.id, delivery.id);
    this.replaying.set(null);

    const key = error
      ? 'studio_ops.common.error'
      : data?.status === 'failed'
        ? 'studio_ops.webhooks.deliveries.replay_failed'
        : 'studio_ops.webhooks.deliveries.replayed';
    this.snackbar.open(
      error ? `${this.translate.instant(key)} ${error.message}` : this.translate.instant(key),
      undefined,
      { duration: 4000 }
    );
    await this.load();
  }
}
