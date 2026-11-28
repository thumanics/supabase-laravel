import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, Injector, afterNextRender, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { ResendTimer } from 'src/app/auth/sign-in/resend-timer';
import {
  SMS_CODE_LENGTH,
  SMS_RESEND_SECONDS,
  SMS_THROTTLED_SECONDS,
  normalizeSmsCode,
  signInErrorKey
} from 'src/app/auth/sign-in/sign-in-errors';
import { AuthClient } from 'src/app/core/auth-client';

/**
 * Phone number of the account, in the settings page: the number of the
 * profile, whether the account proved it holds it, and the proof itself —
 * a code sent by text message (POST /auth/v1/phone/challenge, then
 * /phone/verify). Only a verified number can sign in by text message.
 * A verified number opens the account by itself: proving one needs a recent
 * authentication (`auth.reauth`: the password is asked, then the same code
 * is sent again, which the refusal did not spend).
 *
 * The number is edited in the profile, above; changing it there makes it
 * unverified again (the API clears `phone_verified_at`).
 */
@Component({
  selector: 'vex-phone-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <div class="flex flex-col gap-3 py-2">
      @if (phone(); as number) {
        <div class="flex flex-wrap items-center gap-2">
          <span class="font-medium" data-testid="phone-number">{{ number }}</span>
          @if (verified() === true) {
            <span class="sp-pill sp-pill--ok" data-testid="phone-verified">{{ 'phone_verify.verified' | translate }}</span>
          } @else if (verified() === false) {
            <span class="sp-pill sp-pill--warn" data-testid="phone-unverified">{{ 'phone_verify.unverified' | translate }}</span>
          }
        </div>

        @if (verified() !== true) {
          @if (!codeSent()) {
            <p class="m-0 text-secondary text-sm">{{ 'phone_verify.intro' | translate }}</p>
            <div>
              <button mat-raised-button color="primary" type="button" data-testid="phone-send" [disabled]="busy()" (click)="send()">
                {{ 'phone_verify.send' | translate }}
              </button>
            </div>
          } @else {
            <form class="flex flex-col sm:flex-row gap-2 sm:items-start" (submit)="$event.preventDefault(); confirm()">
              <mat-form-field class="flex-auto">
                <mat-label>{{ 'sign_in.sms.code' | translate }}</mat-label>
                <input
                  #codeInput
                  matInput
                  name="phone_code"
                  inputmode="numeric"
                  autocomplete="one-time-code"
                  pattern="[0-9]*"
                  required
                  data-testid="phone-code"
                  [attr.maxlength]="codeLength"
                  [value]="code()"
                  [disabled]="busy()"
                  (input)="code.set(normalizeCode(codeInput.value)); codeInput.value = code()" />
                <mat-hint>{{ 'phone_verify.code_hint' | translate: { phone: number } }}</mat-hint>
              </mat-form-field>
              <button mat-raised-button color="primary" type="submit" class="mt-2" data-testid="phone-confirm" [disabled]="busy() || code().length !== codeLength">
                {{ 'phone_verify.confirm' | translate }}
              </button>
              <button mat-button type="button" class="mt-2" data-testid="phone-resend" [disabled]="busy() || timer.seconds() > 0" (click)="send()">
                {{ 'sign_in.sms.resend' | translate }}
              </button>
            </form>
            <p class="m-0 text-secondary text-sm" aria-live="polite">
              @if (timer.seconds() > 0) {
                {{ 'sign_in.sms.resend_in' | translate: { seconds: timer.seconds() } }}
              }
            </p>
          }
        }
      } @else {
        <p class="m-0 text-secondary" data-testid="phone-missing">{{ 'phone_verify.missing' | translate }}</p>
      }

      @if (errorKey(); as key) {
        <p class="m-0 text-red-600 text-sm" role="alert" data-testid="phone-error">{{ key | translate }}</p>
      }
    </div>
  `
})
export class PhoneSettingsComponent {
  private readonly auth = inject(AuthClient);
  private readonly reauth = inject(ReauthService);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);

  protected readonly codeLength = SMS_CODE_LENGTH;
  protected readonly normalizeCode = normalizeSmsCode;

  /** Number of the profile, as the session knows it. */
  readonly phone = computed(() => {
    const value = this.auth.user()?.['phone'];
    return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
  });

  /** The number was proven on this page, for the number shown. */
  private readonly provenFor = signal<string | null>(null);

  /**
   * True / false when known; null when the session payload does not say
   * (`phone_verified_at` is not part of it today) and nothing was proven
   * on this page.
   */
  readonly verified = computed<boolean | null>(() => {
    if (this.provenFor() !== null && this.provenFor() === this.phone()) {
      return true;
    }
    const user = this.auth.user();
    if (user && 'phone_verified_at' in user) {
      return user['phone_verified_at'] !== null && user['phone_verified_at'] !== false;
    }
    return null;
  });

  readonly codeSent = signal(false);
  readonly code = signal('');
  readonly busy = signal(false);
  readonly errorKey = signal<string | null>(null);
  readonly timer = new ResendTimer(inject(DestroyRef));

  /** Sends (or sends again) a code to the number of the profile. */
  async send(): Promise<void> {
    if (this.busy() || this.timer.seconds() > 0) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);
    const { error } = await this.auth.challengePhone();
    this.busy.set(false);

    if (error) {
      this.errorKey.set(error.code === 'invalid_phone' ? 'phone_verify.errors.invalid_phone' : signInErrorKey(error));
      if (error.status === 429) {
        this.timer.start(SMS_THROTTLED_SECONDS);
      }
      return;
    }
    this.code.set('');
    this.codeSent.set(true);
    this.timer.start(SMS_RESEND_SECONDS);
    afterNextRender(
      () => this.host.nativeElement.querySelector<HTMLInputElement>('[data-testid="phone-code"]')?.focus(),
      { injector: this.injector }
    );
  }

  async confirm(): Promise<void> {
    if (this.busy() || this.code().length !== SMS_CODE_LENGTH) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);
    const token = this.code();
    const { data, error } = await this.reauth.run(() => this.auth.verifyPhone({ token }));
    this.busy.set(false);
    this.code.set('');

    if (error || !data?.phone_verified) {
      this.errorKey.set(signInErrorKey(error) ?? 'sign_in.errors.generic');
      return;
    }
    this.timer.stop();
    this.codeSent.set(false);
    this.provenFor.set(this.phone());
    this.snackBar.open(this.translate.instant('phone_verify.done'), this.translate.instant('global.close'), { duration: 5000 });
  }
}
