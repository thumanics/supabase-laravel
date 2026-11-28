import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { DomSanitizer, SafeUrl } from '@angular/platform-browser';
import { Router } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { knownError } from './console-reauth-dialog.component';
import { ConsoleChallenge, ConsoleService } from './console.service';

/**
 * Is this the address an authenticator app opens (`otpauth://totp/…`)? The
 * scheme must be exactly `otpauth:`: nothing else is ever trusted as a link.
 */
export function isOtpAuthUri(uri: unknown): uri is string {
  if (typeof uri !== 'string') {
    return false;
  }
  try {
    return new URL(uri).protocol === 'otpauth:';
  } catch {
    return false;
  }
}

/**
 * Sign-in of a platform administrator: password, then the code of the
 * authenticator app (always). At the first sign-in the secret to add to the
 * app is shown before the code is asked.
 */
@Component({
  selector: 'vex-console-login',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <div class="flex min-h-screen items-center justify-center p-4">
      <section class="sp-card w-full max-w-md" style="margin: 0">
        <div class="sp-card__head">
          <h1 class="text-lg font-medium">{{ 'platform_console.login.title' | translate }}</h1>
        </div>
        <div class="sp-card__body">
          @if (challenge(); as pending) {
            <form class="flex flex-col gap-2" data-testid="console-totp-form" (ngSubmit)="verify()">
              @if (pending.enrollment; as enrollment) {
                <p class="sp-note" data-testid="console-enrollment">{{ 'platform_console.login.enroll_lead' | translate }}</p>
                <code class="sp-mono break-all" data-testid="console-enrollment-secret">{{ enrollment.secret }}</code>
                @if (enrollmentLink(); as link) {
                  <a class="sp-link" data-testid="console-enrollment-link" [href]="link">{{ 'platform_console.login.enroll_open' | translate }}</a>
                }
              } @else {
                <p class="sp-muted">{{ 'platform_console.login.code_lead' | translate }}</p>
              }
              <mat-form-field>
                <mat-label>{{ 'platform_console.login.code' | translate }}</mat-label>
                <input matInput name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" data-testid="console-code" [(ngModel)]="code" required />
              </mat-form-field>
              <button mat-flat-button color="primary" type="submit" data-testid="console-verify" [disabled]="busy() || code === ''">
                {{ 'platform_console.login.verify' | translate }}
              </button>
              <button mat-button type="button" (click)="restart()">{{ 'platform_console.login.restart' | translate }}</button>
            </form>
          } @else {
            <form class="flex flex-col gap-2" data-testid="console-login-form" (ngSubmit)="submit()">
              <p class="sp-muted">{{ 'platform_console.login.lead' | translate }}</p>
              <mat-form-field>
                <mat-label>{{ 'platform_console.login.email' | translate }}</mat-label>
                <input matInput type="email" name="email" autocomplete="username" data-testid="console-email" [(ngModel)]="email" required />
              </mat-form-field>
              <mat-form-field>
                <mat-label>{{ 'platform_console.login.password' | translate }}</mat-label>
                <input matInput type="password" name="password" autocomplete="current-password" data-testid="console-password" [(ngModel)]="password" required />
              </mat-form-field>
              <button mat-flat-button color="primary" type="submit" data-testid="console-submit" [disabled]="busy() || email === '' || password === ''">
                {{ 'platform_console.login.submit' | translate }}
              </button>
            </form>
          }
          @if (error(); as code) {
            <p role="alert" class="sp-alert" data-testid="console-login-error">{{ 'platform_console.errors.' + code | translate }}</p>
          }
        </div>
      </section>
    </div>
  `
})
export class ConsoleLoginComponent {
  private readonly api = inject(ConsoleService);
  private readonly router = inject(Router);
  private readonly sanitizer = inject(DomSanitizer);

  email = '';
  password = '';
  code = '';
  readonly challenge = signal<ConsoleChallenge | null>(null);
  /**
   * The link that opens the authenticator app. Angular rewrites an `otpauth:`
   * address bound to `href` as `unsafe:otpauth:…` (a link that opens nothing),
   * so it is marked as trusted, but only once its scheme is checked: any
   * other address gives no link at all (the secret stays readable above).
   */
  readonly enrollmentLink = computed<SafeUrl | null>(() => {
    const uri = this.challenge()?.enrollment?.uri;
    return isOtpAuthUri(uri) ? this.sanitizer.bypassSecurityTrustUrl(uri) : null;
  });
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  async submit(): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.login(this.email.trim(), this.password);
    this.busy.set(false);
    this.error.set(error ? knownError(error.code) : null);
    if (data) {
      this.password = '';
      this.challenge.set(data);
    }
  }

  async verify(): Promise<void> {
    const pending = this.challenge();
    if (!pending) {
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.totp(pending.challenge, this.code.trim());
    this.busy.set(false);
    if (data) {
      await this.router.navigate(['/console']);
      return;
    }
    this.code = '';
    this.error.set(knownError(error?.code));
    if (error?.code === 'invalid_challenge' || error?.code === 'account_locked') {
      this.challenge.set(null);
    }
  }

  restart(): void {
    this.challenge.set(null);
    this.code = '';
    this.error.set(null);
  }
}
