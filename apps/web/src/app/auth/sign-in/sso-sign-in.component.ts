import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, output, signal } from '@angular/core';
import { FormControl, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from 'src/app/core/auth-client';
import { isMethodDisabled, signInErrorKey } from './sign-in-errors';

/** Only an http(s) address is followed: the browser is about to leave the application for it. */
export function isWebUrl(value: unknown): value is string {
  if (typeof value !== 'string') {
    return false;
  }
  try {
    const { protocol } = new URL(value);
    return protocol === 'https:' || protocol === 'http:';
  } catch {
    return false;
  }
}

/**
 * Enterprise single sign-on, on the login page: the work e-mail finds the
 * identity provider of its domain (POST /auth/v1/sso) and the browser goes
 * there. It comes back on `/auth/sso` (SsoCallbackComponent).
 */
@Component({
  selector: 'vex-sso-sign-in',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, ReactiveFormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <form class="flex flex-col" novalidate (ngSubmit)="submit()">
      <p class="body-2 text-secondary mt-0 mb-4">{{ 'sign_in.sso.intro' | translate }}</p>
      <mat-form-field>
        <mat-label>{{ 'sign_in.sso.email' | translate }}</mat-label>
        <input
          matInput
          type="email"
          name="email"
          autocomplete="username"
          maxlength="255"
          data-testid="sso-email"
          [formControl]="email" />
        @if (email.invalid) {
          <mat-error>{{ 'sign_in.sso.email_invalid' | translate }}</mat-error>
        }
      </mat-form-field>
      @if (errorKey(); as key) {
        <p class="text-red-600 text-sm mt-2 mb-0" role="alert" data-testid="sso-error">{{ key | translate }}</p>
      }
      <button mat-flat-button color="primary" type="submit" class="mt-4 w-full" data-testid="sso-continue" [disabled]="busy()">
        {{ (busy() ? 'sign_in.sso.redirecting' : 'sign_in.sso.continue') | translate }}
      </button>
    </form>
  `
})
export class SsoSignInComponent {
  private readonly auth = inject(AuthClient);
  private readonly view = inject(DOCUMENT).defaultView;

  /** The server has the method turned off: the login page stops offering it. */
  readonly unavailable = output<void>();

  readonly email = new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.email] });
  /** Stays true once the browser is leaving for the identity provider. */
  readonly busy = signal(false);
  readonly errorKey = signal<string | null>(null);

  async submit(): Promise<void> {
    if (this.email.invalid || this.busy()) {
      this.email.markAsTouched();
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);
    const { data, error } = await this.auth.signInWithSSO({ email: this.email.value.trim() });

    const url = data?.url;

    if (error || !isWebUrl(url)) {
      this.busy.set(false);
      this.errorKey.set(error ? signInErrorKey(error) : 'sign_in.errors.generic');
      if (isMethodDisabled(error)) {
        this.unavailable.emit();
      }
      return;
    }
    this.view?.location.assign(url);
  }
}
