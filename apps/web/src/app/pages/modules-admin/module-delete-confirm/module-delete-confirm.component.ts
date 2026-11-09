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

import { ModuleDefinition } from 'src/app/core/modules/module.model';

@Component({
    selector: 'vex-module-delete-confirm',
    templateUrl: './module-delete-confirm.component.html',
    imports: [
        CommonModule,
        MatButtonModule,
        MatDialogModule,
        MatDividerModule,
        MatIconModule,
        TranslateModule
    ]
})
export class ModuleDeleteConfirmComponent {
  constructor(
    @Inject(MAT_DIALOG_DATA)
    public readonly defaults: ModuleDefinition | ModuleDefinition[],
    private readonly dialogRef: MatDialogRef<ModuleDeleteConfirmComponent>
  ) {}

  get isSingle(): boolean {
    return !Array.isArray(this.defaults);
  }

  get label(): string {
    return this.isSingle ? (this.defaults as ModuleDefinition).label : '';
  }

  get count(): number {
    return Array.isArray(this.defaults) ? this.defaults.length : 1;
  }

  confirm(): void {
    this.dialogRef.close(true);
  }

  cancel(): void {
    this.dialogRef.close(false);
  }
}
