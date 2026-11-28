/**
 * Browser-storage keys that hold something personal to the signed-in account and are removed with the rest of
 * the local state (sign-out, another user, a suspended account, "clear the local copy"):
 *  - `studio_sql_last_query`: the last SQL an administrator ran;
 *  - `resurex_upload_statuses`: names of files being uploaded;
 *  - `resurex_active_jobs`, `resurex_jobs_timestamp`: the background jobs of the account.
 */
export const PERSONAL_STORAGE_KEYS: readonly string[] = [
  'studio_sql_last_query',
  'resurex_upload_statuses',
  'resurex_active_jobs',
  'resurex_jobs_timestamp'
];

/**
 * What is allowed to stay in `localStorage` after a sign-out: preferences and flags that hold nothing about an
 * account. A key that is in neither list is a decision somebody has to make (the test enumerates what remains).
 *  - `locale`: the language; `realtime_driver`, `api_url`: developer overrides;
 *  - `pending_signout_at`: the sign-out the server has not heard of (it MUST stay);
 *  - `timeLeft`: the countdown of the one-time-code page (a number).
 * The return URL of the sign-in (`returnUrl`) is not here: it lives in `sessionStorage`, with the tab
 * (guards/auth.guard.ts).
 */
export const LOCAL_STORAGE_ALLOW_LIST: readonly string[] = ['locale', 'realtime_driver', 'api_url', 'pending_signout_at', 'timeLeft'];

/** Removes the personal keys from `localStorage` and `sessionStorage` (each may be unavailable). */
export function clearPersonalStorage(): void {
  for (const area of ['localStorage', 'sessionStorage'] as const) {
    try {
      for (const key of PERSONAL_STORAGE_KEYS) {
        window[area].removeItem(key);
      }
    } catch {
      // Storage blocked: nothing was written there either.
    }
  }
}
