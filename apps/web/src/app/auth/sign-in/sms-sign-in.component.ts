import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, Injector, afterNextRender, inject, output, signal, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from 'src/app/core/auth-client';
import { CaptchaComponent } from 'src/app/core/captcha/captcha.component';
import { CaptchaGate } from 'src/app/core/captcha/captcha-gate';
import { ResendTimer } from './resend-timer';
import {
  SMS_CODE_LENGTH,
  SMS_RESEND_SECONDS,
  SMS_THROTTLED_SECONDS,
  isMethodDisabled,
  normalizePhone,
  normalizeSmsCode,
  signInErrorKey
} from './sign-in-errors';

/**
 * Sign-in with a code sent by text message, on the login page: the phone
 * number, then the six digits (POST /auth/v1/otp, then /otp/verify).
 *
 * The API answers the same whether the number has an account or not, so
 * the second step says "if this number is known". A new code may be asked
 * after a countdown; the API's own limits (429) lengthen it.
 */
@Component({
  selector: 'vex-sms-sign-in',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatFormFieldModule, MatInputModule, TranslateModule, CaptchaComponent],
  template: `
    @if (step() === 'phone') {
      <form class="flex flex-col" novalidate (submit)="$event.preventDefault(); send()">
        <p class="body-2 text-secondary mt-0 mb-4">{{ 'sign_in.sms.intro' | translate }}</p>
        <mat-form-field>
          <mat-label>{{ 'sign_in.sms.phone' | translate }}</mat-label>
          <input
            #phoneInput
            matInput
            type="tel"
            name="phone"
            inputmode="tel"
            autocomplete="tel"
            maxlength="32"
            required
            placeholder="+33612345678"
            data-testid="sms-phone"
            [value]="phone()"
            [disabled]="busy()"
            (input)="phone.set(phoneInput.value); invalidPhone.set(false)" />
          <mat-hint>{{ 'sign_in.sms.phone_hint' | translate }}</mat-hint>
        </mat-form-field>
        @if (invalidPhone()) {
          <p class="text-red-600 text-sm mt-2 mb-0" role="alert" data-testid="sms-error">{{ 'sign_in.sms.phone_invalid' | translate }}</p>
        }
        @if (errorKey(); as key) {
          <p class="text-red-600 text-sm mt-2 mb-0" role="alert" data-testid="sms-error">{{ key | translate }}</p>
        }
        <vex-captcha class="mt-3" (token)="captcha.token.set($event)" />
        <button mat-flat-button color="primary" type="submit" class="mt-4 w-full" data-testid="sms-send" [disabled]="busy() || phone().trim() === '' || !captcha.ready()">
          {{ 'sign_in.sms.send' | translate }}
        </button>
      </form>
    } @else {
      <form class="flex flex-col" novalidate (submit)="$event.preventDefault(); verify()">
        <p class="body-2 text-secondary mt-0 mb-4" data-testid="sms-sent">{{ 'sign_in.sms.sent' | translate: { phone: sentTo() } }}</p>
        <mat-form-field>
          <mat-label>{{ 'sign_in.sms.code' | translate }}</mat-label>
          <input
            #codeInput
            matInput
            name="code"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern="[0-9]*"
            required
            data-testid="sms-code"
            [attr.maxlength]="codeLength"
            [value]="code()"
            [disabled]="busy()"
            (input)="code.set(normalizeCode(codeInput.value)); codeInput.value = code()" />
          <mat-hint>{{ 'sign_in.sms.code_hint' | translate }}</mat-hint>
        </mat-form-field>
        @if (errorKey(); as key) {
          <p class="text-red-600 text-sm mt-2 mb-0" role="alert" data-testid="sms-error">{{ key | translate }}</p>
        }
        <button mat-flat-button color="primary" type="submit" class="mt-4 w-full" data-testid="sms-verify" [disabled]="busy() || code().length !== codeLength">
          {{ 'sign_in.sms.verify' | translate }}
        </button>
        <vex-captcha class="mt-3" (token)="captcha.token.set($event)" />
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-2">
          <button mat-button type="button" data-testid="sms-resend" [disabled]="busy() || timer.seconds() > 0 || !captcha.ready()" (click)="resend()">
            {{ 'sign_in.sms.resend' | translate }}
          </button>
          <span class="text-secondary text-sm" aria-live="polite" data-testid="sms-countdown">
            @if (timer.seconds() > 0) {
              {{ 'sign_in.sms.resend_in' | translate: { seconds: timer.seconds() } }}
            }
          </span>
        </div>
        <button mat-button type="button" class="self-start" [disabled]="busy()" (click)="changeNumber()">
          {{ 'sign_in.sms.change_number' | translate }}
        </button>
      </form>
    }
  `
})
export class SmsSignInComponent {
  private readonly auth = inject(AuthClient);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  private readonly captchaView = viewChild(CaptchaComponent);
  /** The CAPTCHA asked before a code is sent (the token is spent by each request). */
  protected readonly captcha = new CaptchaGate();

  /** The session is open. */
  readonly signedIn = output<void>();
  /** The server has the method turned off: the login page stops offering it. */
  readonly unavailable = output<void>();

  protected readonly codeLength = SMS_CODE_LENGTH;
  protected readonly normalizeCode = normalizeSmsCode;

  readonly step = signal<'phone' | 'code'>('phone');
  readonly phone = signal('');
  /** The number the code went to, as the API reads it. */
  readonly sentTo = signal('');
  readonly code = signal('');
  readonly busy = signal(false);
  readonly invalidPhone = signal(false);
  readonly errorKey = signal<string | null>(null);
  readonly timer = new ResendTimer(inject(DestroyRef));

  async send(): Promise<void> {
    const phone = normalizePhone(this.phone());
    this.errorKey.set(null);
    this.invalidPhone.set(phone === null);
    if (phone === null || this.busy()) {
      return;
    }
    if (await this.request(phone)) {
      this.sentTo.set(phone);
      this.code.set('');
      this.step.set('code');
      this.focus('sms-code');
    } else {
      this.captchaView()?.reset();
    }
  }

  async resend(): Promise<void> {
    if (this.busy() || this.timer.seconds() > 0) {
      return;
    }
    this.errorKey.set(null);
    this.code.set('');
    await this.request(this.sentTo());
    // The token went with this request, whatever the answer: a new one for the next.
    this.captchaView()?.reset();
    this.focus('sms-code');
  }

  async verify(): Promise<void> {
    if (this.busy() || this.code().length !== SMS_CODE_LENGTH) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);
    const { error } = await this.auth.verifyPhoneOtp({ phone: this.sentTo(), token: this.code() });
    this.busy.set(false);

    if (error) {
      this.code.set('');
      this.errorKey.set(signInErrorKey(error));
      if (isMethodDisabled(error)) {
        this.unavailable.emit();
      }
      this.focus('sms-code');
      return;
    }
    this.timer.stop();
    this.signedIn.emit();
  }

  changeNumber(): void {
    this.timer.stop();
    this.errorKey.set(null);
    this.code.set('');
    this.step.set('phone');
    this.focus('sms-phone');
  }

  /** Asks the API for a code; true when it accepted the request. */
  private async request(phone: string): Promise<boolean> {
    this.busy.set(true);
    const { error } = await this.auth.signInWithOtp({ phone, captchaToken: this.captcha.value() });
    this.busy.set(false);

    if (error) {
      this.errorKey.set(signInErrorKey(error));
      if (error.status === 429) {
        this.timer.start(SMS_THROTTLED_SECONDS);
      }
      if (isMethodDisabled(error)) {
        this.unavailable.emit();
      }
      return false;
    }
    this.timer.start(SMS_RESEND_SECONDS);
    return true;
  }

  private focus(testId: string): void {
    afterNextRender(
      () => this.host.nativeElement.querySelector<HTMLInputElement>(`[data-testid="${testId}"]`)?.focus(),
      { injector: this.injector }
    );
  }
}
