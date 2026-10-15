import { Component, Inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

export interface ConfirmApproveDialogData {
  name: string;
  email: string;
}

/**
 * Confirmation before approving a registration request: approval creates a
 * user account and e-mails the credentials, so it must not be a
 * single misclick. Closes with `true` only on explicit confirmation.
 */
@Component({
  selector: 'vex-confirm-approve-dialog',
  standalone: true,
  imports: [MatDialogModule, MatButtonModule, MatDividerModule, MatIconModule, TranslateModule],
  template: `
    <div class="container p-6">
      <div class="flex items-start gap-2" mat-dialog-title>
        <mat-icon class="text-green-600" svgIcon="mat:check_circle"></mat-icon>
        <h2 class="headline m-0 flex-auto">{{ 'user.approve_confirm.title' | translate }}</h2>
      </div>

      <mat-divider class="text-border"></mat-divider>

      <mat-dialog-content class="flex flex-col items-start space-y-2">
        <p class="text-base font-medium">
          {{ 'user.approve_confirm.message' | translate: { name: data.name, email: data.email } }}
        </p>
        <p class="text-sm text-secondary">{{ 'user.approve_confirm.consequence' | translate }}</p>
      </mat-dialog-content>

      <mat-dialog-actions align="end" class="space-x-2">
        <button mat-stroked-button type="button" [mat-dialog-close]="false">
          {{ 'user.cancel' | translate }}
        </button>
        <button mat-flat-button color="primary" type="button" [mat-dialog-close]="true">
          {{ 'user.approve_confirm.confirm' | translate }}
        </button>
      </mat-dialog-actions>
    </div>
  `
})
export class ConfirmApproveDialogComponent {
  constructor(@Inject(MAT_DIALOG_DATA) public data: ConfirmApproveDialogData) {}
}
