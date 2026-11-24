import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** Audience of a brick: everyone, administrators only (while it is fixed), nobody (data kept). */
export type FeatureState = 'all' | 'admins' | 'off';

/** From the most closed to the most open. */
export const FEATURE_STATES: FeatureState[] = ['off', 'admins', 'all'];

/** `brick` is switchable here, `auth` is set in Authentication, `core` is always on. */
export type FeatureKind = 'brick' | 'auth' | 'core';

/**
 * One brick of the platform, as `GET /api/studio/features` describes it
 * (App\Services\Studio\PlatformFeatures). Not a runtime module.
 */
export interface PlatformFeature {
  key: string;
  kind: FeatureKind;
  /** Not off. */
  enabled: boolean;
  state: FeatureState;
  /** The states the brick offers: an admin screen has `admins` and `off` only. */
  states: FeatureState[];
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
  /** No screen of its own: the tab of Studio › Configuration that sets it. */
  settings_tab?: string | null;
  icon: string;
  /** For administrators only (its screens and routes are in the admin group). */
  admin_only?: boolean;
  /** Where an `auth` switch is set. */
  link: string | null;
  /** Read-only state of the SMS sign-in switch (providers and the counts of 24 hours), null for the others. */
  detail?: {
    providers: { name: string; configured: boolean }[];
    sent_24h: number;
    delivered_24h: number;
    failed_24h: number;
    screen: string;
  } | null;
}

/** Maintenance (Settings › Maintenance): `GET/PUT /api/studio/maintenance`. */
export interface MaintenanceSettings {
  /** Switched on by hand. */
  enabled: boolean;
  /** On at this instant (by hand, or an announced start that has come). */
  active: boolean;
  /** Announced and not started yet. */
  pending: boolean;
  /** One free text for every language. */
  message: string | null;
  messages: { fr: string | null; en: string | null; pt: string | null };
  /** Planned end (ISO 8601). */
  until: string | null;
  /** Announced start (ISO 8601). */
  scheduled_at: string | null;
}

/** What is sent when the card is saved: the whole state. */
export interface MaintenanceUpdate {
  enabled: boolean;
  message: string | null;
  messages: { fr: string | null; en: string | null; pt: string | null };
  until: string | null;
  scheduled_at: string | null;
}

/** Why a brick or an entry is hidden from a role. */
export type HiddenReason = 'brick_off' | 'admin_only' | 'admins_only_now' | 'role_not_allowed';

export interface RoleBrick {
  key: string;
  icon: string;
  route: string | null;
  enabled: boolean;
  state?: FeatureState;
  admin_only: boolean;
  /** On, and not reserved to administrators when the role is not one. */
  reachable: boolean;
  /** One of its entries is in the sidebar of the role. */
  in_sidebar: boolean;
  reason: HiddenReason | null;
}

export interface RoleMenu {
  id: number;
  name: string;
  slug: string;
  icon: string | null;
  route: string | null;
  category_id: number | null;
}

export interface RoleHidden {
  kind: 'brick' | 'menu';
  key: string;
  brick: string | null;
  reason: HiddenReason;
}

/** `GET /api/studio/features/preview?role=`: what a role reaches and sees. */
export interface RolePreview {
  roles: string[];
  role: string;
  bricks: RoleBrick[];
  /** The very list `/api/user-menus` returns for a user of that role. */
  menus: RoleMenu[];
  /** The sidebar by category, in the order of the categories. */
  groups: { category: { id: number; slug: string; name: string; icon: string | null } | null; slugs: string[] }[];
  hidden: RoleHidden[];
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
  private readonly maintenanceUrl = `${inject(OPS_API_URL)}/studio/maintenance`;

  load(): Promise<OpsResult<PlatformFeaturesState>> {
    return runOps(this.http.get<{ data: PlatformFeaturesState }>(this.url), (body) => body.data);
  }

  /** `cascade`: also move the bricks that depend on it (lowering) or that it needs (opening). */
  set(key: string, state: FeatureState, cascade: boolean): Promise<OpsResult<PlatformFeaturesState>> {
    return runOps(this.http.put<{ data: PlatformFeaturesState }>(`${this.url}/${encodeURIComponent(key)}`, { state, cascade }), (body) => body.data);
  }

  loadMaintenance(): Promise<OpsResult<MaintenanceSettings>> {
    return runOps(this.http.get<{ data: MaintenanceSettings }>(this.maintenanceUrl), (body) => body.data);
  }

  saveMaintenance(update: MaintenanceUpdate): Promise<OpsResult<MaintenanceSettings>> {
    return runOps(this.http.put<{ data: MaintenanceSettings }>(this.maintenanceUrl, update), (body) => body.data);
  }

  /** Without a role, the API answers for `user`. */
  preview(role?: string): Promise<OpsResult<RolePreview>> {
    const params = role ? { role } : undefined;
    return runOps(this.http.get<{ data: RolePreview }>(`${this.url}/preview`, { params }), (body) => body.data);
  }
}
