import { HttpErrorResponse } from '@angular/common/http';

/**
 * Why the server refused a device (step 6). `reason` is the machine-readable key
 * the synchronisation endpoints add to a 401 / 403 (`RefusalReason` middleware
 * of packages/sync); the other shapes the account gates answer with (the Data
 * API and /api carry the same facts in `is_blocked`, `code: user_banned`, or
 * inside the `details` text of a PostgREST-shaped error) are understood too, so
 * the same decision is taken whichever endpoint noticed first.
 *
 *  - `blocked`    the account was blocked by an administrator;
 *  - `banned`     a temporary ban is running;
 *  - `signed_out` the credential is not accepted any more (revoked, expired,
 *                 signed out elsewhere, account deleted);
 *  - `forbidden`  signed in, but not allowed (for a pull: a table whose
 *                 permission was taken away).
 */
export type RefusalReason = 'blocked' | 'banned' | 'signed_out' | 'forbidden';

export interface Refusal {
  reason: RefusalReason;
  /** `banned` only: when the ban ends (ISO), when the server said. */
  bannedUntil: string | null;
}

const REASONS: readonly string[] = ['blocked', 'banned', 'signed_out', 'forbidden'];

function plain(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

/** The decoded `details` of a PostgREST-shaped error (JSON text), or an empty object. */
function detailsOf(body: Record<string, unknown>): Record<string, unknown> {
  const details = body['details'];
  if (typeof details !== 'string') {
    return {};
  }
  try {
    return plain(JSON.parse(details));
  } catch {
    return {};
  }
}

/** What an HTTP error says about the state of the account, or null when it says nothing of the sort. */
export function refusalOf(error: unknown): Refusal | null {
  if (!(error instanceof HttpErrorResponse) || (error.status !== 401 && error.status !== 403)) {
    return null;
  }
  const body = plain(error.error);
  const details = detailsOf(body);
  const until = (typeof body['banned_until'] === 'string' ? body['banned_until'] : typeof details['banned_until'] === 'string' ? details['banned_until'] : null) as
    | string
    | null;

  const named = body['reason'];
  if (typeof named === 'string' && REASONS.includes(named)) {
    return { reason: named as RefusalReason, bannedUntil: until };
  }
  if (error.status === 401) {
    return { reason: 'signed_out', bannedUntil: null };
  }
  if (body['is_blocked'] === true || details['is_blocked'] === true) {
    return { reason: 'blocked', bannedUntil: null };
  }
  if (body['code'] === 'user_banned' || details['code'] === 'user_banned') {
    return { reason: 'banned', bannedUntil: until };
  }
  const step = body['otp_required'] === true || details['otp_required'] === true || details['aal_required'] === true || body['aal_required'] === true;
  if (!step && body['code'] === '42501') {
    return { reason: 'forbidden', bannedUntil: null };
  }
  return null;
}
