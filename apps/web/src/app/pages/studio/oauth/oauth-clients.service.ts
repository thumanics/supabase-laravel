import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** An OAuth client as the API lists it: never its secret. */
export interface OAuthClient {
  id: string;
  name: string;
  type: 'public' | 'confidential';
  /** Registered by itself (RFC 7591) rather than by an administrator. */
  dynamic: boolean;
  redirect_uris: string[];
  allowed_scopes: string[];
  revoked: boolean;
  revoked_at: string | null;
  created_at: string | null;
  active_tokens: number;
}

/** The creation answer: the only time the secret of a confidential client is shown. */
export interface CreatedOAuthClient extends OAuthClient {
  client_secret?: string;
}

export interface OAuthClientsOverview {
  clients: OAuthClient[];
  scopes: string[];
}

export interface NewOAuthClient {
  name: string;
  type: 'public' | 'confidential';
  redirect_uris: string[];
  allowed_scopes: string[];
}

/**
 * `/api/studio/oauth/clients` (administrators, never with a token). Creating
 * and revoking need a recent authentication: the password is asked once and
 * the call retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class OAuthClientsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/oauth/clients`;

  overview(): Promise<OpsResult<OAuthClientsOverview>> {
    return runOps(this.http.get<{ data: OAuthClientsOverview }>(this.base), (body) => body.data);
  }

  create(client: NewOAuthClient): Promise<OpsResult<CreatedOAuthClient>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: CreatedOAuthClient }>(this.base, client), (body) => body.data));
  }

  revoke(id: string): Promise<OpsResult<OAuthClient>> {
    return this.reauth.run(() => runOps(this.http.delete<{ data: OAuthClient }>(`${this.base}/${id}`), (body) => body.data));
  }
}
