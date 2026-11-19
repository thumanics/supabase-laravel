import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** `brick` is switchable here, `auth` is set in Authentication, `core` is always on. */
export type FeatureKind = 'brick' | 'auth' | 'core';

/**
 * One brick of the platform, as `GET /api/studio/features` describes it
 * (App\Services\Studio\PlatformFeatures). Not a runtime module.
 */
export interface PlatformFeature {
  key: string;
  kind: FeatureKind;
  enabled: boolean;
  /** On here, yet off in the environment (.env): the brick does nothing until it is changed there. */
  locked: boolean;
  /** Bricks that must be on (hard). */
  requires: string[];
  /** Bricks it works better with (soft, never blocks). */
  soft: string[];
  /** Bricks that need it, directly or not. */
  dependents: string[];
  /** Sidebar slugs hidden while it is off. */
  menus: string[];
  /** Its own screen. */
  route: string | null;
  icon: string;
  /** Where an `auth` switch is set. */
  link: string | null;
}

export interface PlatformFeaturesState {
  features: PlatformFeature[];
  /** Keys whose state changed with the last write. */
  changed: string[];
}

/**
 * `/api/studio/features` (administrators). The write needs a recent
 * authentication (`reauthentication_required`: see ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class FeaturesService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/studio/features`;

  load(): Promise<OpsResult<PlatformFeaturesState>> {
    return runOps(this.http.get<{ data: PlatformFeaturesState }>(this.url), (body) => body.data);
  }

  /** `cascade`: also switch the bricks that depend on it (off) or that it needs (on). */
  set(key: string, enabled: boolean, cascade: boolean): Promise<OpsResult<PlatformFeaturesState>> {
    return runOps(this.http.put<{ data: PlatformFeaturesState }>(`${this.url}/${encodeURIComponent(key)}`, { enabled, cascade }), (body) => body.data);
  }
}
