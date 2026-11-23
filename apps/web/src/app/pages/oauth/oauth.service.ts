import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps, toParams } from '../studio/ops/ops-http';

/** The query parameters of an authorization request that the consent page forwards. */
export const AUTHORIZATION_PARAMS = [
  'client_id',
  'redirect_uri',
  'response_type',
  'scope',
  'state',
  'code_challenge',
  'code_challenge_method',
  'resource'
] as const;

export type AuthorizationParams = Partial<Record<(typeof AUTHORIZATION_PARAMS)[number], string>>;

/** What the consent page shows, as the API validated it. */
export interface ConsentContext {
  client: {
    id: string;
    name: string;
    /** Registered by itself (RFC 7591): nobody vouches for it. */
    dynamic: boolean;
    confidential: boolean;
  };
  /** The scopes that can really be granted to this account. */
  scopes: string[];
  /** Where the user is sent back after the decision. */
  redirect_host: string;
}

/** An OAuth application the account authorised. */
export interface AuthorizedApplication {
  id: string;
  name: string;
  dynamic: boolean;
  scopes: string[];
  authorized_at: string | null;
  last_used_at: string | null;
}

/**
 * The session side of the OAuth server (`/api/oauth/...`): the consent
 * context and decision, and the account's authorised applications.
 */
@Injectable({ providedIn: 'root' })
export class OAuthService {
  private readonly http = inject(HttpClient);
  private readonly base = `${inject(OPS_API_URL)}/oauth`;

  context(params: AuthorizationParams): Promise<OpsResult<ConsentContext>> {
    return runOps(this.http.get<{ data: ConsentContext }>(`${this.base}/authorization`, { params: toParams(params) }), (body) => body.data);
  }

  /** The URL to send the browser to: the client's redirect_uri with a code, or an error. */
  decide(params: AuthorizationParams, decision: 'allow' | 'deny'): Promise<OpsResult<string>> {
    return runOps(this.http.post<{ data: { redirect: string } }>(`${this.base}/authorize/decision`, { ...params, decision }), (body) => body.data.redirect);
  }

  applications(): Promise<OpsResult<AuthorizedApplication[]>> {
    return runOps(this.http.get<{ data: AuthorizedApplication[] }>(`${this.base}/applications`), (body) => body.data);
  }

  revokeApplication(id: string): Promise<OpsResult<{ revoked: number }>> {
    return runOps(this.http.delete<{ data: { revoked: number } }>(`${this.base}/applications/${id}`), (body) => body.data);
  }
}
