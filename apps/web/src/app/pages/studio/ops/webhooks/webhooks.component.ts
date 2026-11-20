import { UpperCasePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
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
import { OpsError, trackById } from '../ops-http';
import { WebhookDeliveriesDialogComponent } from './webhook-deliveries-dialog.component';
import { WebhookDialogComponent, WebhookDialogData } from './webhook-dialog.component';
import { Webhook, WebhookTable, WebhooksService } from './webhooks.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › webhooks (Supabase Database Webhooks,
 * https://supabase.com/docs/guides/database/webhooks): CRUD on /api/webhooks
 * (table, events, URL, secret shown once), delivery history with replay,
 * and a test delivery.
 */
@Component({
  selector: 'vex-studio-webhooks',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    UpperCasePipe,
    MatButtonModule,
    MatIconModule,
    MatProgressBarModule,
    MatSlideToggleModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './webhooks.component.html'
})
export class WebhooksComponent implements OnInit {
  private readonly webhooks = inject(WebhooksService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly columns = ['name', 'table', 'url', 'enabled', 'actions'];
  protected readonly trackById = trackById;

  readonly rows = signal<Webhook[]>([]);
  readonly tables = signal<WebhookTable[]>([]);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Id of the webhook a write is running on. */
  readonly busy = signal<number | null>(null);

  ngOnInit(): void {
    void this.loadTables();
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.webhooks.list();
    this.error.set(error);
    this.rows.set(data ?? []);
    this.loading.set(false);
  }

  async openEditor(webhook?: Webhook): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<WebhookDialogComponent, WebhookDialogData, Webhook>(WebhookDialogComponent, {
          width: '720px',
          // The secret step must be left with its button, not by a stray click.
          disableClose: true,
          data: { webhook, tables: this.tables() }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(webhook ? 'studio_ops.webhooks.updated' : 'studio_ops.webhooks.created');
      await this.load();
    }
  }

  openDeliveries(webhook: Webhook): void {
    this.dialog.open<WebhookDeliveriesDialogComponent, Webhook>(WebhookDeliveriesDialogComponent, {
      width: '900px',
      data: webhook
    });
  }

  async toggle(webhook: Webhook, enabled: boolean): Promise<void> {
    this.busy.set(webhook.id);
    const { data, error } = await this.webhooks.update(webhook.id, { enabled });
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', error);
    }
    // On failure the row is written back as it was, so the toggle snaps back.
    const next = data ?? { ...webhook };
    this.rows.update((rows) => rows.map((row) => (row.id === next.id ? next : row)));
  }

  /** Sends a sample payload now and says how the endpoint answered. */
  async sendTest(webhook: Webhook): Promise<void> {
    this.busy.set(webhook.id);
    const { data, error } = await this.webhooks.test(webhook.id);
    this.busy.set(null);

    if (error) {
      this.notify('studio_ops.common.error', error);
      return;
    }
    const key = data?.status === 'succeeded' ? 'studio_ops.webhooks.test_succeeded' : 'studio_ops.webhooks.test_failed';
    this.snackbar.open(
      this.translate.instant(key, { code: data?.response_status ?? '—', error: data?.error ?? '' }),
      undefined,
      { duration: 6000 }
    );
  }

  async remove(webhook: Webhook): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_ops.webhooks.delete_confirm', { name: webhook.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(webhook.id);
    const { error } = await this.webhooks.remove(webhook.id);
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', error);
      return;
    }
    this.notify('studio_ops.webhooks.deleted');
    await this.load();
  }

  private async loadTables(): Promise<void> {
    const { data } = await this.webhooks.tables();
    this.tables.set(data ?? []);
  }

  private notify(key: string, error?: OpsError): void {
    const message = this.translate.instant(key);
    this.snackbar.open(error ? `${message} ${error.message}` : message, undefined, { duration: 4000 });
  }
}
