import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { PageTabsComponent, PageTab } from 'src/app/shared/page-tabs/page-tabs.component';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import {
  EMPTY_SMS_FILTERS,
  SMS_PURPOSES,
  SMS_STATUSES,
  SmsFilters,
  SmsMessagesPage,
  SmsOverview,
  SmsProviderStatus,
  SmsService,
  SmsTestResult,
  SmsWebhookResult,
  failureTone,
  smsStatusTone
} from './sms.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** The numbers an administrator may type: `+`, a country code and the number; spaces and dashes are tolerated. */
export const INTERNATIONAL_NUMBER = /^\+[1-9][\d\s().-]{6,20}$/;

export type ProviderHealth = 'ok' | 'warn' | 'down' | 'not_configured';

/**
 * Studio › SMS: the state of each provider (Android gateway, Twilio) with the
 * counts of the last 24 hours, the log of the messages with filters (status,
 * purpose, dates), a test message to a number typed here, and the
 * registration of the delivery reports on the gateway. Credentials and the
 * provider order are changed in Studio › Configuration. Numbers are shown
 * masked: the API never sends them whole.
 */
@Component({
  selector: 'vex-studio-sms',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    PageTabsComponent,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './sms.component.html',
  styles: `
    .sm-cards {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    }

    /* Provider cards and the info note: the card of the other screens (white,
       the theme's radius and shadow), as the payments providers. */
    .sm-card,
    .sm-info {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      box-shadow: var(--vex-card-shadow, none);
    }

    .sm-card {
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding: 14px 16px;
    }

    .sm-info {
      color: var(--vex-foreground-secondary-text);
      display: flex;
      flex-direction: column;
      font-size: 13px;
      gap: 4px;
      padding: 12px 16px;
    }

    .sm-card-title {
      margin: 0;
      padding: 14px 24px 0;
    }

    .sm-pager {
      justify-content: space-between;
    }

    .sm-card__head {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .sm-stats {
      display: grid;
      gap: 8px;
      grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    .sm-stat__value {
      font-size: 18px;
      font-weight: 600;
    }

    .sm-bar {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;

      mat-form-field {
        min-width: 160px;
      }
    }

    .sm-key {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      overflow-wrap: anywhere;
    }
  `
})
export class SmsComponent implements OnInit {
  private readonly api = inject(SmsService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly statuses = SMS_STATUSES;
  protected readonly purposes = SMS_PURPOSES;
  protected readonly statusTone = smsStatusTone;
  protected readonly failureTone = failureTone;

  /** Tabs of the page; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ['state', 'log', 'test']);
  protected readonly pageTabs: PageTab[] = [
    { key: 'state', label: 'studio_sms.tabs.state' },
    { key: 'log', label: 'studio_sms.tabs.log' },
    { key: 'test', label: 'studio_sms.tabs.test' }
  ]; 

  readonly overview = signal<SmsOverview | null>(null);
  readonly page = signal<SmsMessagesPage | null>(null);
  readonly filters = signal<SmsFilters>({ ...EMPTY_SMS_FILTERS });
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly logError = signal<OpsError | null>(null);

  readonly phone = signal('');
  readonly testing = signal(false);
  readonly testResult = signal<SmsTestResult | null>(null);
  readonly registering = signal(false);
  readonly webhookResult = signal<SmsWebhookResult | null>(null);
  /** The key the registration gives when the gateway could not take it: shown once. */
  readonly shownKey = signal<string | null>(null);

  readonly phoneValid = computed(() => INTERNATIONAL_NUMBER.test(this.phone().trim()));

  ngOnInit(): void {
    void this.load();
  }

  async load(fresh = false): Promise<void> {
    this.loading.set(true);
    const [overview] = await Promise.all([this.api.overview(fresh), this.loadLog()]);
    this.error.set(overview.error);
    // On failure the last state stays on screen, under the alert.
    if (overview.data) {
      this.overview.set(overview.data);
    }
    this.loading.set(false);
  }

  async loadLog(): Promise<void> {
    const { data, error } = await this.api.messages(this.filters());
    this.logError.set(error);
    if (data) {
      this.page.set(data);
    }
  }

  setFilter(changes: Partial<SmsFilters>): void {
    this.filters.update((current) => ({ ...current, ...changes, page: changes.page ?? 1 }));
    void this.loadLog();
  }

  resetFilters(): void {
    this.filters.set({ ...EMPTY_SMS_FILTERS });
    void this.loadLog();
  }

  setDate(field: 'from' | 'to', event: Event): void {
    this.setFilter({ [field]: (event.target as HTMLInputElement).value });
  }

  setPhone(event: Event): void {
    this.phone.set((event.target as HTMLInputElement).value);
  }

  goTo(page: number): void {
    this.setFilter({ page });
  }

  async sendTest(): Promise<void> {
    if (!this.phoneValid() || this.testing()) {
      return;
    }
    this.testing.set(true);
    this.testResult.set(null);
    const { data, error } = await this.api.sendTest(this.phone().trim());
    this.testing.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.testResult.set(data);
    void this.load(true);
  }

  async registerWebhook(rotate = false): Promise<void> {
    if (this.registering()) {
      return;
    }
    this.registering.set(true);
    const { data, error } = await this.api.registerWebhook(rotate);
    this.registering.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.webhookResult.set(data);
    this.shownKey.set(data?.signing_key ?? null);
    this.snackbar.open(this.translate.instant('studio_sms.webhook.done'), undefined, { duration: 4000 });
    void this.load(true);
  }

  dismissKey(): void {
    this.shownKey.set(null);
  }

  /** Whether a provider can send now. */
  health(provider: SmsProviderStatus): ProviderHealth {
    if (!provider.configured) {
      return 'not_configured';
    }
    if (provider.reachable === false || provider.authorized === false || provider.gateway_status === 'fail') {
      return 'down';
    }
    if (provider.device_online === false || provider.gateway_status === 'warn') {
      return 'warn';
    }
    return 'ok';
  }

  protected healthTone(provider: SmsProviderStatus): string {
    const state = this.health(provider);
    return state === 'ok' ? 'sp-pill--ok' : state === 'down' ? 'sp-pill--danger' : state === 'warn' ? 'sp-pill--warn' : '';
  }

  private fail(error: OpsError): void {
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_database.errors.reauthentication_required')
        : error.status === 429
          ? this.translate.instant('studio_sms.errors.throttled')
          : `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }
}
