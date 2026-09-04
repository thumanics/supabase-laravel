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

export interface ConfirmDeleteData {
  /** Translation key of the question. */
  titleKey: string;
  /** Names of the records about to be deleted. */
  names: string[];
}

@Component({
  selector: 'vex-assets-confirm-delete',
  standalone: true,
  imports: [
    CommonModule,
    MatDialogModule,
    MatButtonModule,
    MatIconModule,
    MatDividerModule,
    TranslateModule
  ],
  template: `
    <div class="p-6">
      <div class="flex items-start justify-between" mat-dialog-title>
        <div class="flex items-start justify-start gap-2">
          <mat-icon color="warn" svgIcon="mat:delete"></mat-icon>
          <h2 class="headline m-0 flex-auto">
            {{ 'assets.confirm.title' | translate }}
          </h2>
        </div>
      </div>

      <mat-divider class="text-border"></mat-divider>

      <mat-dialog-content class="flex flex-col items-start gap-3 pt-4">
        <p class="m-0 text-base">{{ data.titleKey | translate }}</p>
        <p class="m-0 text-sm text-secondary">
          {{
            'assets.confirm.count'
              | translate: { count: data.names.length }
          }}
        </p>
        <ul class="m-0 max-h-40 list-disc overflow-auto pl-5 text-sm">
          <li *ngFor="let name of data.names">{{ name }}</li>
        </ul>
      </mat-dialog-content>

      <mat-dialog-actions align="end">
        <button mat-button mat-dialog-close type="button">
          {{ 'global.cancel' | translate }}
        </button>
        <button color="warn" mat-flat-button type="button" (click)="confirm()">
          {{ 'menu_action.delete' | translate }}
        </button>
      </mat-dialog-actions>
    </div>
  `
})
export class ConfirmDeleteDialogComponent {
  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: ConfirmDeleteData,
    private readonly dialogRef: MatDialogRef<ConfirmDeleteDialogComponent>
  ) {}

  confirm(): void {
    this.dialogRef.close(true);
  }
}
