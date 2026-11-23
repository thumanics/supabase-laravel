import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialog, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { TranslateModule } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ReauthDialogComponent } from '../users/reauth-dialog/reauth-dialog.component';
import { IMPERSONATION_DEFAULT_MINUTES, IMPERSONATION_MAX_MINUTES, IMPERSONATION_MIN_MINUTES, ImpersonationService } from './impersonation.service';

export interface ImpersonationDialogData {
  id: number;
  name: string;
  email: string;
}

/**
 * "Voir en tant que": asks the reason (10 to 500 characters, kept in the audit) and the duration,
 * then starts the session. The password is asked once when the API wants a recent authentication.
 * A started session reloads the application as the account.
 */
@Component({
  selector: 'vex-impersonation-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatProgressBarModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'impersonation.dialog.title' | translate: { name: data.name } }}</h2>
    <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
      <mat-dialog-content class="flex flex-col gap-4">
        <p class="m-0 text-secondary">{{ 'impersonation.dialog.intro' | translate }}</p>
        <mat-form-field appearance="outline" subscriptSizing="dynamic">
          <mat-label>{{ 'impersonation.dialog.reason' | translate }}</mat-label>
          <textarea matInput rows="3" maxlength="500" formControlName="reason" data-testid="impersonation-reason"></textarea>
          <mat-hint>{{ 'impersonation.dialog.reason_hint' | translate }}</mat-hint>
        </mat-form-field>
        <mat-form-field appearance="outline" subscriptSizing="dynamic" class="w-48">
          <mat-label>{{ 'impersonation.dialog.minutes' | translate }}</mat-label>
          <input matInput type="number" [min]="min" [max]="max" formControlName="minutes" data-testid="impersonation-minutes" />
          <mat-hint>{{ 'impersonation.dialog.minutes_hint' | translate: { max: max } }}</mat-hint>
        </mat-form-field>
        @if (failure(); as message) {
          <p role="alert" class="sp-alert m-0 p-0" data-testid="impersonation-error">{{ message }}</p>
        }
        @if (busy()) {
          <mat-progress-bar mode="indeterminate" />
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" [mat-dialog-close]="false">{{ 'global.cancel' | translate }}</button>
        <button mat-flat-button color="warn" type="submit" [disabled]="form.invalid || busy()" data-testid="impersonation-start">
          {{ 'impersonation.dialog.start' | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class ImpersonationDialogComponent {
  protected readonly data = inject<ImpersonationDialogData>(MAT_DIALOG_DATA);
  private readonly service = inject(ImpersonationService);
  private readonly dialog = inject(MatDialog);
  private readonly ref = inject<MatDialogRef<ImpersonationDialogComponent, boolean>>(MatDialogRef);

  protected readonly min = IMPERSONATION_MIN_MINUTES;
  protected readonly max = IMPERSONATION_MAX_MINUTES;
  protected readonly busy = signal(false);
  protected readonly failure = signal<string | null>(null);

  protected readonly form = new FormGroup({
    reason: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.minLength(10), Validators.maxLength(500)] }),
    minutes: new FormControl(IMPERSONATION_DEFAULT_MINUTES, {
      nonNullable: true,
      validators: [Validators.required, Validators.min(IMPERSONATION_MIN_MINUTES), Validators.max(IMPERSONATION_MAX_MINUTES)]
    })
  });

  protected async submit(): Promise<void> {
    if (this.form.invalid || this.busy()) {
      return;
    }
    this.busy.set(true);
    this.failure.set(null);
    const { reason, minutes } = this.form.getRawValue();
    let result = await this.service.start(this.data.id, reason.trim(), minutes);
    if (result.error?.code === 'reauthentication_required') {
      const asked = this.dialog.open<ReauthDialogComponent, void, boolean>(ReauthDialogComponent, { width: '420px', maxWidth: '95vw' });
      if ((await firstValueFrom(asked.afterClosed())) === true) {
        result = await this.service.start(this.data.id, reason.trim(), minutes);
      }
    }
    this.busy.set(false);
    if (result.error) {
      this.failure.set(result.error.details?.['reason']?.[0] ?? result.error.details?.['minutes']?.[0] ?? result.error.message);
      return;
    }
    this.ref.close(true);
  }
}
