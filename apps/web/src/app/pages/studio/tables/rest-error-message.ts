import { RestError } from 'src/app/core/data-client/rest-types';

/** A translation key with its parameters, ready for `translate.instant`. */
export interface ErrorMessage {
  key: string;
  params?: Record<string, string>;
}

/**
 * User-facing message of a failed /rest/v1 request. A refusal by a row
 * policy (PostgreSQL 42501, HTTP 403) gets its own wording: the
 * administrator works under their own RLS role, so a refusal is expected
 * behaviour, not a breakdown.
 *
 * Source of the codes: https://supabase.com/docs/guides/api/rest/postgrest-error-codes
 */
export function restErrorMessage(
  error: RestError | null,
  status: number
): ErrorMessage {
  if (error?.code === '42501' || status === 403) {
    return { key: 'studio_tables.errors.policy_denied' };
  }
  if (status === 401) {
    return { key: 'studio_tables.errors.unauthenticated' };
  }
  if (status === 0) {
    return { key: 'studio_tables.errors.network' };
  }
  if (error?.message) {
    return {
      key: 'studio_tables.errors.api',
      params: { message: error.message, code: error.code }
    };
  }
  return { key: 'studio_tables.errors.generic' };
}
