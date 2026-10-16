import { InjectionToken } from '@angular/core';
import { environment } from 'src/environments/environment';

/**
 * Base URL of packages/auth (".../auth/v1"). Defaults to the API host taken
 * from `environment.apiUrl` (".../api" -> ".../auth/v1").
 */
export const AUTH_URL = new InjectionToken<string>('AUTH_URL', {
  providedIn: 'root',
  factory: () => environment.apiUrl.replace(/\/api\/?$/, '') + '/auth/v1'
});

/**
 * GET endpoint that answers 200 for everyone with the state of the session
 * (`{status, user, otp_pending, aal, mfa_required...}`): one call, no 401 in
 * the console for a visitor.
 */
export const AUTH_STATUS_URL = new InjectionToken<string>('AUTH_STATUS_URL', {
  providedIn: 'root',
  factory: () => environment.apiUrl.replace(/\/+$/, '') + '/authenticate'
});

/** BroadcastChannel shared by the tabs of this origin. */
export const AUTH_BROADCAST_CHANNEL = new InjectionToken<string>('AUTH_BROADCAST_CHANNEL', {
  providedIn: 'root',
  factory: () => 'supabase-laravel.auth'
});
