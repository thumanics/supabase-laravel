import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountingAccount, AccountingService } from './accounting.service';

export interface AccountDialogData {
  /** The account to edit; null adds one. */
  account: AccountingAccount | null;
}

/**
 * Adds an account (digits only, its class is the first digit) or edits one:
 * the labels and the active flag, never the number. Closes with `true` once
 * the API accepted the change.
 */
@Component({
  selector: 'vex-accounting-account-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatSlideToggleModule, TranslateModule],
  template: `
    <h2 mat-dialog-title data-testid="account-dialog-title">
      {{ (data.account ? 'studio_accounting.accounts.edit' : 'studio_accounting.accounts.add') | translate }}
    </h2>
    <form (ngSubmit)="save()" novalidate>
      <mat-dialog-content class="flex flex-col gap-3">
        @if (formError(); as message) {
          <p role="alert" class="sp-alert p-0" data-testid="account-new-error">{{ message }}</p>
        }
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.fields.number' | translate }}</mat-label>
          <input
            matInput
            name="number"
            inputmode="numeric"
            maxlength="12"
            data-testid="account-new-number"
            [readonly]="data.account !== null"
            [ngModel]="draft().number"
            (ngModelChange)="patch({ number: $event })" />
          @if (!data.account) {
            <mat-hint>{{ 'studio_accounting.accounts.number_hint' | translate }}</mat-hint>
          }
        </mat-form-field>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.accounts.label_fr' | translate }}</mat-label>
          <input matInput name="label" data-testid="account-new-label" [ngModel]="draft().label" (ngModelChange)="patch({ label: $event })" />
        </mat-form-field>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.accounts.label_en' | translate }}</mat-label>
          <input matInput name="label_en" data-testid="account-new-label-en" [ngModel]="draft().label_en" (ngModelChange)="patch({ label_en: $event })" />
        </mat-form-field>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.accounts.label_pt' | translate }}</mat-label>
          <input matInput name="label_pt" data-testid="account-new-label-pt" [ngModel]="draft().label_pt" (ngModelChange)="patch({ label_pt: $event })" />
        </mat-form-field>
        @if (data.account) {
          <div class="sp-row">
            <div class="sp-row__label">{{ 'studio_accounting.accounts.active' | translate }}</div>
            <mat-slide-toggle
              name="active"
              data-testid="account-active"
              [checked]="draft().active"
              [aria-label]="'studio_accounting.accounts.active' | translate"
              (change)="patch({ active: $event.checked })" />
          </div>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close [disabled]="saving()" data-testid="account-cancel">{{ 'studio_ops.common.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="account-add" [disabled]="!valid() || saving()">
          {{ (data.account ? 'studio_ops.common.save' : 'studio_accounting.accounts.add') | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class AccountDialogComponent {
  protected readonly data = inject<AccountDialogData>(MAT_DIALOG_DATA);
  private readonly dialogRef = inject<MatDialogRef<AccountDialogComponent, boolean>>(MatDialogRef);
  private readonly api = inject(AccountingService);

  readonly draft = signal({
    number: this.data.account?.number ?? '',
    label: this.data.account?.label ?? '',
    label_en: this.data.account?.label_en ?? '',
    label_pt: this.data.account?.label_pt ?? '',
    active: this.data.account?.active ?? true
  });
  readonly formError = signal<string | null>(null);
  readonly saving = signal(false);

  readonly valid = computed(() => {
    const draft = this.draft();
    return /^[1-9][0-9]{0,11}$/.test(draft.number) && draft.label.trim().length > 0;
  });

  patch(changes: Partial<ReturnType<typeof this.draft>>): void {
    this.draft.update((current) => ({ ...current, ...changes }));
  }

  async save(): Promise<void> {
    if (!this.valid() || this.saving()) {
      return;
    }
    const draft = this.draft();
    const labels = { label: draft.label.trim(), label_en: draft.label_en.trim() || null, label_pt: draft.label_pt.trim() || null };
    this.saving.set(true);
    const { data, error } = this.data.account
      ? await this.api.updateAccount(this.data.account.id, { ...labels, active: draft.active })
      : await this.api.createAccount({ number: draft.number, ...labels });
    this.saving.set(false);
    if (error || !data) {
      this.formError.set(error ? this.firstDetail(error) : null);
      return;
    }
    this.dialogRef.close(true);
  }

  private firstDetail(error: OpsError): string {
    const first = error.details ? Object.values(error.details)[0]?.[0] : undefined;
    return first ?? error.message;
  }
}
