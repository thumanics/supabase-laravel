import { AuthError } from 'src/app/core/auth-client';

/** Codes with their own message under `mfa.errors.*` (fr / en / pt). */
const KNOWN_CODES = [
  'invalid_code',
  'challenge_expired',
  'challenge_required',
  'invalid_challenge',
  'not_found',
  'aal2_required',
  'reauthentication_required',
  'session_expired',
  'rejected',
  'unsupported_factor',
  'network_error'
];

/** Translation key of an AuthClient error (falls back to a generic message). */
export function mfaErrorKey(error: AuthError | null | undefined): string | null {
  if (!error) {
    return null;
  }
  if (error.status === 429) {
    return 'mfa.errors.rate_limited';
  }
  return KNOWN_CODES.includes(error.code) ? `mfa.errors.${error.code}` : 'mfa.errors.generic';
}

/** Keep the digits only, at most six (TOTP codes, RFC 6238 default). */
export function normalizeTotpCode(value: string): string {
  return value.replace(/\D+/g, '').slice(0, 6);
}
