import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { AUTH_URL } from 'src/app/core/auth-client';
import { CaptchaProvider } from 'src/app/core/captcha/captcha.types';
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
  passkeys_enabled: boolean;
  sms_enabled: boolean;
  sso_enabled: boolean;
  captcha_enabled: boolean;
  captcha_provider: CaptchaProvider;
  session_idle_minutes: number;
  session_max_minutes: number | null;
  jwt_ttl_seconds: number;
  refresh_ttl_minutes: number;
  external_providers: string[];
}

/** A provider the API supports; never a client id or a secret. */
export interface AuthSettingsProvider {
  name: string;
  /** Credentials set on the server (`services.{name}.client_id`). */
  configured: boolean;
  enabled: boolean;
  /** Environment variables the server reads for this provider. */
  env: string[];
}

export interface AuthSettingsMeta {
  /** Values of config/supabase-auth.php, before any override. */
  defaults: AuthSettingsValues;
  /** Keys stored in the database. */
  overridden: (keyof AuthSettingsValues)[];
  /** Providers with credentials in config/services.php. */
  available_providers: string[];
  /** Every supported provider, configured or not (absent on an older API). */
  providers?: AuthSettingsProvider[];
  /** False when laravel/socialite is missing on the server: the OAuth routes answer 404. */
  socialite_installed?: boolean;
  /** Which CAPTCHA providers the server can use (absent on an older API); never a key. */
  captcha?: { providers: { name: CaptchaProvider; configured: boolean }[]; env: string[] };
}

/** Body of the PUT: the changed values, and the keys whose override is removed. */
export type AuthSettingsUpdate = Partial<AuthSettingsValues> & { reset?: (keyof AuthSettingsValues)[] };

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
  private readonly authUrl = inject(AUTH_URL);
  private readonly url = `${this.authUrl}/admin/settings`;

  load(): Promise<OpsResult<AuthSettingsState>> {
    return runOps(this.http.get<AuthSettingsResponse>(this.url), toState);
  }

  /**
   * Partial update: only the keys given are stored; the keys listed in
   * `reset` follow the config (.env) again. Answers 403
   * `reauthentication_required` when the login is older than the window.
   */
  update(values: AuthSettingsUpdate): Promise<OpsResult<AuthSettingsState>> {
    return runOps(this.http.put<AuthSettingsResponse>(this.url, values), toState);
  }

  /** POST {auth}/reauthenticate: proves the password again (opens the `auth.reauth` window). */
  reauthenticate(password: string): Promise<OpsResult<unknown>> {
    return runOps(this.http.post<unknown>(`${this.authUrl}/reauthenticate`, { password }));
  }
}
