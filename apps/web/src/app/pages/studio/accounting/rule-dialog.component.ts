import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountSpec, AccountingJournal, AccountingService, ModuleInfo, ModuleRuleConfig, ModuleRuleRow } from './accounting.service';

export interface RuleDialogData {
  /** The rule to edit; null adds one. */
  rule: ModuleRuleRow | null;
  modules: ModuleInfo[];
  journals: AccountingJournal[];
  currencies: string[];
  defaultCurrency: string;
}

interface RuleDraft {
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

/**
 * Adds or edits the mapping that turns the records of a runtime module into
 * entries (date, amount, label, debit and credit accounts, optional
 * condition). Closes with the saved rule.
 */
@Component({
  selector: 'vex-accounting-rule-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  template: `
    <h2 mat-dialog-title data-testid="rule-dialog-title">
      {{ (data.rule ? 'studio_accounting.rules.edit_rule' : 'studio_accounting.rules.new_rule') | translate }}
    </h2>
    <form (ngSubmit)="save()" novalidate data-testid="rule-form">
      <mat-dialog-content>
        @for (message of errors(); track message) {
          <p role="alert" class="sp-alert p-0" data-testid="rule-error">{{ message }}</p>
        }
        @let d = draft();
        <div class="sp-fields">
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.module' | translate }}</mat-label>
            <mat-select data-testid="rule-module" [value]="d.module_id" (selectionChange)="pickModule($event.value)">
              @for (module of data.modules; track module.id) {
                <mat-option [value]="module.id">{{ module.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.name' | translate }}</mat-label>
            <input matInput name="name" data-testid="rule-name" [ngModel]="d.name" (ngModelChange)="patch({ name: $event })" />
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.fields.journal' | translate }}</mat-label>
            <mat-select data-testid="rule-journal" [value]="d.journal" (selectionChange)="patch({ journal: $event.value })">
              @for (journal of data.journals; track journal.id) {
                <mat-option [value]="journal.code">{{ journal.code }} — {{ journal.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.fields.currency' | translate }}</mat-label>
            <mat-select data-testid="rule-currency" [value]="d.currency || data.defaultCurrency" (selectionChange)="patch({ currency: $event.value })">
              @for (currency of data.currencies; track currency) {
                <mat-option [value]="currency">{{ currency }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.date_field' | translate }}</mat-label>
            <mat-select data-testid="rule-date-field" [value]="d.date_field" (selectionChange)="patch({ date_field: $event.value })">
              @for (field of fieldsOf(['date', 'datetime']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.amount_field' | translate }}</mat-label>
            <mat-select data-testid="rule-amount-field" [value]="d.amount_field" (selectionChange)="patch({ amount_field: $event.value })">
              @for (field of fieldsOf(['number']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field class="sp-field--full">
            <mat-label>{{ 'studio_accounting.rules.label_template' | translate }}</mat-label>
            <input matInput name="label_template" data-testid="rule-label" [ngModel]="d.label_template" (ngModelChange)="patch({ label_template: $event })" />
            <mat-hint>{{ 'studio_accounting.rules.label_hint' | translate }}</mat-hint>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.piece_field' | translate }}</mat-label>
            <mat-select data-testid="rule-piece-field" [value]="d.piece_field" (selectionChange)="patch({ piece_field: $event.value })">
              <mat-option value="">—</mat-option>
              @for (field of fieldsOf(['text', 'number', 'select', 'email', 'phone']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.debit' | translate }}</mat-label>
            <mat-select data-testid="rule-debit-mode" [value]="d.debit_mode" (selectionChange)="patch({ debit_mode: $event.value, debit_value: '' })">
              <mat-option value="account">{{ 'studio_accounting.rules.fixed_account' | translate }}</mat-option>
              <mat-option value="field">{{ 'studio_accounting.rules.account_from_field' | translate }}</mat-option>
            </mat-select>
          </mat-form-field>
          @if (d.debit_mode === 'account') {
            <mat-form-field subscriptSizing="dynamic">
              <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
              <input matInput name="debit_value" inputmode="numeric" data-testid="rule-debit-value" [ngModel]="d.debit_value" (ngModelChange)="patch({ debit_value: $event })" />
            </mat-form-field>
          } @else {
            <mat-form-field subscriptSizing="dynamic">
              <mat-label>{{ 'studio_accounting.rules.account_field' | translate }}</mat-label>
              <mat-select data-testid="rule-debit-value" [value]="d.debit_value" (selectionChange)="patch({ debit_value: $event.value })">
                @for (field of fieldsOf(['text', 'select']); track field.key) {
                  <mat-option [value]="field.key">{{ field.label }}</mat-option>
                }
              </mat-select>
            </mat-form-field>
          }
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.credit' | translate }}</mat-label>
            <mat-select data-testid="rule-credit-mode" [value]="d.credit_mode" (selectionChange)="patch({ credit_mode: $event.value, credit_value: '' })">
              <mat-option value="account">{{ 'studio_accounting.rules.fixed_account' | translate }}</mat-option>
              <mat-option value="field">{{ 'studio_accounting.rules.account_from_field' | translate }}</mat-option>
            </mat-select>
          </mat-form-field>
          @if (d.credit_mode === 'account') {
            <mat-form-field subscriptSizing="dynamic">
              <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
              <input matInput name="credit_value" inputmode="numeric" data-testid="rule-credit-value" [ngModel]="d.credit_value" (ngModelChange)="patch({ credit_value: $event })" />
            </mat-form-field>
          } @else {
            <mat-form-field subscriptSizing="dynamic">
              <mat-label>{{ 'studio_accounting.rules.account_field' | translate }}</mat-label>
              <mat-select data-testid="rule-credit-value" [value]="d.credit_value" (selectionChange)="patch({ credit_value: $event.value })">
                @for (field of fieldsOf(['text', 'select']); track field.key) {
                  <mat-option [value]="field.key">{{ field.label }}</mat-option>
                }
              </mat-select>
            </mat-form-field>
          }
          <mat-form-field subscriptSizing="dynamic">
            <mat-label>{{ 'studio_accounting.rules.condition_field' | translate }}</mat-label>
            <mat-select data-testid="rule-condition-field" [value]="d.condition_field" (selectionChange)="patch({ condition_field: $event.value })">
              <mat-option value="">—</mat-option>
              @for (field of fieldsOf(['text', 'select', 'number', 'boolean', 'email', 'phone']); track field.key) {
                <mat-option [value]="field.key">{{ field.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          @if (d.condition_field) {
            <mat-form-field subscriptSizing="dynamic">
              <mat-label>{{ 'studio_accounting.rules.condition_value' | translate }}</mat-label>
              <input matInput name="condition_value" data-testid="rule-condition-value" [ngModel]="d.condition_value" (ngModelChange)="patch({ condition_value: $event })" />
            </mat-form-field>
          }
        </div>
        <div class="sp-row mt-3">
          <div class="sp-row__label">{{ 'studio_accounting.accounts.active' | translate }}</div>
          <mat-slide-toggle
            name="active"
            data-testid="rule-active"
            [checked]="d.active"
            [aria-label]="'studio_accounting.accounts.active' | translate"
            (change)="patch({ active: $event.checked })" />
        </div>
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close [disabled]="saving()" data-testid="rule-cancel">{{ 'studio_ops.common.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="rule-save" [disabled]="saving()">{{ 'studio_ops.common.save' | translate }}</button>
      </mat-dialog-actions>
    </form>
  `
})
export class RuleDialogComponent {
  protected readonly data = inject<RuleDialogData>(MAT_DIALOG_DATA);
  private readonly dialogRef = inject<MatDialogRef<RuleDialogComponent, ModuleRuleRow>>(MatDialogRef);
  private readonly api = inject(AccountingService);
  private readonly translate = inject(TranslateService);

  readonly draft = signal<RuleDraft>(this.initial());
  readonly errors = signal<string[]>([]);
  readonly saving = signal(false);

  fieldsOf(types: string[]): ModuleInfo['fields'] {
    const module = this.data.modules.find((m) => m.id === this.draft().module_id);
    return (module?.fields ?? []).filter((field) => types.includes(field.type));
  }

  patch(changes: Partial<RuleDraft>): void {
    this.draft.update((current) => ({ ...current, ...changes }));
  }

  pickModule(id: number): void {
    this.patch({ module_id: id, date_field: '', amount_field: '', piece_field: '', condition_field: '' });
  }

  async save(): Promise<void> {
    const d = this.draft();
    if (d.module_id === null) {
      this.errors.set([this.translate.instant('studio_accounting.rules.module_required')]);
      return;
    }
    const spec = (mode: 'account' | 'field', value: string): AccountSpec => (mode === 'field' ? { field: value } : { account: value });
    const config: ModuleRuleConfig = {
      journal: d.journal,
      currency: d.currency || this.data.defaultCurrency,
      date_field: d.date_field,
      amount_field: d.amount_field,
      label_template: d.label_template,
      piece_field: d.piece_field || null,
      debit: spec(d.debit_mode, d.debit_value),
      credit: spec(d.credit_mode, d.credit_value),
      ...(d.condition_field ? { condition: { field: d.condition_field, value: d.condition_value } } : {})
    };
    this.saving.set(true);
    const { data, error } = await this.api.saveModuleRule({ id: this.data.rule?.id ?? null, module_id: d.module_id, name: d.name, active: d.active, config });
    this.saving.set(false);
    if (error || !data) {
      this.errors.set(error ? this.detailMessages(error) : []);
      return;
    }
    this.dialogRef.close(data);
  }

  private initial(): RuleDraft {
    const rule = this.data.rule;
    if (!rule) {
      return {
        module_id: null,
        name: '',
        active: true,
        journal: this.data.journals[0]?.code ?? 'VT',
        currency: this.data.defaultCurrency,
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
    }
    const c = rule.config;
    return {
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
    };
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
