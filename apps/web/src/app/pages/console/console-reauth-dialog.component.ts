import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { ConsoleService } from './console.service';

/** Password and authenticator code again, before a sensitive action of the console. Closes with `true` once accepted. */
@Component({
  selector: 'vex-console-reauth-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'platform_console.reauth.title' | translate }}</h2>
    <form (ngSubmit)="submit()">
      <mat-dialog-content class="flex flex-col gap-2">
        <p class="sp-muted">{{ 'platform_console.reauth.lead' | translate }}</p>
        <mat-form-field>
          <mat-label>{{ 'platform_console.login.password' | translate }}</mat-label>
          <input matInput type="password" name="password" autocomplete="current-password" data-testid="console-reauth-password" [(ngModel)]="password" required />
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'platform_console.login.code' | translate }}</mat-label>
          <input matInput name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" data-testid="console-reauth-code" [(ngModel)]="code" required />
        </mat-form-field>
        @if (error(); as code) {
          <p role="alert" class="sp-alert" data-testid="console-reauth-error">{{ 'platform_console.errors.' + code | translate }}</p>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" [mat-dialog-close]="false">{{ 'platform_console.common.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="console-reauth-submit" [disabled]="busy() || password === '' || code === ''">
          {{ 'platform_console.reauth.confirm' | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class ConsoleReauthDialogComponent {
  private readonly api = inject(ConsoleService);
  private readonly ref = inject<MatDialogRef<ConsoleReauthDialogComponent, boolean>>(MatDialogRef);

  password = '';
  code = '';
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  async submit(): Promise<void> {
    this.busy.set(true);
    const { error } = await this.api.reauthenticate(this.password, this.code.trim());
    this.busy.set(false);
    if (error) {
      this.error.set(knownError(error.code));
      return;
    }
    this.ref.close(true);
  }
}

const KNOWN_ERRORS = ['invalid_credentials', 'invalid_code', 'invalid_challenge', 'account_locked', 'too_many_attempts', 'reauthentication_required'];

/** The translated error key of an API code (`generic` for anything else). */
export function knownError(code: string | undefined): string {
  return code !== undefined && KNOWN_ERRORS.includes(code) ? code : 'generic';
}
