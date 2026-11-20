import { ChangeDetectionStrategy, Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import {
  AccountSpec,
  AccountingMeta,
  AccountingService,
  AccountingSettings,
  ModuleInfo,
  ModuleRuleConfig,
  ModuleRuleRow,
  RulePreview,
  RulesOverview,
  describeError,
  formatMinor
} from './accounting.service';

interface RuleDraft {
  id: number | null;
  module_id: number | null;
  name: string;
  active: boolean;
  journal: string;
  currency: string;
  date_field: string;
  amount_field: string;
  label_template: string;
  piece_field: string;
  debit_mode: 'account' | 'field';
  debit_value: string;
  credit_mode: 'account' | 'field';
  credit_value: string;
  condition_field: string;
  condition_value: string;
}

const EMPTY_DRAFT: RuleDraft = {
  id: null,
  module_id: null,
  name: '',
  active: true,
  journal: 'VT',
  currency: '',
  date_field: '',
  amount_field: '',
  label_template: '',
  piece_field: '',
  debit_mode: 'account',
  debit_value: '',
  credit_mode: 'account',
  credit_value: '',
  condition_field: '',
  condition_value: ''
};

/**
 * Rules: the settings (fiscal year, CSV format, mapping of the mobile money
 * payments) and the mappings that turn the records of a runtime module into
 * entries: preview first, then generate drafts (validated later, or by the
 * closing of the period).
 */
@Component({
  selector: 'vex-accounting-rules',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  styles: `
    .ac-num {
      font-variant-numeric: tabular-nums;
      text-align: right;
      white-space: nowrap;
    }
  `,
  template: `
    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="rules-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }

    <!-- Settings and payments mapping -->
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

    <!-- Module mappings -->
    <section class="sp-section" aria-labelledby="ru-modules">
      <div class="flex items-center">
        <h2 id="ru-modules" class="sp-section__title m-0">{{ 'studio_accounting.rules.modules' | translate }}</h2>
        <span class="sp-grow"></span>
        <button mat-stroked-button type="button" data-testid="rule-new" (click)="newRule()">{{ 'studio_accounting.rules.new_rule' | translate }}</button>
      </div>
      <div class="sp-row__help">{{ 'studio_accounting.rules.modules_help' | translate }}</div>

      @for (rule of rules(); track rule.id) {
        <div class="sp-row" [attr.data-testid]="'rule-' + rule.id">
          <div>
            <div class="sp-row__label">{{ rule.name }}</div>
            <div class="sp-row__help">{{ moduleLabel(rule.module_id) }} → {{ rule.config.journal }} · {{ describe(rule.config.debit) }} / {{ describe(rule.config.credit) }}</div>
          </div>
          <div class="whitespace-nowrap">
            <button mat-button type="button" class="sp-compact" [attr.data-testid]="'rule-select-' + rule.id" (click)="select(rule)">{{ 'studio_accounting.rules.preview' | translate }}</button>
            <button mat-button type="button" class="sp-compact" (click)="edit(rule)">{{ 'studio_ops.common.edit' | translate }}</button>
            <button mat-button type="button" class="sp-compact" color="warn" (click)="remove(rule)">{{ 'studio_ops.common.delete' | translate }}</button>
          </div>
        </div>
      } @empty {
        <p class="sp-muted sp-small" data-testid="rules-empty">{{ 'studio_accounting.rules.none' | translate }}</p>
      }
    </section>

    @if (draft(); as d) {
      <section class="sp-section" aria-labelledby="ru-edit" data-testid="rule-form">
        <h2 id="ru-edit" class="sp-section__title">{{ (d.id === null ? 'studio_accounting.rules.new_rule' : 'studio_accounting.rules.edit_rule') | translate }}</h2>
        <div class="sp-fields">
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.module' | translate }}</mat-label>
            <mat-select data-testid="rule-module" [value]="d.module_id" (selectionChange)="pickModule($event.value)">
              @for (module of modules(); track module.id) {
                <mat-option [value]="module.id">{{ module.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.name' | translate }}</mat-label>
            <input matInput data-testid="rule-name" [ngModel]="d.name" (ngModelChange)="patch({ name: $event })" />
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.fields.journal' | translate }}</mat-label>
            <mat-select data-testid="rule-journal" [value]="d.journal" (selectionChange)="patch({ journal: $event.value })">
              @for (journal of meta().journals; track journal.id) {
                <mat-option [value]="journal.code">{{ journal.code }} — {{ journal.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.fields.currency' | translate }}</mat-label>
            <mat-select data-testid="rule-currency" [value]="d.currency || settings().default_currency" (selectionChange)="patch({ currency: $event.value })">
              @for (currency of currencies(); track currency) {
                <mat-option [value]="currency">{{ currency }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.date_field' | translate }}</mat-label>
            <mat-select data-testid="rule-date-field" [value]="d.date_field" (selectionChange)="patch({ date_field: $event.value })">
              @for (field of fieldsOf(['date', 'datetime']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.amount_field' | translate }}</mat-label>
            <mat-select data-testid="rule-amount-field" [value]="d.amount_field" (selectionChange)="patch({ amount_field: $event.value })">
              @for (field of fieldsOf(['number']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field class="sp-field--full">
            <mat-label>{{ 'studio_accounting.rules.label_template' | translate }}</mat-label>
            <input matInput data-testid="rule-label" [ngModel]="d.label_template" (ngModelChange)="patch({ label_template: $event })" />
            <mat-hint>{{ 'studio_accounting.rules.label_hint' | translate }}</mat-hint>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.piece_field' | translate }}</mat-label>
            <mat-select data-testid="rule-piece-field" [value]="d.piece_field" (selectionChange)="patch({ piece_field: $event.value })">
              <mat-option value="">—</mat-option>
              @for (field of fieldsOf(['text', 'number', 'select', 'email', 'phone']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.debit' | translate }}</mat-label>
            <mat-select data-testid="rule-debit-mode" [value]="d.debit_mode" (selectionChange)="patch({ debit_mode: $event.value, debit_value: '' })">
              <mat-option value="account">{{ 'studio_accounting.rules.fixed_account' | translate }}</mat-option>
              <mat-option value="field">{{ 'studio_accounting.rules.account_from_field' | translate }}</mat-option>
            </mat-select>
          </mat-form-field>
          @if (d.debit_mode === 'account') {
            <mat-form-field>
              <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
              <input matInput inputmode="numeric" data-testid="rule-debit-value" [ngModel]="d.debit_value" (ngModelChange)="patch({ debit_value: $event })" />
            </mat-form-field>
          } @else {
            <mat-form-field>
              <mat-label>{{ 'studio_accounting.rules.account_field' | translate }}</mat-label>
              <mat-select data-testid="rule-debit-value" [value]="d.debit_value" (selectionChange)="patch({ debit_value: $event.value })">
                @for (field of fieldsOf(['text', 'select']); track field.key) {
                  <mat-option [value]="field.key">{{ field.label }}</mat-option>
                }
              </mat-select>
            </mat-form-field>
          }
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.credit' | translate }}</mat-label>
            <mat-select data-testid="rule-credit-mode" [value]="d.credit_mode" (selectionChange)="patch({ credit_mode: $event.value, credit_value: '' })">
              <mat-option value="account">{{ 'studio_accounting.rules.fixed_account' | translate }}</mat-option>
              <mat-option value="field">{{ 'studio_accounting.rules.account_from_field' | translate }}</mat-option>
            </mat-select>
          </mat-form-field>
          @if (d.credit_mode === 'account') {
            <mat-form-field>
              <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
              <input matInput inputmode="numeric" data-testid="rule-credit-value" [ngModel]="d.credit_value" (ngModelChange)="patch({ credit_value: $event })" />
            </mat-form-field>
          } @else {
            <mat-form-field>
              <mat-label>{{ 'studio_accounting.rules.account_field' | translate }}</mat-label>
              <mat-select data-testid="rule-credit-value" [value]="d.credit_value" (selectionChange)="patch({ credit_value: $event.value })">
                @for (field of fieldsOf(['text', 'select']); track field.key) {
                  <mat-option [value]="field.key">{{ field.label }}</mat-option>
                }
              </mat-select>
            </mat-form-field>
          }
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.rules.condition_field' | translate }}</mat-label>
            <mat-select data-testid="rule-condition-field" [value]="d.condition_field" (selectionChange)="patch({ condition_field: $event.value })">
              <mat-option value="">—</mat-option>
              @for (field of fieldsOf(['text', 'select', 'number', 'boolean', 'email', 'phone']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          @if (d.condition_field) {
            <mat-form-field>
              <mat-label>{{ 'studio_accounting.rules.condition_value' | translate }}</mat-label>
              <input matInput data-testid="rule-condition-value" [ngModel]="d.condition_value" (ngModelChange)="patch({ condition_value: $event })" />
            </mat-form-field>
          }
        </div>
        @for (message of ruleErrors(); track message) {
          <p role="alert" class="sp-alert" data-testid="rule-error">{{ message }}</p>
        }
        <div class="flex gap-2">
          <button mat-flat-button color="primary" type="button" data-testid="rule-save" [disabled]="saving()" (click)="saveRule()">{{ 'studio_ops.common.save' | translate }}</button>
          <button mat-button type="button" (click)="draft.set(null)">{{ 'studio_ops.common.cancel' | translate }}</button>
        </div>
      </section>
    }

    @if (selectedRule(); as rule) {
      <section class="sp-section" aria-labelledby="ru-preview" data-testid="rule-preview-section">
        <h2 id="ru-preview" class="sp-section__title">{{ 'studio_accounting.rules.preview_of' | translate: { name: rule.name } }}</h2>
        <div class="sp-fields">
          <mat-form-field>
            <mat-label>{{ 'studio_ops.common.from' | translate }}</mat-label>
            <input matInput type="date" data-testid="preview-from" [ngModel]="from()" (ngModelChange)="from.set($event)" />
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_ops.common.to' | translate }}</mat-label>
            <input matInput type="date" data-testid="preview-to" [ngModel]="to()" (ngModelChange)="to.set($event)" />
          </mat-form-field>
        </div>
        <div class="flex gap-2">
          <button mat-stroked-button type="button" data-testid="rule-run-preview" [disabled]="!from() || !to() || saving()" (click)="preview(rule)">{{ 'studio_accounting.rules.preview' | translate }}</button>
          <button mat-flat-button color="primary" type="button" data-testid="rule-generate" [disabled]="!previewed() || saving()" (click)="generate(rule)">{{ 'studio_accounting.rules.generate' | translate }}</button>
        </div>
        @if (result(); as data) {
          <p class="sp-small" data-testid="preview-totals">
            {{ 'studio_accounting.rules.totals' | translate: { records: data.totals.records, fresh: data.totals.new, existing: data.totals.existing, errors: data.totals.errors, created: data.totals.created, amount: money(data.totals.amount, ruleCurrency(rule)) } }}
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
                    <td>{{ row.date }}</td>
                    <td>{{ row.label }}</td>
                    <td>{{ row.debit_account || '—' }}</td>
                    <td>{{ row.credit_account || '—' }}</td>
                    <td class="ac-num">{{ row.amount === null ? '—' : money(row.amount, ruleCurrency(rule)) }}</td>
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
  `
})
export class RulesTabComponent implements OnInit {
  readonly meta = input.required<AccountingMeta>();
  readonly changed = output<void>();

  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly months = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

  readonly overview = signal<RulesOverview | null>(null);
  readonly error = signal<OpsError | null>(null);
  readonly settings = signal<AccountingSettings>(this.cloneSettings(undefined));
  readonly settingsError = signal<string | null>(null);
  readonly saving = signal(false);

  readonly draft = signal<RuleDraft | null>(null);
  readonly ruleErrors = signal<string[]>([]);
  readonly selectedRule = signal<ModuleRuleRow | null>(null);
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

  money(minor: number, currency: string): string {
    return formatMinor(minor, currency, this.meta().currencies);
  }

  ruleCurrency(rule: ModuleRuleRow): string {
    return rule.config.currency;
  }

  moduleLabel(id: number): string {
    return this.modules().find((m) => m.id === id)?.label ?? String(id);
  }

  describe(spec: AccountSpec): string {
    return spec.account ?? `{${spec.field}}`;
  }

  fieldsOf(types: string[]): ModuleInfo['fields'] {
    const module = this.modules().find((m) => m.id === this.draft()?.module_id);
    return (module?.fields ?? []).filter((field) => types.includes(field.type));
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

  newRule(): void {
    this.ruleErrors.set([]);
    this.draft.set({ ...EMPTY_DRAFT, journal: this.meta().journals[0]?.code ?? 'VT', currency: this.settings().default_currency });
  }

  edit(rule: ModuleRuleRow): void {
    const c = rule.config;
    this.ruleErrors.set([]);
    this.draft.set({
      id: rule.id,
      module_id: rule.module_id,
      name: rule.name,
      active: rule.active,
      journal: c.journal,
      currency: c.currency,
      date_field: c.date_field,
      amount_field: c.amount_field,
      label_template: c.label_template,
      piece_field: c.piece_field ?? '',
      debit_mode: c.debit.field ? 'field' : 'account',
      debit_value: c.debit.field ?? c.debit.account ?? '',
      credit_mode: c.credit.field ? 'field' : 'account',
      credit_value: c.credit.field ?? c.credit.account ?? '',
      condition_field: c.condition?.field ?? '',
      condition_value: c.condition?.value ?? ''
    });
  }

  patch(changes: Partial<RuleDraft>): void {
    this.draft.update((current) => (current ? { ...current, ...changes } : current));
  }

  pickModule(id: number): void {
    this.patch({ module_id: id, date_field: '', amount_field: '', piece_field: '', condition_field: '' });
  }

  async saveRule(): Promise<void> {
    const d = this.draft();
    if (!d || d.module_id === null) {
      this.ruleErrors.set([this.translate.instant('studio_accounting.rules.module_required')]);
      return;
    }
    const spec = (mode: 'account' | 'field', value: string): AccountSpec => (mode === 'field' ? { field: value } : { account: value });
    const config: ModuleRuleConfig = {
      journal: d.journal,
      currency: d.currency || this.settings().default_currency,
      date_field: d.date_field,
      amount_field: d.amount_field,
      label_template: d.label_template,
      piece_field: d.piece_field || null,
      debit: spec(d.debit_mode, d.debit_value),
      credit: spec(d.credit_mode, d.credit_value),
      ...(d.condition_field ? { condition: { field: d.condition_field, value: d.condition_value } } : {})
    };
    this.saving.set(true);
    const { data, error } = await this.api.saveModuleRule({ id: d.id, module_id: d.module_id, name: d.name, active: d.active, config });
    this.saving.set(false);
    if (error || !data) {
      this.ruleErrors.set(error ? this.detailMessages(error) : []);
      return;
    }
    this.draft.set(null);
    await this.load();
    this.select(data);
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
    return this.detailMessages(error)[0] ?? error.message;
  }

  /** Validation messages (`config.date_field: wrong_type`) in words. */
  private detailMessages(error: OpsError): string[] {
    const out: string[] = [];
    for (const [field, messages] of Object.entries(error.details ?? {})) {
      for (const message of messages) {
        const key = `studio_accounting.rule_errors.${message}`;
        const text = this.translate.instant(key);
        out.push(text === key ? message : `${this.translate.instant('studio_accounting.rule_fields.' + field.replace('config.', ''))}: ${text}`);
      }
    }
    return out.length > 0 ? out : [error.message];
  }
}
