import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { PageTab, PageTabsComponent } from 'src/app/shared/page-tabs/page-tabs.component';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import { AlertChannelDialogComponent, AlertChannelDialogData } from './alert-channel-dialog.component';
import { AlertRuleDialogComponent, AlertRuleDialogData } from './alert-rule-dialog.component';
import { AlertSilenceDialogComponent, AlertSilenceDialogData } from './alert-silence-dialog.component';
import {
  ALERT_SEVERITIES,
  AlertChannel,
  AlertEventFilters,
  AlertEventsPage,
  AlertEventType,
  AlertRule,
  AlertSeverity,
  AlertSilence,
  AlertsOverview,
  AlertsService,
  EVENT_TYPES,
  TestResult,
  conditionText,
  stateTone
} from './alerts.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** The screen reloads itself this often while shown and the tab visible. */
export const ALERTS_REFRESH_MS = 30_000;

/**
 * Studio › Alerts: rules (state, current value against the threshold, switch,
 * edit), channels (e-mail, webhook, SMS, in-app, with a test button), history
 * of the events and silences. A banner tells when something is firing. Secrets
 * of the channels are write-only: the API only says which ones are set.
 */
@Component({
  selector: 'vex-studio-alerts',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatProgressBarModule,
    MatSelectModule,
    MatSlideToggleModule,
    PageTabsComponent,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './alerts.component.html',
  styles: `
    /* The lists and the lead note: the card of the other screens. */
    .al-box,
    .al-lead {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      box-shadow: var(--vex-card-shadow, none);
      min-width: 0;
    }

    .al-box {
      overflow: hidden;
    }

    .al-lead {
      padding: 12px 16px;
    }

    .al-banner {
      margin: 0;
      padding: 0;
    }


    .al-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .al-filters {
      display: flex;
      flex-wrap: wrap;
      gap: 12px;
      padding: 12px 16px;
    }

    td {
      vertical-align: top;
    }
  `
})
export class AlertsComponent implements OnInit {
  private readonly api = inject(AlertsService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly stateTone = stateTone;
  protected readonly conditionText = conditionText;
  protected readonly severities = ALERT_SEVERITIES;
  protected readonly eventTypes = EVENT_TYPES;

  readonly overview = signal<AlertsOverview | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** The row a write is running for (`rule-1`, `channel-2`, `silence-3`). */
  readonly busy = signal<string | null>(null);
  readonly tests = signal<Record<number, TestResult>>({});
  /** Tabs of the page; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ['rules', 'channels', 'history', 'silences']);
  /** Position of the tab shown (the action of the header depends on it). */
  readonly tab = this.tabs.index;
  protected readonly pageTabs: PageTab[] = [
    { key: 'rules', label: 'studio_alerts.tabs.rules' },
    { key: 'channels', label: 'studio_alerts.tabs.channels' },
    { key: 'history', label: 'studio_alerts.tabs.history' },
    { key: 'silences', label: 'studio_alerts.tabs.silences' }
  ];

  readonly events = signal<AlertEventsPage | null>(null);
  readonly eventFilters = signal<AlertEventFilters>({ type: '', severity: '', rule_id: null, page: 1 });
  readonly eventsError = signal<OpsError | null>(null);

  readonly firing = computed(() => (this.overview()?.rules ?? []).filter((rule) => rule.status.display === 'firing'));

  ngOnInit(): void {
    void this.load();
    void this.loadEvents();

    const timer = setInterval(() => {
      if (!document.hidden && !this.loading() && this.busy() === null) {
        void this.load();
      }
    }, ALERTS_REFRESH_MS);
    this.destroyRef.onDestroy(() => clearInterval(timer));
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.error.set(error);
    if (data) {
      this.overview.set(data);
    }
    this.loading.set(false);
  }

  async loadEvents(): Promise<void> {
    const { data, error } = await this.api.events(this.eventFilters());
    this.eventsError.set(error);
    if (data) {
      this.events.set(data);
    }
  }

  setFilter(change: Partial<AlertEventFilters>): void {
    this.eventFilters.update((filters) => ({ ...filters, page: 1, ...change }));
    void this.loadEvents();
  }

  goToPage(page: number): void {
    this.eventFilters.update((filters) => ({ ...filters, page }));
    void this.loadEvents();
  }

  channelName(id: number): string {
    return this.overview()?.channels.find((channel) => channel.id === id)?.name ?? `#${id}`;
  }

  ruleName(id: number | null): string {
    return id === null ? this.translate.instant('studio_alerts.silences.all_rules') : (this.overview()?.rules.find((rule) => rule.id === id)?.name ?? `#${id}`);
  }

  async editRule(rule: AlertRule | null): Promise<void> {
    const overview = this.overview();
    if (!overview) {
      return;
    }
    const saved = await firstValueFrom(
      this.dialog
        .open<AlertRuleDialogComponent, AlertRuleDialogData, AlertRule>(AlertRuleDialogComponent, {
          width: '760px',
          maxWidth: '95vw',
          disableClose: true,
          data: { rule, metrics: overview.meta.metrics, channels: overview.channels }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(rule ? 'studio_alerts.rules.saved' : 'studio_alerts.rules.created');
      void this.load();
    }
  }

  async setRuleEnabled(rule: AlertRule, change: MatSlideToggleChange): Promise<void> {
    this.busy.set(`rule-${rule.id}`);
    const { data, error } = await this.api.updateRule(rule.id, { enabled: change.checked });
    this.busy.set(null);
    if (error) {
      this.fail(error);
      change.source.checked = rule.enabled;
    } else if (data) {
      this.notify(change.checked ? 'studio_alerts.rules.switched_on' : 'studio_alerts.rules.switched_off');
      void this.load();
    }
  }

  async removeRule(rule: AlertRule): Promise<void> {
    if (!(await this.confirm('studio_alerts.rules.delete_confirm', rule.name))) {
      return;
    }
    await this.write(`rule-${rule.id}`, this.api.removeRule(rule.id), 'studio_alerts.rules.deleted');
  }

  async editChannel(channel: AlertChannel | null): Promise<void> {
    const overview = this.overview();
    if (!overview) {
      return;
    }
    const saved = await firstValueFrom(
      this.dialog
        .open<AlertChannelDialogComponent, AlertChannelDialogData, AlertChannel>(AlertChannelDialogComponent, {
          width: '720px',
          maxWidth: '95vw',
          disableClose: true,
          data: { channel }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(channel ? 'studio_alerts.channels.saved' : 'studio_alerts.channels.created');
      void this.load();
    }
  }

  async setChannelEnabled(channel: AlertChannel, change: MatSlideToggleChange): Promise<void> {
    this.busy.set(`channel-${channel.id}`);
    const { data, error } = await this.api.updateChannel(channel.id, { enabled: change.checked });
    this.busy.set(null);
    if (error) {
      this.fail(error);
      change.source.checked = channel.enabled;
    } else if (data) {
      void this.load();
    }
  }

  async testChannel(channel: AlertChannel): Promise<void> {
    this.busy.set(`channel-${channel.id}`);
    const { data, error } = await this.api.testChannel(channel.id);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    if (data) {
      this.tests.update((results) => ({ ...results, [channel.id]: data }));
      this.notify(data.ok ? 'studio_alerts.channels.test_ok' : 'studio_alerts.channels.test_failed');
    }
  }

  async removeChannel(channel: AlertChannel): Promise<void> {
    if (!(await this.confirm('studio_alerts.channels.delete_confirm', channel.name))) {
      return;
    }
    await this.write(`channel-${channel.id}`, this.api.removeChannel(channel.id), 'studio_alerts.channels.deleted');
  }

  async addSilence(rule: AlertRule | null = null): Promise<void> {
    const overview = this.overview();
    if (!overview) {
      return;
    }
    const saved = await firstValueFrom(
      this.dialog
        .open<AlertSilenceDialogComponent, AlertSilenceDialogData, AlertSilence>(AlertSilenceDialogComponent, {
          width: '520px',
          maxWidth: '95vw',
          disableClose: true,
          data: { rules: overview.rules, ruleId: rule?.id ?? null }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify('studio_alerts.silences.created');
      void this.load();
    }
  }

  async endSilence(silence: AlertSilence): Promise<void> {
    await this.write(`silence-${silence.id}`, this.api.removeSilence(silence.id), 'studio_alerts.silences.ended');
  }

  protected severityOf(value: AlertSeverity): string {
    return value === 'critical' ? 'sp-pill--danger' : '';
  }

  protected eventTone(type: AlertEventType): string {
    return type === 'fired' || type === 'notify_failed' ? 'sp-pill--danger' : type === 'resolved' ? 'sp-pill--ok' : '';
  }

  private async confirm(key: string, name: string): Promise<boolean> {
    return !!(await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant(key, { name }) }
        })
        .afterClosed()
    ));
  }

  private async write(busy: string, call: Promise<{ error: OpsError | null }>, done: string): Promise<void> {
    this.busy.set(busy);
    const { error } = await call;
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    this.notify(done);
    void this.load();
  }

  private fail(error: OpsError): void {
    const detail = error.details ? Object.values(error.details)[0]?.[0] : null;
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_alerts.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${detail ?? error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }
}
