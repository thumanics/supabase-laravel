import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountingJournal, AccountingService } from './accounting.service';

export interface JournalDialogData {
  /** The journal to edit; null adds one. */
  journal: AccountingJournal | null;
  journalTypes: string[];
}

/**
 * Adds a journal (a code of 2 to 8 capitals or digits, a label, a type) or
 * edits one: the label, the type and the active flag, never the code. Closes
 * with `true` once the API accepted the change.
 */
@Component({
  selector: 'vex-accounting-journal-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  template: `
    <h2 mat-dialog-title data-testid="journal-dialog-title">
      {{ (data.journal ? 'studio_accounting.journals.edit' : 'studio_accounting.journals.add') | translate }}
    </h2>
    <form (ngSubmit)="save()" novalidate>
      <mat-dialog-content class="flex flex-col gap-3">
        @if (formError(); as message) {
          <p role="alert" class="sp-alert p-0" data-testid="journal-new-error">{{ message }}</p>
        }
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.fields.code' | translate }}</mat-label>
          <input
            matInput
            name="code"
            maxlength="8"
            data-testid="journal-new-code"
            [readonly]="data.journal !== null"
            [ngModel]="draft().code"
            (ngModelChange)="patch({ code: $event.toUpperCase() })" />
          @if (!data.journal) {
            <mat-hint>{{ 'studio_accounting.journals.code_hint' | translate }}</mat-hint>
          }
        </mat-form-field>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.fields.label' | translate }}</mat-label>
          <input matInput name="label" data-testid="journal-new-label" [ngModel]="draft().label" (ngModelChange)="patch({ label: $event })" />
        </mat-form-field>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_accounting.fields.type' | translate }}</mat-label>
          <mat-select data-testid="journal-new-type" [value]="draft().type" (selectionChange)="patch({ type: $event.value })">
            @for (type of data.journalTypes; track type) {
              <mat-option [value]="type">{{ 'studio_accounting.journal_types.' + type | translate }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        @if (data.journal) {
          <div class="sp-row">
            <div class="sp-row__label">{{ 'studio_accounting.accounts.active' | translate }}</div>
            <mat-slide-toggle
              name="active"
              data-testid="journal-active"
              [checked]="draft().active"
              [aria-label]="'studio_accounting.accounts.active' | translate"
              (change)="patch({ active: $event.checked })" />
          </div>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close [disabled]="saving()" data-testid="journal-cancel">{{ 'studio_ops.common.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="journal-add" [disabled]="!valid() || saving()">
          {{ (data.journal ? 'studio_ops.common.save' : 'studio_accounting.journals.add') | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class JournalDialogComponent {
  protected readonly data = inject<JournalDialogData>(MAT_DIALOG_DATA);
  private readonly dialogRef = inject<MatDialogRef<JournalDialogComponent, boolean>>(MatDialogRef);
  private readonly api = inject(AccountingService);

  readonly draft = signal({
    code: this.data.journal?.code ?? '',
    label: this.data.journal?.label ?? '',
    type: this.data.journal?.type ?? 'misc',
    active: this.data.journal?.active ?? true
  });
  readonly formError = signal<string | null>(null);
  readonly saving = signal(false);

  readonly valid = computed(() => {
    const draft = this.draft();
    return /^[A-Z0-9]{2,8}$/.test(draft.code) && draft.label.trim().length > 0;
  });

  patch(changes: Partial<ReturnType<typeof this.draft>>): void {
    this.draft.update((current) => ({ ...current, ...changes }));
  }

  async save(): Promise<void> {
    if (!this.valid() || this.saving()) {
      return;
    }
    const draft = this.draft();
    this.saving.set(true);
    const { error } = this.data.journal
      ? await this.api.updateJournal(this.data.journal.id, { label: draft.label.trim(), type: draft.type, active: draft.active })
      : await this.api.createJournal({ code: draft.code, label: draft.label.trim(), type: draft.type });
    this.saving.set(false);
    if (error) {
      this.formError.set(this.firstDetail(error));
      return;
    }
    this.dialogRef.close(true);
  }

  private firstDetail(error: OpsError): string {
    const first = error.details ? Object.values(error.details)[0]?.[0] : undefined;
    return first ?? error.message;
  }
}
