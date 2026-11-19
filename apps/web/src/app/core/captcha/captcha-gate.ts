import { Signal, computed, inject, signal } from '@angular/core';
import { CaptchaService } from './captcha.service';

/**
 * What a form keeps of its CAPTCHA: the token the `vex-captcha` it hosts
 * emitted, and whether the form may be submitted (the CAPTCHA is off, or a
 * token is ready). Create it as a field of the component.
 *
 *   readonly captcha = new CaptchaGate();
 *   <vex-captcha (token)="captcha.token.set($event)" />
 *   [disabled]="!captcha.ready()"
 */
export class CaptchaGate {
  private readonly service = inject(CaptchaService);

  readonly token = signal<string | null>(null);
  readonly ready: Signal<boolean> = computed(() => !this.service.required() || this.token() !== null);

  /** The token to send with the request, `null` when the CAPTCHA is off. */
  value(): string | null {
    return this.service.required() ? this.token() : null;
  }
}
