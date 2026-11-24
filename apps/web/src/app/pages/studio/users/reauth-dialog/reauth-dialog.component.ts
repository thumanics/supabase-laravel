import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from 'src/app/core/auth-client';

/**
 * Asks the administrator's password again (POST /auth/v1/reauthenticate)
 * before a write guarded by `auth.reauth`. Closes with `true` once accepted.
 * FormsModule gives the form its NgForm: without it `ngSubmit` never fires
 * and the browser reloads the page instead.
 */
@Component({
  selector: 'vex-studio-reauth-dialog',
  imports: [FormsModule, ReactiveFormsModule, MatDialogModule, MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'studio_users.reauth.title' | translate }}</h2>
    <form (ngSubmit)="submit()">
      <mat-dialog-content>
        <p class="mb-4 text-secondary">{{ 'studio_users.reauth.message' | translate }}</p>
        <mat-form-field class="w-full" appearance="outline">
          <mat-label>{{ 'studio_users.reauth.password' | translate }}</mat-label>
          <input matInput type="password" autocomplete="current-password" [formControl]="password" cdkFocusInitial />
        </mat-form-field>
        @if (failed()) {
          <p class="text-red-600 text-sm" role="alert">{{ 'studio_users.reauth.failed' | translate }}</p>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" [mat-dialog-close]="false">{{ 'global.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" [disabled]="password.invalid || busy()">
          {{ 'global.confirm' | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class ReauthDialogComponent {
  private readonly auth = inject(AuthClient);
  private readonly ref = inject<MatDialogRef<ReauthDialogComponent, boolean>>(MatDialogRef);

  readonly password = new FormControl('', { nonNullable: true, validators: [Validators.required] });
  readonly busy = signal(false);
  readonly failed = signal(false);

  async submit(): Promise<void> {
    if (this.password.invalid || this.busy()) {
      return;
    }
    this.busy.set(true);
    this.failed.set(false);
    const { error } = await this.auth.reauthenticate({ password: this.password.value });
    this.busy.set(false);
    if (error) {
      this.failed.set(true);
      return;
    }
    this.ref.close(true);
  }
}
