import { Location } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import { AuthClient, AuthError } from 'src/app/core/auth-client';
import { PostLoginRedirect } from '../sign-in/post-login-redirect.service';

/**
 * Reasons the API sends the browser back with (`?error=`, SsoController),
 * and those of the exchange: each has its message under
 * `sso_callback.errors.*`. The `error_description` of the address is never
 * shown: anybody can write a link carrying one.
 */
const KNOWN_ERRORS = [
  'email_domain_not_allowed',
  'email_missing',
  'email_not_verified',
  'invalid_id_token',
  'invalid_identity',
  'invalid_saml_response',
  'provider_error',
  'provider_misconfigured',
  'provider_unreachable',
  'signup_refused',
  'token_exchange_failed',
  'user_banned',
  'user_blocked',
  'user_not_found',
  'invalid_state',
  'invalid_code',
  'disabled',
  'network_error'
];

/** Translation key of a single sign-on that did not open a session. */
export function ssoErrorKey(code: string | null | undefined, status = 0): string {
  if (status === 429) {
    return 'sso_callback.errors.rate_limited';
  }
  return code && KNOWN_ERRORS.includes(code) ? `sso_callback.errors.${code}` : 'sso_callback.errors.generic';
}

/**
 * Landing page of the single sign-on (`/auth/sso`, packages/auth
 * `sso.redirect`). The identity provider never sends the browser back with
 * a session: it comes with a single-use `code`, traded here for the session
 * (POST /auth/v1/sso/exchange, with the cookie set when the sign-in
 * started), or with an `error`. The session then continues like any other
 * login.
 */
@Component({
  selector: 'vex-sso-callback',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AuthShellComponent, RouterLink, MatButtonModule, MatProgressSpinnerModule, TranslateModule],
  template: `
    <vex-auth-shell descriptionKey="guest_pages.sso">
      <h2 class="title m-0 text-center">{{ 'sso_callback.title' | translate }}</h2>

      @if (errorKey(); as key) {
        <p class="mt-4 text-center text-red-600" role="alert" data-testid="sso-callback-error">{{ key | translate }}</p>
        <a mat-flat-button color="primary" class="mt-4 w-full" routerLink="/login" data-testid="sso-callback-login">
          {{ 'sso_callback.back_to_login' | translate }}
        </a>
      } @else {
        <div class="mt-6 flex flex-col items-center gap-4" role="status" data-testid="sso-callback-working">
          <mat-progress-spinner mode="indeterminate" diameter="32" [attr.aria-label]="'sso_callback.working' | translate" />
          <p class="m-0 text-secondary text-center">{{ 'sso_callback.working' | translate }}</p>
        </div>
      }
    </vex-auth-shell>
  `
})
export class SsoCallbackComponent implements OnInit {
  private readonly auth = inject(AuthClient);
  private readonly redirect = inject(PostLoginRedirect);
  private readonly location = inject(Location);
  private readonly query = inject(ActivatedRoute).snapshot.queryParamMap;

  /** Null while the code is being exchanged. */
  readonly errorKey = signal<string | null>(null);

  async ngOnInit(): Promise<void> {
    const code = this.query.get('code');
    const refusal = this.query.get('error');

    // The code is spent by its first use: it has nothing to do in the
    // address bar, the history or a copied link.
    this.location.replaceState('/auth/sso');

    if (refusal !== null) {
      this.errorKey.set(ssoErrorKey(refusal));
      return;
    }
    if (!code) {
      this.errorKey.set(ssoErrorKey('invalid_code'));
      return;
    }

    const { error } = await this.auth.exchangeSsoCode(code);
    if (error) {
      this.errorKey.set(this.keyOf(error));
      return;
    }
    if (!(await this.redirect.go())) {
      this.errorKey.set(ssoErrorKey(null));
    }
  }

  private keyOf(error: AuthError): string {
    return ssoErrorKey(error.code, error.status);
  }
}
