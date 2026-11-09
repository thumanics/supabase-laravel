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
import { MatListModule } from '@angular/material/list';
import { TranslateModule } from '@ngx-translate/core';

import { ModuleDefinition } from 'src/app/core/modules/module.model';

/** Row actions the shared table cannot render on its own. */
export type ModuleRowAction = 'edit' | 'duplicate' | 'toggle' | 'open';

/**
 * Detail + quick-action panel of one module definition.
 *
 * The shared `<vex-dynamic-data-table>` only emits `show`, `edit` and `delete`
 * for a generic resource, and it is owned by another part of the app. Rather
 * than fork it, the module admin routes its `show` action here and exposes the
 * remaining operations (duplicate, enable/disable, open the runtime screen).
 */
@Component({
    selector: 'vex-module-row-actions',
    templateUrl: './module-row-actions.component.html',
    imports: [
        CommonModule,
        MatButtonModule,
        MatDialogModule,
        MatDividerModule,
        MatIconModule,
        MatListModule,
        TranslateModule
    ]
})
export class ModuleRowActionsComponent {
  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly module: ModuleDefinition,
    private readonly dialogRef: MatDialogRef<ModuleRowActionsComponent>
  ) {}

  get fieldCount(): number {
    return this.module?.fields?.length ?? 0;
  }

  get rolesLabel(): string {
    const roles = this.module?.roles ?? [];
    return roles.length > 0 ? roles.join(', ') : '';
  }

  run(action: ModuleRowAction): void {
    this.dialogRef.close(action);
  }

  close(): void {
    this.dialogRef.close(null);
  }
}
