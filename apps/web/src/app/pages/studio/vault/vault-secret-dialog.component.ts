import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { VAULT_NAME, VaultSecret, VaultService } from './vault.service';

export type VaultSecretDialogMode = 'create' | 'edit' | 'rotate';

export interface VaultSecretDialogData {
  mode: VaultSecretDialogMode;
  secret?: VaultSecret;
}

/**
 * Creation, edition (description, optional new value) and rotation (new value,
 * new version) of a secret. The value field is write-only: it never shows the
 * current value, and a blank value on an edit keeps it.
 */
@Component({
  selector: 'vex-vault-secret-dialog',
  imports: [ReactiveFormsModule, MatDialogModule, MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'studio_vault.dialog.' + data.mode + '.title' | translate }}</h2>
    <form [formGroup]="form" (ngSubmit)="submit()">
      <mat-dialog-content>
        <p class="mb-4 text-secondary">{{ 'studio_vault.dialog.' + data.mode + '.intro' | translate }}</p>

        @if (data.mode === 'create') {
          <mat-form-field class="w-full" appearance="outline">
            <mat-label>{{ 'studio_vault.fields.name' | translate }}</mat-label>
            <input matInput formControlName="name" autocomplete="off" data-testid="vault-name" cdkFocusInitial />
            <mat-hint>{{ 'studio_vault.fields.name_hint' | translate }}</mat-hint>
            @if (form.controls.name.invalid && form.controls.name.touched) {
              <mat-error>{{ 'studio_vault.fields.name_invalid' | translate }}</mat-error>
            }
          </mat-form-field>
        }

        @if (data.mode !== 'rotate') {
          <mat-form-field class="w-full" appearance="outline">
            <mat-label>{{ 'studio_vault.fields.description' | translate }}</mat-label>
            <input matInput formControlName="description" maxlength="500" autocomplete="off" data-testid="vault-description" />
          </mat-form-field>
        }

        <mat-form-field class="w-full" appearance="outline">
          <mat-label>{{ (data.mode === 'edit' ? 'studio_vault.fields.new_value' : 'studio_vault.fields.value') | translate }}</mat-label>
          <textarea
            matInput
            formControlName="value"
            rows="3"
            autocomplete="off"
            spellcheck="false"
            class="sp-mono"
            data-testid="vault-value"
            [attr.cdkFocusInitial]="data.mode === 'create' ? null : ''"></textarea>
          <mat-hint>{{ 'studio_vault.fields.value_hint' | translate }}</mat-hint>
          @if (form.controls.value.invalid && form.controls.value.touched) {
            <mat-error>{{ 'studio_vault.fields.value_required' | translate }}</mat-error>
          }
        </mat-form-field>

        @if (error(); as message) {
          <p class="text-red-600 text-sm" role="alert" data-testid="vault-dialog-error">{{ message }}</p>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close [disabled]="busy()">{{ 'studio_vault.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="vault-save" [disabled]="busy()">
          {{ 'studio_vault.dialog.' + data.mode + '.confirm' | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class VaultSecretDialogComponent {
  private readonly vault = inject(VaultService);
  private readonly ref = inject<MatDialogRef<VaultSecretDialogComponent, VaultSecret>>(MatDialogRef);
  protected readonly data = inject<VaultSecretDialogData>(MAT_DIALOG_DATA);

  readonly form = new FormGroup({
    name: new FormControl(this.data.secret?.name ?? '', {
      nonNullable: true,
      validators: this.data.mode === 'create' ? [Validators.required, Validators.pattern(VAULT_NAME)] : []
    }),
    description: new FormControl(this.data.secret?.description ?? '', { nonNullable: true, validators: [Validators.maxLength(500)] }),
    value: new FormControl('', {
      nonNullable: true,
      validators: this.data.mode === 'edit' ? [Validators.maxLength(16384)] : [Validators.required, Validators.maxLength(16384)]
    })
  });
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  async submit(): Promise<void> {
    if (this.form.invalid || this.busy()) {
      this.form.markAllAsTouched();
      return;
    }
    const { name, description, value } = this.form.getRawValue();
    const text = description.trim() || null;

    this.busy.set(true);
    this.error.set(null);
    const secret = this.data.secret;
    const result =
      this.data.mode === 'create'
        ? await this.vault.create(name.trim(), value, text)
        : this.data.mode === 'rotate' && secret
          ? await this.vault.rotate(secret.name, value)
          : await this.vault.update(secret?.name ?? '', value ? { value, description: text } : { description: text });
    this.busy.set(false);

    if (result.error || !result.data) {
      this.error.set(this.message(result.error));
      return;
    }
    this.ref.close(result.data);
  }

  private message(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return 'studio_vault.errors.reauthentication_required';
    }
    const first = error?.details ? Object.values(error.details)[0]?.[0] : null;
    return first ?? error?.message ?? 'studio_vault.errors.generic';
  }
}
