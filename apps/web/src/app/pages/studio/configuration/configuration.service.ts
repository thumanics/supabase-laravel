import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type SettingType = 'bool' | 'int' | 'string' | 'enum' | 'time' | 'email' | 'url' | 'secret';

/** When a change is honoured: the next request, the next scheduler tick, or after a restart. */
export type SettingEffect = 'request' | 'scheduler' | 'restart';

/** Where the effective value comes from: the config files (.env) or the studio. */
export type SettingSource = 'default' | 'studio';

export type SettingValue = boolean | number | string | null;

/**
 * One managed setting, as `GET /api/studio/platform-settings` describes it
 * (App\Services\Studio\PlatformSettings). A secret has neither `value` nor
 * `default`: only `configured`.
 */
export interface PlatformSettingItem {
  key: string;
  type: SettingType;
  /** i18n key of the label. */
  label: string;
  effect: SettingEffect;
  source: SettingSource;
  nullable: boolean;
  min: number | null;
  max: number | null;
  values: string[];
  value?: SettingValue;
  default?: SettingValue;
  /** Secrets: a value is set (from the studio or the .env). */
  configured?: boolean;
  default_configured?: boolean;
  /** Reserved to the platform: shown, not editable in a hosted project. */
  locked?: boolean;
}

export interface PlatformSettingGroup {
  group: string;
  items: PlatformSettingItem[];
}

export interface EnvOnlyItem {
  env: string;
  kind: 'value' | 'boolean' | 'secret';
  value: string | boolean | null;
  configured: boolean | null;
}

export interface EnvOnlyGroup {
  id: string;
  /** i18n keys: why it stays in the environment, how to change it. */
  reason: string;
  how: string;
  items: EnvOnlyItem[];
}

export interface PlatformSettingsState {
  groups: PlatformSettingGroup[];
  env_only: EnvOnlyGroup[];
}

/** Body of the PUT: changed values, keys back to the .env, secrets to clear. */
export interface PlatformSettingsUpdate {
  settings?: Record<string, SettingValue>;
  reset?: string[];
  clear?: string[];
}

/**
 * `/api/studio/platform-settings` (administrators). The writes need a recent
 * authentication (`reauthentication_required`: see ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class ConfigurationService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/studio/platform-settings`;

  load(): Promise<OpsResult<PlatformSettingsState>> {
    return runOps(this.http.get<{ data: PlatformSettingsState }>(this.url), (body) => body.data);
  }

  update(body: PlatformSettingsUpdate): Promise<OpsResult<PlatformSettingsState>> {
    return runOps(this.http.put<{ data: PlatformSettingsState }>(this.url, body), (response) => response.data);
  }

  /** The new Prometheus token: this answer is the only time it is sent. */
  rotateMetricsToken(): Promise<OpsResult<string>> {
    return runOps(this.http.post<{ data: { token: string } }>(`${this.url}/metrics-token`, {}), (body) => body.data.token);
  }
}
