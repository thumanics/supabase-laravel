import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { RESTORE_CONFIRMATION } from './database-status.service';

export interface DatabaseRestoreDialogData {
  /** The instant to go back to (ISO 8601). */
  target: string;
}

/**
 * Last step before a restore to a point in time is asked: what is lost is
 * said plainly, and the word RESTORE must be typed. Closes with `true` only
 * then; the page files the request.
 */
@Component({
  selector: 'vex-database-restore-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, FormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'studio_database.pitr.confirm.title' | translate }}</h2>
    <form (ngSubmit)="confirm()" novalidate>
      <mat-dialog-content class="flex flex-col gap-3">
        <p class="m-0 font-medium" data-testid="restore-confirm-target">
          {{ 'studio_database.pitr.confirm.target' | translate: { date: (data.target | date: 'medium') } }}
        </p>
        <ul class="m-0 pl-5 flex flex-col gap-2 text-sm list-disc" role="alert">
          <li>{{ 'studio_database.pitr.confirm.lost' | translate }}</li>
          <li>{{ 'studio_database.pitr.confirm.restart' | translate }}</li>
          <li>{{ 'studio_database.pitr.confirm.replica' | translate }}</li>
        </ul>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_database.pitr.confirm.type' | translate: { word } }}</mat-label>
          <input
            matInput
            name="confirmation"
            autocomplete="off"
            autocapitalize="characters"
            spellcheck="false"
            cdkFocusInitial
            data-testid="restore-confirm-word"
            [ngModel]="typed()"
            (ngModelChange)="typed.set($event)" />
        </mat-form-field>
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close>{{ 'studio_ops.common.cancel' | translate }}</button>
        <button mat-flat-button color="warn" type="submit" data-testid="restore-confirm" [disabled]="typed() !== word">
          {{ 'studio_database.pitr.confirm.submit' | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class DatabaseRestoreDialogComponent {
  private readonly dialogRef = inject<MatDialogRef<DatabaseRestoreDialogComponent, boolean>>(MatDialogRef);
  protected readonly data = inject<DatabaseRestoreDialogData>(MAT_DIALOG_DATA);
  protected readonly word = RESTORE_CONFIRMATION;

  readonly typed = signal('');

  confirm(): void {
    if (this.typed() === this.word) {
      this.dialogRef.close(true);
    }
  }
}
