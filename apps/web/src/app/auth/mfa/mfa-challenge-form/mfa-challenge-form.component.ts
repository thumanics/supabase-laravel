import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  computed,
  inject,
  signal,
  output
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient, Factor } from 'src/app/core/auth-client';
import { mfaErrorKey, normalizeTotpCode } from '../mfa-errors';

/**
 * Asks a code of one of the account's verified TOTP factors and verifies
 * it (challenge + verify): the session reaches aal2. Used by the login
 * second-factor page (/mfa) and by the step-up dialog.
 *
 * Supabase flow: https://supabase.com/docs/guides/auth/auth-mfa/totp
 */
@Component({
  selector: 'vex-mfa-challenge-form',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatProgressSpinnerModule,
    MatSelectModule,
    TranslateModule
  ],
  template: `
    @if (loading()) {
      <div class="flex justify-center py-6">
        <mat-progress-spinner
          mode="indeterminate"
          diameter="36"></mat-progress-spinner>
      </div>
    } @else if (factors().length === 0) {
      <p class="text-secondary" role="status">
        {{ 'mfa.challenge.no_factor' | translate }}
      </p>
    } @else {
      <form
        class="flex flex-col gap-2"
        (submit)="$event.preventDefault(); verify()">
        @if (factors().length > 1) {
          <mat-form-field class="w-full">
            <mat-label>{{
              'mfa.challenge.factor_label' | translate
            }}</mat-label>
            <mat-select
              [value]="factorId()"
              (selectionChange)="factorId.set($event.value)">
              @for (factor of factors(); track factor.id) {
                <mat-option [value]="factor.id">{{
                  factor.friendly_name ||
                    ('mfa.settings.default_name' | translate)
                }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
        }

        <mat-form-field class="w-full">
          <mat-label>{{ 'mfa.code_label' | translate }}</mat-label>
          <input
            #codeInput
            matInput
            name="code"
            inputmode="numeric"
            autocomplete="one-time-code"
            maxlength="6"
            required
            [value]="code()"
            [disabled]="busy()"
            (input)="
              code.set(normalize(codeInput.value)); codeInput.value = code()
            " />
          <mat-hint>{{ 'mfa.code_hint' | translate }}</mat-hint>
        </mat-form-field>

        @if (errorKey(); as key) {
          <p class="text-red-600 text-sm m-0" role="alert">
            {{ key | translate }}
          </p>
        }

        <button
          mat-raised-button
          color="primary"
          type="submit"
          [disabled]="!canSubmit()">
          {{ 'mfa.challenge.submit' | translate }}
        </button>
      </form>
    }
  `
})
export class MfaChallengeFormComponent implements OnInit {
  /** The session is now aal2. */
  readonly verified = output<void>();

  private readonly authClient = inject(AuthClient);

  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly factors = signal<Factor[]>([]);
  readonly factorId = signal<string | null>(null);
  readonly code = signal('');
  readonly errorKey = signal<string | null>(null);
  readonly canSubmit = computed(
    () => !this.busy() && this.factorId() !== null && this.code().length === 6
  );

  readonly normalize = normalizeTotpCode;

  async ngOnInit(): Promise<void> {
    const { data, error } = await this.authClient.mfa.listFactors();
    const totp = data?.totp ?? [];
    this.factors.set(totp);
    this.factorId.set(totp[0]?.id ?? null);
    this.errorKey.set(mfaErrorKey(error));
    this.loading.set(false);
  }

  async verify(): Promise<void> {
    const factorId = this.factorId();
    if (!this.canSubmit() || factorId === null) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);

    const { error } = await this.authClient.mfa.challengeAndVerify({
      factorId,
      code: this.code()
    });

    this.busy.set(false);
    if (error) {
      this.code.set('');
      this.errorKey.set(mfaErrorKey(error));
      return;
    }
    this.verified.emit();
  }
}
