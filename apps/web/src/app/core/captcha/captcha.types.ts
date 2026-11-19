/** `captcha` of GET /api/settings: public, never a secret. */
export type CaptchaProvider = 'pow' | 'turnstile' | 'hcaptcha';

export interface CaptchaPublicConfig {
  enabled: boolean;
  provider: CaptchaProvider;
  /** Public key of turnstile / hcaptcha; null for `pow`. */
  site_key: string | null;
}

/** Header the guest forms send the token in (packages/auth, middleware `auth.captcha`). */
export const CAPTCHA_HEADER = 'X-Captcha-Token';

/**
 * Request options carrying the token. Only the auth services call it, for
 * the endpoints that ask for a CAPTCHA: there is deliberately no interceptor
 * that would add the header to every request.
 */
export function captchaOptions(token: string | null | undefined): { headers?: Record<string, string> } {
  return token ? { headers: { [CAPTCHA_HEADER]: token } } : {};
}
