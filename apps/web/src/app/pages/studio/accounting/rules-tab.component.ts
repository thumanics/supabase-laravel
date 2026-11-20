import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, LOCALE_ID, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { FormControl, FormGroup, FormsModule, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { OpsError } from '../ops/ops-http';
import { formatAmount, toIsoDay } from '../payments/payments.service';
import {
  AccountSpec,
  AccountingMeta,
  AccountingService,
  AccountingSettings,
  ModuleRuleRow,
  RulePreview,
  RulesOverview,
  describeError
} from './accounting.service';
import { RuleDialogComponent, RuleDialogData } from './rule-dialog.component';

/**
 * Rules: the mappings that turn the records of a runtime module into entries
 * (a table; add and edit in a dialog; preview first, then generate drafts,
 * validated later or by the closing of the period) and the settings (fiscal
 * year, CSV format, mapping of the mobile money payments).
 */
@Component({
  selector: 'vex-accounting-rules',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [
    DatePipe,
    FormsModule,
    MatButtonModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    ReactiveFormsModule,
    TranslateModule
  ],
  styles: `
    .ac-num {
      font-variant-numeric: tabular-nums;
      text-align: right;
      white-space: nowrap;
    }
  `,
  template: `
    <div class="sp-card">
    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="rules-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }

    <!-- Module mappings -->
    <div class="sp-bar" data-testid="rules-bar">
      <div class="sp-muted sp-small" style="flex: 1 1 280px">{{ 'studio_accounting.rules.modules_help' | translate }}</div>
      <button mat-flat-button color="primary" type="button" class="sp-compact" data-testid="rule-new" (click)="openDialog(null)">
        <mat-icon>add</mat-icon>
        {{ 'studio_accounting.rules.new_rule' | translate }}
      </button>
    </div>

    <div class="sp-scroll">
      <table class="sp-table" data-testid="rules-table" [attr.aria-label]="'studio_accounting.rules.modules' | translate">
        <thead>
          <tr>
            <th>{{ 'studio_accounting.rules.name' | translate }}</th>
            <th>{{ 'studio_accounting.rules.module' | translate }}</th>
            <th>{{ 'studio_accounting.fields.journal' | translate }}</th>
            <th>{{ 'studio_accounting.rules.debit' | translate }}</th>
            <th>{{ 'studio_accounting.rules.credit' | translate }}</th>
            <th>{{ 'studio_ops.common.status' | translate }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @for (rule of rules(); track rule.id) {
            <tr [attr.data-testid]="'rule-' + rule.id">
              <td class="font-semibold">{{ rule.name }}</td>
              <td>{{ moduleLabel(rule.module_id) }}</td>
              <td>{{ rule.config.journal }}</td>
              <td>{{ describe(rule.config.debit) }}</td>
              <td>{{ describe(rule.config.credit) }}</td>
              <td>
                <span class="sp-pill" [class.sp-pill--ok]="rule.active">
                  {{ (rule.active ? 'studio_accounting.accounts.active' : 'studio_accounting.accounts.inactive') | translate }}
                </span>
              </td>
              <td class="text-right whitespace-nowrap">
                <button mat-button type="button" class="sp-compact" [attr.data-testid]="'rule-select-' + rule.id" (click)="select(rule)">{{ 'studio_accounting.rules.preview' | translate }}</button>
                <button mat-icon-button type="button" [attr.data-testid]="'rule-edit-' + rule.id" [attr.aria-label]="'studio_ops.common.edit' | translate" (click)="openDialog(rule)">
                  <mat-icon>edit</mat-icon>
                </button>
                <button mat-icon-button type="button" color="warn" [attr.data-testid]="'rule-delete-' + rule.id" [attr.aria-label]="'studio_ops.common.delete' | translate" (click)="remove(rule)">
                  <mat-icon>delete</mat-icon>
                </button>
              </td>
            </tr>
          } @empty {
            <tr>
              <td colspan="7" class="sp-muted" data-testid="rules-empty">{{ 'studio_accounting.rules.none' | translate }}</td>
            </tr>
          }
        </tbody>
      </table>
    </div>

    @if (selectedRule(); as rule) {
      <section class="sp-section" aria-labelledby="ru-preview" data-testid="rule-preview-section">
        <h2 id="ru-preview" class="sp-section__title">{{ 'studio_accounting.rules.preview_of' | translate: { name: rule.name } }}</h2>
        <div class="flex flex-wrap items-center gap-2">
          <mat-form-field subscriptSizing="dynamic" class="ac-field--range" style="min-width: 260px">
            <mat-label>{{ 'studio_ops.common.period' | translate }}</mat-label>
            <mat-date-range-input [rangePicker]="picker" [formGroup]="range">
              <input matStartDate formControlName="start" data-testid="preview-from" [placeholder]="'studio_ops.common.from' | translate" (dateChange)="applyRange()" />
              <input matEndDate formControlName="end" data-testid="preview-to" [placeholder]="'studio_ops.common.to' | translate" (dateChange)="applyRange()" />
            </mat-date-range-input>
            <mat-datepicker-toggle matIconSuffix [for]="picker" />
            <mat-date-range-picker #picker />
          </mat-form-field>
          <button mat-stroked-button type="button" data-testid="rule-run-preview" [disabled]="!from() || !to() || saving()" (click)="preview(rule)">{{ 'studio_accounting.rules.preview' | translate }}</button>
          <button mat-flat-button color="primary" type="button" data-testid="rule-generate" [disabled]="!previewed() || saving()" (click)="generate(rule)">{{ 'studio_accounting.rules.generate' | translate }}</button>
        </div>
        @if (result(); as data) {
          <p class="sp-small" data-testid="preview-totals">
            {{ 'studio_accounting.rules.totals' | translate: { records: data.totals.records, fresh: data.totals.new, existing: data.totals.existing, errors: data.totals.errors, created: data.totals.created, amount: money(data.totals.amount, rule.config.currency) } }}
          </p>
          <div class="sp-scroll">
            <table class="sp-table" data-testid="preview-table">
              <thead>
                <tr>
                  <th>{{ 'studio_ops.common.date' | translate }}</th>
                  <th>{{ 'studio_accounting.fields.label' | translate }}</th>
                  <th>{{ 'studio_accounting.rules.debit' | translate }}</th>
                  <th>{{ 'studio_accounting.rules.credit' | translate }}</th>
                  <th class="ac-num">{{ 'studio_accounting.fields.amount' | translate }}</th>
                  <th>{{ 'studio_ops.common.status' | translate }}</th>
                </tr>
              </thead>
              <tbody>
                @for (row of data.rows; track row.record_id) {
                  <tr>
                    <td class="whitespace-nowrap">{{ row.date | date: 'shortDate' }}</td>
                    <td>{{ row.label }}</td>
                    <td>{{ row.debit_account || '—' }}</td>
                    <td>{{ row.credit_account || '—' }}</td>
                    <td class="ac-num">{{ row.amount === null ? '—' : money(row.amount, rule.config.currency) }}</td>
                    <td>
                      <span class="sp-pill" [class]="row.status === 'error' ? 'sp-pill--danger' : row.status === 'existing' ? '' : 'sp-pill--ok'">
                        {{ 'studio_accounting.rules.row.' + row.status | translate }}
                      </span>
                      @if (row.error) {
                        <span class="sp-muted sp-small"> {{ 'studio_accounting.errors.' + row.error | translate }}</span>
                      }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          @if (data.truncated) {
            <p class="sp-muted sp-small">{{ 'studio_accounting.rules.truncated' | translate }}</p>
          }
        }
      </section>
    }

    <!-- Settings and payments mapping -->
    </div>
    <div class="sp-settings">
    <section class="sp-section" aria-labelledby="ru-settings">
      <h2 id="ru-settings" class="sp-section__title">{{ 'studio_accounting.rules.settings' | translate }}</h2>
      <div class="sp-fields">
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.start_month' | translate }}</mat-label>
          <mat-select data-testid="settings-start-month" [value]="settings().fiscal_start_month" (selectionChange)="patchSettings({ fiscal_start_month: $event.value })">
            @for (month of months; track month) {
              <mat-option [value]="month">{{ 'studio_accounting.months.' + month | translate }}</mat-option>
            }
          </mat-select>
          <mat-hint>{{ 'studio_accounting.rules.start_month_hint' | translate }}</mat-hint>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.currency' | translate }}</mat-label>
          <mat-select data-testid="settings-currency" [value]="settings().default_currency" (selectionChange)="patchSettings({ default_currency: $event.value })">
            @for (currency of currencies(); track currency) {
              <mat-option [value]="currency">{{ currency }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.separator' | translate }}</mat-label>
          <mat-select data-testid="settings-separator" [value]="settings().csv_separator" (selectionChange)="patchSettings({ csv_separator: $event.value })">
            @for (separator of meta().separators; track separator) {
              <mat-option [value]="separator">{{ separator === '\t' ? ('studio_accounting.rules.tab' | translate) : separator }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.decimal' | translate }}</mat-label>
          <mat-select data-testid="settings-decimal" [value]="settings().csv_decimal" (selectionChange)="patchSettings({ csv_decimal: $event.value })">
            @for (decimal of meta().decimals; track decimal) {
              <mat-option [value]="decimal">{{ decimal }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.date_format' | translate }}</mat-label>
          <mat-select data-testid="settings-date-format" [value]="settings().csv_date_format" (selectionChange)="patchSettings({ csv_date_format: $event.value })">
            @for (format of meta().date_formats; track format) {
              <mat-option [value]="format">{{ format }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
      </div>

      <h3 class="sp-section__title">{{ 'studio_accounting.rules.payments' | translate }}</h3>
      <div class="sp-row__help">{{ 'studio_accounting.rules.payments_help' | translate }}</div>
      <div class="sp-row">
        <div class="sp-row__label">{{ 'studio_accounting.rules.payments_enabled' | translate }}</div>
        <mat-slide-toggle data-testid="settings-payments-enabled" [checked]="settings().payments.enabled" [aria-label]="'studio_accounting.rules.payments_enabled' | translate" (change)="patchPayments({ enabled: $event.checked })" />
      </div>
      <div class="sp-fields">
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.journal' | translate }}</mat-label>
          <mat-select data-testid="settings-payments-journal" [value]="settings().payments.journal" (selectionChange)="patchPayments({ journal: $event.value })">
            @for (journal of meta().journals; track journal.id) {
              <mat-option [value]="journal.code">{{ journal.code }} — {{ journal.label }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.credit_account' | translate }}</mat-label>
          <input matInput inputmode="numeric" data-testid="settings-payments-credit" [ngModel]="settings().payments.credit_account" (ngModelChange)="patchPayments({ credit_account: $event })" />
          <mat-hint>{{ 'studio_accounting.rules.credit_hint' | translate }}</mat-hint>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.rules.fee_account' | translate }}</mat-label>
          <input matInput inputmode="numeric" data-testid="settings-payments-fee" [ngModel]="settings().payments.fee_account" (ngModelChange)="patchPayments({ fee_account: $event })" />
        </mat-form-field>
        @for (provider of meta().providers; track provider) {
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.treasury' | translate: { provider: ('studio_payments.providers.' + provider | translate) } }}</mat-label>
            <input matInput inputmode="numeric" [attr.data-testid]="'settings-treasury-' + provider" [ngModel]="settings().payments.treasury[provider]" (ngModelChange)="patchTreasury(provider, $event)" />
          </mat-form-field>
        }
      </div>
      @if (settingsError(); as message) {
        <p role="alert" class="sp-alert" data-testid="settings-error">{{ message }}</p>
      }
      <button mat-flat-button color="primary" type="button" data-testid="settings-save" [disabled]="saving()" (click)="saveSettings()">{{ 'studio_ops.common.save' | translate }}</button>
    </section>
    </div>
  `
})
export class RulesTabComponent implements OnInit {
  readonly meta = input.required<AccountingMeta>();
  readonly changed = output<void>();

  private readonly api = inject(AccountingService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly locale = inject(LOCALE_ID);

  protected readonly months = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

  readonly overview = signal<RulesOverview | null>(null);
  readonly error = signal<OpsError | null>(null);
  readonly settings = signal<AccountingSettings>(this.cloneSettings(undefined));
  readonly settingsError = signal<string | null>(null);
  readonly saving = signal(false);

  readonly selectedRule = signal<ModuleRuleRow | null>(null);
  /** The preview period of the date range picker (a Date, or a Moment with the Moment adapter). */
  readonly range = new FormGroup({ start: new FormControl<unknown>(null), end: new FormControl<unknown>(null) });
  readonly from = signal('');
  readonly to = signal('');
  readonly result = signal<RulePreview | null>(null);
  readonly previewed = signal(false);

  readonly modules = computed(() => this.overview()?.modules ?? []);
  readonly rules = computed(() => this.overview()?.module_rules ?? []);
  readonly currencies = computed(() => Object.keys(this.meta().currencies));

  ngOnInit(): void {
    this.settings.set(this.cloneSettings(this.meta().settings));
    void this.load();
  }

  async load(): Promise<void> {
    const { data, error } = await this.api.rules();
    this.error.set(error);
    if (data) {
      this.overview.set(data);
    }
  }

  /** An amount in minor units with its currency, in the language of the screen. */
  money(minor: number, currency: string): string {
    return formatAmount(minor, currency, this.meta().currencies, this.locale);
  }

  moduleLabel(id: number): string {
    return this.modules().find((m) => m.id === id)?.label ?? String(id);
  }

  describe(spec: AccountSpec): string {
    return spec.account ?? `{${spec.field}}`;
  }

  // ---- Settings ----------------------------------------------------------

  patchSettings(changes: Partial<AccountingSettings>): void {
    this.settings.update((current) => ({ ...current, ...changes }));
  }

  patchPayments(changes: Partial<AccountingSettings['payments']>): void {
    this.settings.update((current) => ({ ...current, payments: { ...current.payments, ...changes } }));
  }

  patchTreasury(provider: string, number: string): void {
    this.settings.update((current) => ({ ...current, payments: { ...current.payments, treasury: { ...current.payments.treasury, [provider]: number } } }));
  }

  async saveSettings(): Promise<void> {
    this.saving.set(true);
    const { data, error } = await this.api.saveSettings(this.settings());
    this.saving.set(false);
    if (error || !data) {
      this.settingsError.set(error ? this.firstDetail(error) : null);
      return;
    }
    this.settingsError.set(null);
    this.settings.set(this.cloneSettings(data));
    this.snackbar.open(this.translate.instant('studio_accounting.rules.saved'), undefined, { duration: 3000 });
    this.changed.emit();
  }

  // ---- Module mappings ---------------------------------------------------

  /** The dialog adds (null) or edits a rule; once saved, the list reloads and the rule opens in the preview. */
  async openDialog(rule: ModuleRuleRow | null): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<RuleDialogComponent, RuleDialogData, ModuleRuleRow>(RuleDialogComponent, {
          width: '760px',
          maxWidth: '95vw',
          disableClose: true,
          data: {
            rule,
            modules: this.modules(),
            journals: this.meta().journals,
            currencies: this.currencies(),
            defaultCurrency: this.settings().default_currency
          }
        })
        .afterClosed()
    );
    if (saved) {
      await this.load();
      this.select(saved);
    }
  }

  async remove(rule: ModuleRuleRow): Promise<void> {
    const { error } = await this.api.deleteModuleRule(rule.id);
    if (error) {
      this.snackbar.open(describeError(this.translate, error), undefined, { duration: 4000 });
      return;
    }
    if (this.selectedRule()?.id === rule.id) {
      this.selectedRule.set(null);
    }
    await this.load();
  }

  select(rule: ModuleRuleRow): void {
    this.selectedRule.set(rule);
    this.result.set(null);
    this.previewed.set(false);
  }

  /** The range picker sent a start or an end: keep both ISO days (empty until both are picked). */
  applyRange(): void {
    const { start, end } = this.range.getRawValue();
    const from = toIsoDay(start);
    const to = toIsoDay(end);
    this.from.set(from && to ? from : '');
    this.to.set(from && to ? to : '');
  }

  async preview(rule: ModuleRuleRow): Promise<void> {
    await this.run(rule, false);
  }

  async generate(rule: ModuleRuleRow): Promise<void> {
    await this.run(rule, true);
  }

  private async run(rule: ModuleRuleRow, write: boolean): Promise<void> {
    this.saving.set(true);
    const { data, error } = write ? await this.api.generateRule(rule.id, this.from(), this.to()) : await this.api.previewRule(rule.id, this.from(), this.to());
    this.saving.set(false);
    if (error || !data) {
      this.snackbar.open(error ? describeError(this.translate, error) : '', undefined, { duration: 4000 });
      return;
    }
    this.result.set(data);
    this.previewed.set(!write);
  }

  private cloneSettings(source: AccountingSettings | undefined): AccountingSettings {
    const base: AccountingSettings = source ?? {
      fiscal_start_month: 1,
      default_currency: 'XOF',
      csv_separator: ';',
      csv_decimal: ',',
      csv_date_format: 'd/m/Y',
      payments: { enabled: true, journal: 'MM', credit_account: '411', fee_account: '631', treasury: {} }
    };
    return { ...base, payments: { ...base.payments, treasury: { ...base.payments.treasury } } };
  }

  private firstDetail(error: OpsError): string {
    const first = error.details ? Object.values(error.details)[0]?.[0] : undefined;
    return first ?? error.message;
  }
}
