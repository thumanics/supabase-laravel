import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from 'src/app/core/auth-client';

/**
 * Landing page of the invitation e-mail (/auth/invite?token=&email=,
 * packages/auth `invite.redirect`): the invited person chooses a password
 * and POST /auth/v1/verify {type: invite} confirms the address, spends the
 * link and opens the session.
 * https://supabase.com/docs/reference/javascript/auth-admin-inviteuserbyemail
 */
@Component({
  selector: 'vex-accept-invite',
  imports: [AuthShellComponent, ReactiveFormsModule, RouterLink, MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './accept-invite.component.html'
})
export class AcceptInviteComponent {
  /** Same floor as the API (Password::defaults() of apps/api, 12 characters). */
  static readonly PASSWORD_MIN_LENGTH = 12;

  private readonly auth = inject(AuthClient);
  private readonly router = inject(Router);
  private readonly query = inject(ActivatedRoute).snapshot.queryParamMap;

  readonly email = this.query.get('email') ?? '';
  private readonly token = this.query.get('token') ?? '';
  /** The link carries what the API needs. */
  readonly usable = this.email !== '' && this.token !== '';

  readonly form = new FormGroup({
    password: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.minLength(AcceptInviteComponent.PASSWORD_MIN_LENGTH)] }),
    confirmation: new FormControl('', { nonNullable: true, validators: [Validators.required] })
  });
  readonly busy = signal(false);
  /** Translation key or server message of the last failure. */
  readonly error = signal<string | null>(null);

  get mismatch(): boolean {
    const { password, confirmation } = this.form.getRawValue();
    return confirmation !== '' && password !== confirmation;
  }

  async submit(): Promise<void> {
    if (!this.usable || this.form.invalid || this.mismatch || this.busy()) {
      this.form.markAllAsTouched();
      return;
    }
    this.busy.set(true);
    this.error.set(null);
    const { error } = await this.auth.verifyOtp({
      type: 'invite',
      token: this.token,
      email: this.email,
      password: this.form.controls.password.value
    });
    this.busy.set(false);
    if (error) {
      this.error.set(
        error.code === 'invalid_token'
          ? 'studio_users.accept.expired'
          : error.code === 'validation_failed'
            ? (error.details?.['password']?.[0] ?? error.message)
            : error.message || 'studio_users.errors.generic'
      );
      return;
    }
    await this.router.navigateByUrl('/index');
  }
}
