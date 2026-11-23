import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../../studio/ops/ops-http';

export type AccessTokenStatus = 'active' | 'expired' | 'revoked';

/** A personal access token as the API lists it: never the token itself. */
export interface AccessToken {
  id: string;
  name: string;
  /** First characters of the token, to recognise it. */
  prefix: string;
  scopes: string[];
  tables: string[] | null;
  buckets: string[] | null;
  ip_allowlist: string[] | null;
  status: AccessTokenStatus;
  expires_at: string;
  last_used_at: string | null;
  last_used_ip: string | null;
  revoked_at: string | null;
  created_at: string | null;
}

/** The creation answer: the only time the token is shown. */
export interface CreatedAccessToken extends AccessToken {
  token: string;
}

export interface AccessTokenScopes {
  scopes: string[];
  max_days: number;
  rate_limit: number;
}

export interface NewAccessToken {
  name: string;
  expires_at: string;
  scopes: string[];
  tables?: string[];
  buckets?: string[];
  ip_allowlist?: string[];
}

/** Scopes that restrict to tables, and to buckets (the others cannot be). */
export const TABLE_SCOPES = ['rest:read', 'rest:write', 'graphql', 'sync'];
export const BUCKET_SCOPES = ['storage:read', 'storage:write'];

/** Splits a comma / space / new line separated list, dropping blanks and duplicates. */
export function splitList(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map((item) => item.trim()).filter((item) => item !== ''))];
}

/**
 * `/api/access-tokens` (the account's own tokens) and, for an administrator,
 * `/api/users/{slug}/access-tokens`. Creating needs a recent authentication.
 */
@Injectable({ providedIn: 'root' })
export class AccessTokensService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/access-tokens`;
  private readonly users = `${inject(OPS_API_URL)}/users`;

  scopes(): Promise<OpsResult<AccessTokenScopes>> {
    return runOps(this.http.get<{ data: AccessTokenScopes }>(`${this.base}/scopes`), (body) => body.data);
  }

  list(): Promise<OpsResult<AccessToken[]>> {
    return runOps(this.http.get<{ data: AccessToken[] }>(this.base), (body) => body.data);
  }

  create(token: NewAccessToken): Promise<OpsResult<CreatedAccessToken>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: CreatedAccessToken }>(this.base, token), (body) => body.data));
  }

  revoke(id: string): Promise<OpsResult<AccessToken>> {
    return runOps(this.http.delete<{ data: AccessToken }>(`${this.base}/${id}`), (body) => body.data);
  }

  listForUser(slug: string): Promise<OpsResult<AccessToken[]>> {
    return runOps(this.http.get<{ data: AccessToken[] }>(`${this.users}/${encodeURIComponent(slug)}/access-tokens`), (body) => body.data);
  }

  revokeForUser(slug: string, id: string): Promise<OpsResult<AccessToken>> {
    return runOps(this.http.delete<{ data: AccessToken }>(`${this.users}/${encodeURIComponent(slug)}/access-tokens/${id}`), (body) => body.data);
  }
}
