import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { InvitedUser } from 'src/app/core/auth-client';
import { StudioUsersService } from '../studio-users.service';

/** Roles an invitation may give (packages/auth `invite.allowed_roles`). */
export const INVITE_ROLES = ['user', 'admin'] as const;

/**
 * Invitation form (Supabase auth.admin.inviteUserByEmail): the account is
 * created unconfirmed and receives a single-use link. Closes with the
 * invited user once the e-mail left.
 */
@Component({
  selector: 'vex-invite-user-dialog',
  imports: [
    ReactiveFormsModule,
    MatDialogModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    TranslateModule
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './invite-user-dialog.component.html'
})
export class InviteUserDialogComponent {
  private readonly users = inject(StudioUsersService);
  private readonly ref = inject<MatDialogRef<InviteUserDialogComponent, InvitedUser>>(MatDialogRef);

  readonly roles = INVITE_ROLES;
  readonly form = new FormGroup({
    email: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.email, Validators.maxLength(255)] }),
    first_name: new FormControl('', { nonNullable: true, validators: [Validators.maxLength(50)] }),
    last_name: new FormControl('', { nonNullable: true, validators: [Validators.maxLength(50)] }),
    role: new FormControl<(typeof INVITE_ROLES)[number]>('user', { nonNullable: true })
  });
  readonly busy = signal(false);
  /** Translation key or server message of the last failure. */
  readonly error = signal<string | null>(null);

  async submit(): Promise<void> {
    if (this.form.invalid || this.busy()) {
      this.form.markAllAsTouched();
      return;
    }
    const value = this.form.getRawValue();
    this.busy.set(true);
    this.error.set(null);
    const { data, error } = await this.users.invite(value.email.trim(), {
      role: value.role,
      firstName: value.first_name.trim() || null,
      lastName: value.last_name.trim() || null
    });
    this.busy.set(false);
    if (error || !data) {
      this.error.set(
        error?.code === 'already_registered'
          ? 'studio_users.invite.already_registered'
          : error?.code === 'reauthentication_required'
            ? 'studio_users.errors.reauthentication_required'
            : error?.message || 'studio_users.errors.generic'
      );
      return;
    }
    this.ref.close(data);
  }
}
