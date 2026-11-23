import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type AuthHookType = 'postgres' | 'http';
export type AuthHookFailureMode = 'deny' | 'allow';

/** One hook point as the API lists it: never the signing secret. */
export interface AuthHook {
  hook: string;
  enabled: boolean;
  type: AuthHookType;
  target: string | null;
  failure_mode: AuthHookFailureMode;
  default_failure_mode: AuthHookFailureMode;
  timeout_ms: number;
  secret_configured: boolean;
  updated_at: string | null;
}

/** A save or a rotation: the only answers that may carry the secret, once. */
export interface SavedAuthHook extends AuthHook {
  secret?: string;
}

export interface AuthHooksMeta {
  types: AuthHookType[];
  failure_modes: AuthHookFailureMode[];
  timeout_ms: { min: number; max: number; default: number };
  postgres_role: string;
  protected_claims: string[];
}

export interface AuthHooksOverview {
  hooks: AuthHook[];
  meta: AuthHooksMeta;
}

export interface AuthHookSettings {
  enabled: boolean;
  type: AuthHookType;
  target: string;
  failure_mode: AuthHookFailureMode;
  timeout_ms: number;
}

/** What the "test" button shows: the sample event sent and what came back. */
export interface AuthHookTestResult {
  ok: boolean;
  duration_ms: number;
  response: Record<string, unknown> | null;
  reason: string | null;
  detail: string | null;
  event: Record<string, unknown>;
}

/**
 * `/api/studio/auth-hooks` (administrators, never with a token). Saving,
 * renewing the secret and testing need a recent authentication: the password
 * is asked once and the call retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class AuthHooksService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/auth-hooks`;

  overview(): Promise<OpsResult<AuthHooksOverview>> {
    return runOps(this.http.get<{ data: AuthHooksOverview }>(this.base), (body) => body.data);
  }

  save(hook: string, settings: AuthHookSettings): Promise<OpsResult<SavedAuthHook>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: SavedAuthHook }>(`${this.base}/${hook}`, settings), (body) => body.data));
  }

  rotateSecret(hook: string): Promise<OpsResult<SavedAuthHook>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: SavedAuthHook }>(`${this.base}/${hook}/secret`, {}), (body) => body.data));
  }

  test(hook: string): Promise<OpsResult<AuthHookTestResult>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: AuthHookTestResult }>(`${this.base}/${hook}/test`, {}), (body) => body.data));
  }
}
