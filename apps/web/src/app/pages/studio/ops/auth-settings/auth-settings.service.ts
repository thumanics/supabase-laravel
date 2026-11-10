import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { AUTH_URL } from 'src/app/core/auth-client';
import { OpsResult, runOps } from '../ops-http';

/**
 * The auth settings an administrator changes at runtime, the "General
 * configuration" page of the Supabase dashboard
 * (https://supabase.com/docs/guides/auth/general-configuration). Mirrors
 * `SupabaseLaravel\Auth\Settings\AuthSettings` key for key.
 */
export interface AuthSettingsValues {
  signup_enabled: boolean;
  password_min_length: number;
  mfa_required_for_admins: boolean;
  session_idle_minutes: number;
  session_max_minutes: number | null;
  jwt_ttl_seconds: number;
  refresh_ttl_minutes: number;
  external_providers: string[];
}

export interface AuthSettingsMeta {
  /** Values of config/supabase-auth.php, before any override. */
  defaults: AuthSettingsValues;
  /** Keys stored in the database. */
  overridden: (keyof AuthSettingsValues)[];
  /** Providers with credentials in config/services.php. */
  available_providers: string[];
}

export interface AuthSettingsState {
  values: AuthSettingsValues;
  meta: AuthSettingsMeta;
}

interface AuthSettingsResponse {
  data: AuthSettingsValues;
  meta: AuthSettingsMeta;
}

const toState = (body: AuthSettingsResponse): AuthSettingsState => ({
  values: body.data,
  meta: body.meta
});

/** GET / PUT {auth}/admin/settings (packages/auth, administrators only). */
@Injectable({ providedIn: 'root' })
export class AuthSettingsService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(AUTH_URL)}/admin/settings`;

  load(): Promise<OpsResult<AuthSettingsState>> {
    return runOps(this.http.get<AuthSettingsResponse>(this.url), toState);
  }

  /** Partial update: only the keys given are stored. */
  update(values: Partial<AuthSettingsValues>): Promise<OpsResult<AuthSettingsState>> {
    return runOps(this.http.put<AuthSettingsResponse>(this.url, values), toState);
  }
}
