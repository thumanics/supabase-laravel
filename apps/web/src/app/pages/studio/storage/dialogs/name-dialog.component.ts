import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { FormControl, ReactiveFormsModule, ValidatorFn, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { StorageExplorerService } from '../storage-explorer.service';

export interface NameDialogData {
  /** Already translated texts. */
  title: string;
  label: string;
  confirmLabel: string;
  hint?: string;
  value?: string;
  /** `segment`: one folder/file name; `path`: a full object path. */
  mode: 'segment' | 'path';
}

/**
 * One-field prompt of the file explorer: new folder, rename (a segment),
 * move and copy (a destination path). Closes with the trimmed value.
 */
@Component({
  selector: 'vex-storage-name-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatDialogModule,
    MatFormFieldModule,
    MatInputModule,
    TranslateModule
  ],
  template: `
    <h2 mat-dialog-title>{{ data.title }}</h2>
    <form novalidate (submit)="$event.preventDefault(); submit()">
      <mat-dialog-content>
        <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mb-3 mt-2 w-full">
          <mat-label>{{ data.label }}</mat-label>
          <input matInput cdkFocusInitial autocomplete="off" [formControl]="control" />
          @if (data.hint) {
            <mat-hint>{{ data.hint }}</mat-hint>
          }
          @if (control.hasError("invalidName")) {
            <mat-error>{{ "studio_storage.explorer.invalid_name" | translate }}</mat-error>
          }
        </mat-form-field>
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" (click)="dialogRef.close()">
          {{ "global.cancel" | translate }}
        </button>
        <button mat-flat-button color="primary" type="submit" [disabled]="control.invalid">
          {{ data.confirmLabel }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class NameDialogComponent {
  readonly data = inject<NameDialogData>(MAT_DIALOG_DATA);
  readonly dialogRef = inject<MatDialogRef<NameDialogComponent, string>>(MatDialogRef);
  private readonly explorer = inject(StorageExplorerService);

  private readonly validName: ValidatorFn = (control) => {
    const value = String(control.value ?? '').trim();
    const segments = this.data.mode === 'path' ? value.split('/') : [value];

    return value === '' || segments.every((segment) => this.explorer.isValidSegment(segment))
      ? null
      : { invalidName: true };
  };

  readonly control = new FormControl(this.data.value ?? '', {
    nonNullable: true,
    validators: [Validators.required, this.validName]
  });

  submit(): void {
    if (this.control.valid) {
      this.dialogRef.close(
        this.control.value
          .split('/')
          .map((segment) => segment.trim())
          .join('/')
      );
    }
  }
}
