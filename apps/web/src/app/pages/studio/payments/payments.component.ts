import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import {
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
  paymentTone,
  successTone
} from './payments.service';

/**
 * Studio › Paiements: one card per provider (mode, configured or not, last
 * webhook, success rate of the last 24 hours), the payments with filters
 * (status, provider, dates, amount), a drawer with the event timeline of a
 * payment ("refresh status", and "refund" for Wave, behind the reauthentication),
 * and a test payment in test mode only. Credentials, modes and limits are set in
 * Studio › Configuration. The API never sends a token or a whole number.
 */
@Component({
  selector: 'vex-studio-payments',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './payments.component.html',
  styles: `
    .pm-cards {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
      padding: 0 24px;
    }

    .pm-card {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding: 14px 16px;
    }

    .pm-card__head {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .pm-bar {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;

      mat-form-field {
        min-width: 150px;
      }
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

  protected readonly statuses = PAYMENT_STATUSES;
  protected readonly providers = PAYMENT_PROVIDERS;
  protected readonly statusTone = paymentTone;
  protected readonly successTone = successTone;

  readonly overview = signal<PaymentsOverview | null>(null);
  readonly page = signal<PaymentsPage | null>(null);
  readonly filters = signal<PaymentFilters>({ ...EMPTY_PAYMENT_FILTERS });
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

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const [overview] = await Promise.all([this.api.overview(), this.loadList()]);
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

  setText(field: 'from' | 'to' | 'min_amount' | 'max_amount', event: Event): void {
    this.setFilter({ [field]: (event.target as HTMLInputElement).value });
  }

  resetFilters(): void {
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
