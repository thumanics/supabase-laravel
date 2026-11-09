import { CommonModule } from '@angular/common';
import { Component, Inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

export interface ModuleRecordDeleteDialogData {
  /** Singular label of the module, used in the confirmation sentence. */
  item: string;
  /** How many records are about to be deleted. */
  count: number;
}

/** Confirmation dialog shared by the `delete` and `deleteAll` actions. */
@Component({
    selector: 'vex-module-record-delete-dialog',
    imports: [
        CommonModule,
        MatDialogModule,
        MatButtonModule,
        MatIconModule,
        MatDividerModule,
        TranslateModule
    ],
    templateUrl: './module-record-delete-dialog.component.html'
})
export class ModuleRecordDeleteDialogComponent {
  constructor(
    @Inject(MAT_DIALOG_DATA) public data: ModuleRecordDeleteDialogData,
    private readonly dialogRef: MatDialogRef<ModuleRecordDeleteDialogComponent>
  ) {}

  get isSingle(): boolean {
    return (this.data?.count ?? 1) <= 1;
  }

  confirm(): void {
    this.dialogRef.close(true);
  }
}
