import { HttpClient } from '@angular/common/http';
import { Injectable, Signal, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { firstValueFrom, map } from 'rxjs';
import { SettingsService } from 'src/app/services/settings.service';
import { AUTH_URL } from '../auth-client/auth-client.config';
import { CaptchaProvider, CaptchaPublicConfig } from './captcha.types';
import { PowChallenge, PowSolving, encodePowToken, solveChallenge } from './pow-solver';

/** Official scripts of the third-party providers, loaded from their own domain only. */
export const CAPTCHA_SCRIPTS: Record<Exclude<CaptchaProvider, 'pow'>, string> = {
  turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
  hcaptcha: 'https://js.hcaptcha.com/1/api.js?render=explicit'
};

/**
 * What the guest forms need to know about the CAPTCHA an administrator
 * switched on (the `captcha` block of the public settings), the challenge of
 * the proof of work, and the script of the other providers.
 */
@Injectable({ providedIn: 'root' })
export class CaptchaService {
  private readonly http = inject(HttpClient);
  private readonly authUrl = inject(AUTH_URL);
  private readonly settings = inject(SettingsService);
  private readonly scripts = new Map<string, Promise<void>>();

  readonly config: Signal<CaptchaPublicConfig | null> = toSignal(
    this.settings.settings$.pipe(map((setting): CaptchaPublicConfig | null => setting?.captcha ?? null)),
    { requireSync: false, initialValue: this.settings.setting?.captcha ?? null }
  ) as Signal<CaptchaPublicConfig | null>;
  /** The forms must carry a token. False while the CAPTCHA is off, and on an API that does not know it. */
  readonly required = computed(() => this.config()?.enabled === true);
  readonly provider = computed<CaptchaProvider>(() => this.config()?.provider ?? 'pow');
  readonly siteKey = computed(() => this.config()?.site_key ?? null);

  /** GET /auth/v1/captcha/challenge (never cached: a challenge is good once). */
  fetchChallenge(): Promise<PowChallenge> {
    return firstValueFrom(this.http.get<PowChallenge>(`${this.authUrl}/captcha/challenge`));
  }

  /** Starts the search for the number of a challenge. */
  solve(challenge: PowChallenge): PowSolving & { token: Promise<string | null> } {
    const solving = solveChallenge(challenge);
    return { ...solving, token: solving.result.then((number) => (number === null ? null : encodePowToken(challenge, number))) };
  }

  /** Loads the script of a provider once (resolved when it is ready, rejected when it cannot load). */
  loadScript(provider: Exclude<CaptchaProvider, 'pow'>): Promise<void> {
    const known = this.scripts.get(provider);
    if (known) {
      return known;
    }
    const loading = new Promise<void>((resolve, reject) => {
      const script = document.createElement('script');
      script.src = CAPTCHA_SCRIPTS[provider];
      script.async = true;
      script.defer = true;
      script.onload = () => resolve();
      script.onerror = () => {
        this.scripts.delete(provider);
        script.remove();
        reject(new Error(`The ${provider} script could not be loaded.`));
      };
      document.head.appendChild(script);
    });
    this.scripts.set(provider, loading);
    return loading;
  }
}
