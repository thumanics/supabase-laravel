import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type ApiKeyKind = 'publishable' | 'secret';

/** A project API key as the API lists it: its prefix, never the key. */
export interface ProjectApiKey {
  id: number;
  name: string;
  kind: ApiKeyKind;
  prefix: string;
  status: 'active' | 'expired' | 'revoked';
  expires_at: string | null;
  revoked_at: string | null;
  last_used_at: string | null;
  created_at: string | null;
}

/** The answer of a creation: the only one that carries the key, once. */
export interface CreatedProjectApiKey extends ProjectApiKey {
  key: string;
}

export interface ApiKeysMeta {
  available: boolean;
  reason: 'single_mode' | 'no_project' | null;
  project: { ref: string; name: string } | null;
  api_url: string;
  rest_url: string;
  jwks_url: string;
  key_required: boolean;
}

export interface ApiKeysOverview {
  keys: ProjectApiKey[];
  meta: ApiKeysMeta;
}

export interface ApiKeyInput {
  name: string;
  kind: ApiKeyKind;
  expires_at: string | null;
}

/**
 * `/api/studio/api-keys` (administrators, never with a token): the API keys
 * of the project. Creating and revoking need a recent authentication: the
 * password is asked once and the call retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class ApiKeysService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/api-keys`;

  overview(): Promise<OpsResult<ApiKeysOverview>> {
    return runOps(this.http.get<{ data: ApiKeysOverview }>(this.base), (body) => body.data);
  }

  create(input: ApiKeyInput): Promise<OpsResult<CreatedProjectApiKey>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: CreatedProjectApiKey }>(this.base, input), (body) => body.data));
  }

  revoke(id: number): Promise<OpsResult<ProjectApiKey>> {
    return this.reauth.run(() => runOps(this.http.delete<{ data: ProjectApiKey }>(`${this.base}/${id}`), (body) => body.data));
  }
}
