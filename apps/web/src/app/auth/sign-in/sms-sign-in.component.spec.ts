import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { signal } from '@angular/core';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { AuthClient, AuthError, AuthResult } from 'src/app/core/auth-client';
import { CaptchaService } from 'src/app/core/captcha/captcha.service';
import { SMS_RESEND_SECONDS, SMS_THROTTLED_SECONDS, normalizePhone, normalizeSmsCode, signInErrorKey } from './sign-in-errors';
import { SmsSignInComponent } from './sms-sign-in.component';

const ok = <T>(data: T): Promise<AuthResult<T>> => Promise.resolve({ data, error: null });
const fail = (status: number, code: string): Promise<AuthResult<never>> =>
  Promise.resolve({ data: null, error: new AuthError(code, status, code) });

describe('sign-in by text message', () => {
  describe('helpers', () => {
    it('reads a phone number the way the API does', () => {
      expect(normalizePhone('+33 6 12 34 56 78')).toBe('+33612345678');
      expect(normalizePhone('0033 (6) 12-34.56.78')).toBe('+33612345678');
      expect(normalizePhone('06 12 34 56 78')).toBeNull();
      expect(normalizePhone('+0612345678')).toBeNull();
      expect(normalizePhone('+33 6 12')).toBeNull();
      expect(normalizePhone('')).toBeNull();
      expect(normalizePhone(null)).toBeNull();
    });

    it('keeps the six digits of a code', () => {
      expect(normalizeSmsCode('12 34-56 789')).toBe('123456');
      expect(normalizeSmsCode('abc')).toBe('');
    });

    it('maps the answers of the API to a message', () => {
      expect(signInErrorKey(null)).toBeNull();
      expect(signInErrorKey(new AuthError('', 401, 'invalid_token'))).toBe('sign_in.errors.invalid_token');
      expect(signInErrorKey(new AuthError('', 404, 'disabled'))).toBe('sign_in.errors.disabled');
      expect(signInErrorKey(new AuthError('', 429, 'http_error'))).toBe('sign_in.errors.rate_limited');
      expect(signInErrorKey(new AuthError('', 500, 'whatever'))).toBe('sign_in.errors.generic');
      // A passkey prompt the person closed is not an error to show.
      expect(signInErrorKey(new AuthError('', 0, 'webauthn_cancelled'))).toBeNull();
    });
  });

  describe('SmsSignInComponent with the CAPTCHA on', () => {
    it('keeps the button off until a token is ready and sends the token with the code request', async () => {
      const auth = jasmine.createSpyObj<Pick<AuthClient, 'signInWithOtp' | 'verifyPhoneOtp'>>('AuthClient', ['signInWithOtp', 'verifyPhoneOtp']);
      auth.signInWithOtp.and.callFake(() => ok({ message: 'sent' }));
      const challenge = { algorithm: 'SHA-256', challenge: 'x', salt: 's', maxnumber: 1, signature: 'sig' };
      const captcha = {
        required: signal(true),
        provider: signal('pow'),
        siteKey: signal(null),
        fetchChallenge: () => Promise.resolve(challenge),
        solve: () => ({ result: Promise.resolve(1), cancel: () => undefined, token: Promise.resolve('solved-token') })
      };

      await TestBed.configureTestingModule({
        imports: [SmsSignInComponent, TranslateModule.forRoot()],
        providers: [
          provideNoopAnimations(),
          { provide: AuthClient, useValue: auth },
          { provide: CaptchaService, useValue: captcha },
          { provide: ConnectivityService, useValue: { online: signal(true) } }
        ]
      }).compileComponents();
      const fixture = TestBed.createComponent(SmsSignInComponent);
      fixture.detectChanges();
      const send = (): HTMLButtonElement => fixture.nativeElement.querySelector('[data-testid="sms-send"]');
      const input = fixture.nativeElement.querySelector('[data-testid="sms-phone"]') as HTMLInputElement;
      input.value = '+33612345678';
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();

      expect(send().disabled).toBeTrue();

      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve, 20));
      fixture.detectChanges();
      expect(send().disabled).toBeFalse();

      await fixture.componentInstance.send();
      expect(auth.signInWithOtp).toHaveBeenCalledOnceWith({ phone: '+33612345678', captchaToken: 'solved-token' });
    });
  });

  describe('SmsSignInComponent', () => {
    let auth: jasmine.SpyObj<Pick<AuthClient, 'signInWithOtp' | 'verifyPhoneOtp'>>;
    let fixture: ComponentFixture<SmsSignInComponent>;
    let component: SmsSignInComponent;
    let signedIn: number;
    let unavailable: number;

    const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
    const settle = async (): Promise<void> => {
      fixture.detectChanges();
      await fixture.whenStable();
      fixture.detectChanges();
    };
    const type = (testId: string, value: string): void => {
      const input = element(testId) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    };

    beforeEach(async () => {
      jasmine.clock().install();
      auth = jasmine.createSpyObj('AuthClient', ['signInWithOtp', 'verifyPhoneOtp']);
      auth.signInWithOtp.and.callFake(() => ok({ message: 'sent' }));
      auth.verifyPhoneOtp.and.callFake(() => ok({ user: { id: 1 } }));

      await TestBed.configureTestingModule({
        imports: [SmsSignInComponent, TranslateModule.forRoot()],
        providers: [provideNoopAnimations(), { provide: AuthClient, useValue: auth }]
      }).compileComponents();

      fixture = TestBed.createComponent(SmsSignInComponent);
      component = fixture.componentInstance;
      signedIn = 0;
      unavailable = 0;
      component.signedIn.subscribe(() => signedIn++);
      component.unavailable.subscribe(() => unavailable++);
      fixture.detectChanges();
    });

    afterEach(() => {
      fixture.destroy();
      jasmine.clock().uninstall();
    });

    it('refuses a number that is not international without calling the API', async () => {
      type('sms-phone', '06 12 34 56 78');
      await component.send();
      await settle();

      expect(auth.signInWithOtp).not.toHaveBeenCalled();
      expect(component.step()).toBe('phone');
      expect(element('sms-error')).not.toBeNull();
    });

    it('sends the normalised number, then asks for the code', async () => {
      type('sms-phone', '+33 6 12 34 56 78');
      await component.send();
      await settle();

      expect(auth.signInWithOtp).toHaveBeenCalledOnceWith({ phone: '+33612345678', captchaToken: null });
      expect(component.step()).toBe('code');
      expect(component.sentTo()).toBe('+33612345678');
      const code = element('sms-code') as HTMLInputElement;
      expect(code.getAttribute('autocomplete')).toBe('one-time-code');
      expect(code.getAttribute('inputmode')).toBe('numeric');
    });

    it('opens the session with the six digits', async () => {
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();

      type('sms-code', '12a3456789');
      expect(component.code()).toBe('123456');
      await component.verify();

      expect(auth.verifyPhoneOtp).toHaveBeenCalledOnceWith({ phone: '+33612345678', token: '123456' });
      expect(signedIn).toBe(1);
    });

    it('does not verify an incomplete code', async () => {
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();

      type('sms-code', '123');
      await component.verify();

      expect(auth.verifyPhoneOtp).not.toHaveBeenCalled();
      expect((element('sms-verify') as HTMLButtonElement).disabled).toBeTrue();
    });

    it('says a wrong code is wrong and clears it', async () => {
      auth.verifyPhoneOtp.and.callFake(() => fail(401, 'invalid_token'));
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();
      type('sms-code', '000000');
      await component.verify();
      await settle();

      expect(signedIn).toBe(0);
      expect(component.code()).toBe('');
      expect(component.errorKey()).toBe('sign_in.errors.invalid_token');
      expect(element('sms-error')?.getAttribute('role')).toBe('alert');
    });

    it('allows a new code only after the countdown', async () => {
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();

      expect(component.timer.seconds()).toBe(SMS_RESEND_SECONDS);
      expect((element('sms-resend') as HTMLButtonElement).disabled).toBeTrue();
      await component.resend();
      expect(auth.signInWithOtp).toHaveBeenCalledTimes(1);

      jasmine.clock().tick(1000);
      expect(component.timer.seconds()).toBe(SMS_RESEND_SECONDS - 1);
      jasmine.clock().tick((SMS_RESEND_SECONDS - 1) * 1000);
      fixture.detectChanges();
      expect(component.timer.seconds()).toBe(0);
      expect((element('sms-resend') as HTMLButtonElement).disabled).toBeFalse();

      await component.resend();
      expect(auth.signInWithOtp).toHaveBeenCalledTimes(2);
      expect(component.timer.seconds()).toBe(SMS_RESEND_SECONDS);
    });

    it('waits longer when the API throttles the request', async () => {
      auth.signInWithOtp.and.callFake(() => fail(429, 'http_error'));
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();

      expect(component.step()).toBe('phone');
      expect(component.errorKey()).toBe('sign_in.errors.rate_limited');
      expect(component.timer.seconds()).toBe(SMS_THROTTLED_SECONDS);
    });

    it('tells the login page when the server has the method turned off', async () => {
      auth.signInWithOtp.and.callFake(() => fail(404, 'disabled'));
      type('sms-phone', '+33612345678');
      await component.send();

      expect(unavailable).toBe(1);
      expect(component.step()).toBe('phone');
    });

    it('goes back to the number', async () => {
      type('sms-phone', '+33612345678');
      await component.send();
      await settle();
      component.changeNumber();
      await settle();

      expect(component.step()).toBe('phone');
      expect(component.code()).toBe('');
      expect((element('sms-phone') as HTMLInputElement).value).toBe('+33612345678');
    });
  });
});
