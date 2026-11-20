import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, LOCALE_ID, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DATE_FORMATS, MatDateFormats } from '@angular/material/core';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { PageTabsComponent, PageTab } from 'src/app/shared/page-tabs/page-tabs.component';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { OpsError } from '../ops/ops-http';
import {
  CollectedTotals,
  EMPTY_PAYMENT_FILTERS,
  PAYMENT_PROVIDERS,
  PAYMENT_STATUSES,
  PaymentDetail,
  PaymentFilters,
  PaymentProviderCard,
  PaymentProviderName,
  PaymentsOverview,
  PaymentsPage,
  PaymentsService,
  formatAmount,
  paymentTone,
  relativeTime,
  successTone,
  toIsoDay
} from './payments.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * The date shown in the range picker, as the rest of the app writes it
 * (LanguageService): day first in French and Portuguese, month first in
 * English. The default format of the Moment adapter is the English one
 * whatever the language, hence "mm/dd/yyyy" in a French screen.
 */
export function paymentDateFormats(): MatDateFormats {
  const language = inject(TranslateService).currentLang;
  const dateInput = language === 'fr' || language === 'pt' ? 'DD/MM/YYYY' : language === 'en' ? 'MM/DD/YYYY' : 'YYYY-MM-DD';
  return {
    parse: { dateInput },
    display: { dateInput, monthYearLabel: 'MMM YYYY', dateA11yLabel: 'LL', monthYearA11yLabel: 'MMMM YYYY' }
  };
}

/**
 * Studio › Paiements, in tabs (`?tab=`): the overview (KPI tiles of the last 24
 * hours, then one card per provider: mode, configured or not, last webhook,
 * counts, the webhook URL to copy), the payments (one filter row: status,
 * provider, date range, amounts under "more filters"; a dense table) and a test
 * payment in test mode only. A row opens a drawer with the event timeline of
 * the payment ("refresh status", and "refund" for Wave, behind the
 * reauthentication). Credentials, modes and limits are set in Studio ›
 * Configuration. The API never sends a token or a whole number.
 */
@Component({
  selector: 'vex-studio-payments',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    MatButtonModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    PageTabsComponent,
    ReactiveFormsModule,
    RouterLink,
    TranslateModule
  ],
  providers: [{ provide: MAT_DATE_FORMATS, useFactory: paymentDateFormats }],
  templateUrl: './payments.component.html',
  styles: `
    .pm-kpis {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    }

    /* Tiles and provider cards: the card of the other screens (white, the
       theme's radius and shadow), not an outline on the page background. */
    .pm-kpi,
    .pm-card {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      box-shadow: var(--vex-card-shadow, none);
    }

    .pm-kpi {
      display: flex;
      flex-direction: column;
      gap: 2px;
      padding: 12px 16px;
    }

    .pm-kpi__value {
      font-size: 20px;
      font-variant-numeric: tabular-nums;
      font-weight: 600;
      line-height: 1.3;
    }

    .pm-cards {
      display: grid;
      gap: 12px;
      grid-template-columns: minmax(0, 1fr);

      @media (min-width: 768px) {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }

      @media (min-width: 1280px) {
        grid-template-columns: repeat(3, minmax(0, 1fr));
      }
    }

    .pm-card {
      display: flex;
      flex-direction: column;
      gap: 10px;
      min-width: 0;
      padding: 14px 16px;
    }

    .pm-card__head {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .pm-link {
      text-decoration: none;
    }

    .pm-chips {
      display: flex;
      flex-wrap: wrap;
      gap: 4px;
    }

    .pm-chip {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 4px;
      font-size: 11px;
      font-weight: 500;
      padding: 1px 6px;
    }

    .pm-copy {
      align-items: center;
      background: var(--vex-background-hover);
      border-radius: 6px;
      display: flex;
      gap: 4px;
      margin-top: 4px;
      padding: 2px 4px 2px 10px;
    }

    .pm-copy code {
      flex: 1 1 auto;
      font-size: 12px;
      min-width: 0;
    }

    .pm-bar {
      gap: 8px 12px;

      .pm-field {
        min-width: 150px;
      }

      .pm-field--range {
        min-width: 260px;
      }
    }

    .pm-pager {
      border-bottom: 0;
      justify-content: flex-end;
    }

    .pm-num {
      font-variant-numeric: tabular-nums;
    }

    .pm-empty {
      align-items: center;
      color: var(--vex-foreground-secondary-text);
      display: flex;
      flex-direction: column;
      gap: 6px;
      padding: 48px 24px;
      text-align: center;

      mat-icon {
        font-size: 48px;
        height: 48px;
        opacity: 0.5;
        width: 48px;
      }
    }

    .pm-empty__title {
      color: var(--vex-foreground-text);
      font-weight: 500;
      margin: 0;
    }

    .pm-drawer {
      background: var(--vex-background-card, #fff);
      border-left: 1px solid var(--vex-foreground-divider);
      bottom: 0;
      display: flex;
      flex-direction: column;
      gap: 12px;
      max-width: 100vw;
      overflow-y: auto;
      padding: 20px;
      position: fixed;
      right: 0;
      top: 0;
      width: 440px;
      z-index: 20;
    }

    .pm-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      overflow-wrap: anywhere;
    }
  `
})
export class PaymentsComponent implements OnInit {
  private readonly api = inject(PaymentsService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly clipboard = inject(Clipboard);
  private readonly locale = inject(LOCALE_ID);

  protected readonly statuses = PAYMENT_STATUSES;
  protected readonly providers = PAYMENT_PROVIDERS;
  protected readonly statusTone = paymentTone;
  protected readonly successTone = successTone;

  readonly overview = signal<PaymentsOverview | null>(null);
  readonly page = signal<PaymentsPage | null>(null);
  readonly filters = signal<PaymentFilters>({ ...EMPTY_PAYMENT_FILTERS });
  /** The date range of the filter row (a Date, or a Moment with the Moment adapter). */
  readonly range = new FormGroup({ start: new FormControl<unknown>(null), end: new FormControl<unknown>(null) });
  /** The amount filters sit under "more filters". */
  readonly moreFilters = signal(false);
  /** Succeeded payments of the last 24 hours, added up per currency. */
  readonly collected = signal<CollectedTotals | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly logError = signal<OpsError | null>(null);

  readonly selected = signal<PaymentDetail | null>(null);
  readonly busy = signal(false);

  readonly testProvider = signal<PaymentProviderName>('wave');
  readonly testAmount = signal('');
  readonly testCurrency = signal('XOF');
  readonly testPhone = signal('');
  readonly testing = signal(false);

  /** Providers in test mode that can take a test payment. */
  readonly testable = computed(() => (this.overview()?.providers ?? []).filter((card) => card.mode === 'test' && card.enabled && card.configured));
  readonly testCard = computed(() => this.testable().find((card) => card.provider === this.testProvider()) ?? null);
  readonly testValid = computed(() => {
    const amount = Number(this.testAmount());
    const card = this.testCard();
    return card !== null && Number.isFinite(amount) && amount > 0 && (!card.requires_phone || this.testPhone().trim().length >= 8);
  });

  /** Tabs shown; the active one lives in the URL (`?tab=`). The test one exists in test mode only. */
  readonly tabIds = computed(() => ['overview', 'payments', ...(this.testable().length > 0 ? ['test'] : [])]);
  readonly tabs = tabQuery(() => this.tabIds());
  readonly pageTabs = computed<PageTab[]>(() => this.tabIds().map((key) => ({ key, label: 'studio_payments.tabs.' + key })));

  /** The tiles of the overview, added up over the providers. */
  readonly kpis = computed(() => {
    const cards = this.overview()?.providers ?? [];
    const count = cards.reduce((sum, card) => sum + card.count_24h, 0);
    const pending = cards.reduce((sum, card) => sum + card.pending_24h, 0);
    let ended = 0;
    let won = 0;
    for (const card of cards) {
      const done = Math.max(0, card.count_24h - card.pending_24h);
      ended += done;
      won += card.success_rate_24h === null ? 0 : (card.success_rate_24h * done) / 100;
    }
    return { count, pending, rate: ended > 0 ? Math.round((won * 1000) / ended) / 10 : null };
  });

  readonly collectedCurrencies = computed(() => Object.keys(this.collected()?.totals ?? {}).sort());

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const [overview] = await Promise.all([this.api.overview(), this.loadList(), this.loadCollected()]);
    this.error.set(overview.error);
    if (overview.data) {
      this.overview.set(overview.data);
      const first = this.testable()[0];
      if (first && !this.testable().some((card) => card.provider === this.testProvider())) {
        this.pickTestProvider(first.provider);
      }
    }
    this.loading.set(false);
  }

  /** The amounts collected over 24 hours: a failure leaves the tile empty, the page does not depend on it. */
  private async loadCollected(): Promise<void> {
    const { data } = await this.api.collected(new Date(Date.now() - 24 * 3_600_000));
    this.collected.set(data);
  }

  async loadList(): Promise<void> {
    const { data, error } = await this.api.list(this.filters());
    this.logError.set(error);
    if (data) {
      this.page.set(data);
    }
  }

  setFilter(changes: Partial<PaymentFilters>): void {
    this.filters.update((current) => ({ ...current, ...changes, page: changes.page ?? 1 }));
    void this.loadList();
  }

  setText(field: 'min_amount' | 'max_amount', event: Event): void {
    this.setFilter({ [field]: (event.target as HTMLInputElement).value });
  }

  /** The range picker sent a start or an end: filter once both are set, or both cleared. */
  applyRange(): void {
    const { start, end } = this.range.getRawValue();
    const from = toIsoDay(start);
    const to = toIsoDay(end);
    if ((from && !to) || (!from && to)) {
      return;
    }
    this.setFilter({ from, to });
  }

  resetFilters(): void {
    this.range.reset();
    this.filters.set({ ...EMPTY_PAYMENT_FILTERS });
    void this.loadList();
  }

  goTo(page: number): void {
    this.setFilter({ page });
  }

  async open(id: string): Promise<void> {
    const { data, error } = await this.api.detail(id);
    if (error) {
      this.fail(error);
      return;
    }
    this.selected.set(data);
  }

  close(): void {
    this.selected.set(null);
  }

  async refreshSelected(): Promise<void> {
    const current = this.selected();
    if (!current || this.busy()) {
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.refresh(current.id);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.selected.set(data);
    void this.loadList();
  }

  canRefund(card: PaymentDetail | null): boolean {
    const supports = this.overview()?.providers.find((provider) => provider.provider === card?.provider)?.supports_refund ?? false;
    return card !== null && supports && card.status === 'succeeded';
  }

  async refundSelected(): Promise<void> {
    const current = this.selected();
    if (!current || this.busy() || !this.canRefund(current)) {
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.refund(current.id);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.selected.set(data);
    this.snackbar.open(this.translate.instant('studio_payments.refund.done'), undefined, { duration: 4000 });
    void this.load();
  }

  pickTestProvider(provider: PaymentProviderName): void {
    this.testProvider.set(provider);
    const card = this.overview()?.providers.find((item) => item.provider === provider);
    if (card && !card.currencies.includes(this.testCurrency())) {
      this.testCurrency.set(card.currencies[0] ?? 'XOF');
    }
  }

  setTest(field: 'amount' | 'phone', event: Event): void {
    (field === 'amount' ? this.testAmount : this.testPhone).set((event.target as HTMLInputElement).value);
  }

  async sendTest(): Promise<void> {
    if (!this.testValid() || this.testing()) {
      return;
    }
    this.testing.set(true);
    const { data, error } = await this.api.test(
      { provider: this.testProvider(), amount: Number(this.testAmount()), currency: this.testCurrency(), phone: this.testPhone() },
      this.overview()?.meta.exponents
    );
    this.testing.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.selected.set(data);
    this.snackbar.open(this.translate.instant('studio_payments.test.done'), undefined, { duration: 4000 });
    void this.load();
  }

  /** An amount in minor units with its currency, in the language of the screen (XOF without decimals). */
  money(minor: number, currency: string): string {
    return formatAmount(minor, currency, this.overview()?.meta.exponents, this.locale);
  }

  /** "il y a 5 minutes". */
  ago(iso: string | null): string {
    return relativeTime(iso, Date.now(), this.locale);
  }

  /** Copies a webhook URL to declare at the provider. */
  copy(url: string): void {
    this.clipboard.copy(url);
    this.snackbar.open(this.translate.instant('studio_payments.copied'), undefined, { duration: 2000 });
  }

  /** Whether the provider can take payments now. */
  ready(card: PaymentProviderCard): boolean {
    return card.enabled && card.configured;
  }

  private fail(error: OpsError): void {
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_database.errors.reauthentication_required')
        : error.status === 429
          ? this.translate.instant('studio_payments.errors.throttled')
          : `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }
}
