import { AuthError } from 'src/app/core/auth-client';

/** Codes of packages/auth with their own message under `sign_in.errors.*` (fr / en / pt). */
const KNOWN_CODES = [
  'disabled',
  'invalid_token',
  'invalid_passkey',
  'invalid_code',
  'invalid_phone',
  'sms_failed',
  'user_blocked',
  'user_banned',
  'sso_provider_not_found',
  'invalid_redirect',
  'provider_unreachable',
  'provider_misconfigured',
  'validation_failed',
  'aal2_required',
  'reauthentication_required',
  'not_found',
  'session_expired',
  'network_error',
  'webauthn_exists',
  'webauthn_unavailable',
  'webauthn_failed',
  'captcha_required',
  'captcha_invalid',
  'captcha_unavailable'
];

/**
 * Translation key of a failed sign-in or passkey / phone action. Null when
 * there is nothing to say: no error, or a passkey prompt the person closed.
 */
export function signInErrorKey(error: AuthError | null | undefined): string | null {
  if (!error || error.code === 'webauthn_cancelled') {
    return null;
  }
  if (error.status === 429) {
    return 'sign_in.errors.rate_limited';
  }
  return KNOWN_CODES.includes(error.code) ? `sign_in.errors.${error.code}` : 'sign_in.errors.generic';
}

/** The server has this method turned off (404 `disabled`). */
export function isMethodDisabled(error: AuthError | null | undefined): boolean {
  return error?.code === 'disabled';
}

/**
 * The number as the API reads it (PhoneOtpService::normalize): spaces,
 * dots, dashes and brackets dropped, `00` for `+`, then E.164. Null when it
 * is not an international number.
 */
export function normalizePhone(value: string | null | undefined): string | null {
  let digits = (value ?? '').replace(/[\s().-]+/g, '');
  if (digits.startsWith('00')) {
    digits = '+' + digits.slice(2);
  }
  return /^\+[1-9]\d{6,14}$/.test(digits) ? digits : null;
}

/** Digits only, at most `length` (the codes of the text messages have six). */
export function normalizeSmsCode(value: string, length = SMS_CODE_LENGTH): string {
  return value.replace(/\D+/g, '').slice(0, length);
}

export const SMS_CODE_LENGTH = 6;
/** Wait before a new code may be asked: the API allows three a minute per number. */
export const SMS_RESEND_SECONDS = 30;
/** Wait after the API answered 429 (its window is one minute). */
export const SMS_THROTTLED_SECONDS = 60;
