import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { MfaChallengeFormComponent } from '../mfa-challenge-form/mfa-challenge-form.component';

/**
 * Step-up: an action answered `aal2_required` (packages/auth `auth.aal2`
 * middleware). Closes with `true` once the session reached aal2.
 */
@Component({
  selector: 'vex-mfa-step-up-dialog',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatDialogModule, MatIconModule, TranslateModule, MfaChallengeFormComponent],
  template: `
    <div class="flex items-center gap-3 p-6 pb-2">
      <mat-icon svgIcon="mat:verified_user" class="text-primary-600"></mat-icon>
      <h2 class="headline m-0 text-xl font-semibold">{{ 'mfa.step_up.title' | translate }}</h2>
    </div>
    <mat-dialog-content class="flex flex-col gap-3">
      <p class="m-0 text-secondary">{{ 'mfa.step_up.subtitle' | translate }}</p>
      <vex-mfa-challenge-form (verified)="dialogRef.close(true)"></vex-mfa-challenge-form>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="dialogRef.close(false)">{{ 'global.cancel' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class MfaStepUpDialogComponent {
  readonly dialogRef = inject<MatDialogRef<MfaStepUpDialogComponent, boolean>>(MatDialogRef);
}
