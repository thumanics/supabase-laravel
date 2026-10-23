import { Injectable, inject } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import { AuthClient, AuthResult } from 'src/app/core/auth-client';
import { MfaStepUpDialogComponent } from './mfa-step-up-dialog.component';

/**
 * aal2 step-up for the actions that require it (packages/auth `auth.aal2`,
 * e.g. removing a factor):
 *
 *   const { error } = await stepUp.run(() => auth.mfa.unenroll({ factorId }));
 *
 * Supabase does the same with `mfa.getAuthenticatorAssuranceLevel()` then a
 * challenge (https://supabase.com/docs/guides/auth/auth-mfa#enforce-rules-for-mfa-logins).
 */
@Injectable({ providedIn: 'root' })
export class MfaStepUpService {
  private readonly dialog = inject(MatDialog);
  private readonly authClient = inject(AuthClient);

  /** Resolves true when the session is (or just became) aal2. */
  async ensureAal2(): Promise<boolean> {
    if (this.authClient.aal() === 'aal2') {
      return true;
    }
    return this.challenge();
  }

  /** Open the challenge dialog; true once a code was accepted. */
  async challenge(): Promise<boolean> {
    const ref = this.dialog.open<MfaStepUpDialogComponent, void, boolean>(MfaStepUpDialogComponent, {
      width: '440px',
      maxWidth: '95vw',
      autoFocus: 'first-tabbable'
    });
    return (await firstValueFrom(ref.afterClosed())) === true;
  }

  /**
   * Run the action; when the API answers `aal2_required`, challenge the
   * user and retry once. Returns the last result (the first one if the
   * challenge was cancelled).
   */
  async run<T>(action: () => Promise<AuthResult<T>>): Promise<AuthResult<T>> {
    const first = await action();
    if (first.error?.code !== 'aal2_required') {
      return first;
    }
    if (!(await this.challenge())) {
      return first;
    }
    return action();
  }
}
