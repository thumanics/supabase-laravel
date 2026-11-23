import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** A token issuer the Data API and the storage trust. */
export interface ThirdPartyIssuer {
  id: string;
  name: string;
  /** The exact `iss` of its tokens. */
  issuer: string;
  jwks_url: string;
  audiences: string[];
  /** Names of the claims read from a token. */
  claims: { sub: string; email: string | null; role: string | null };
  /** Application roles a token may carry: never an administrator one. */
  allowed_roles: string[];
  /** Tables of the Data API its tokens may reach: none unless listed. */
  tables: string[];
  /** Whether its tokens may reach the storage. */
  storage: boolean;
  enabled: boolean;
  created_at: string | null;
  updated_at: string | null;
}

export interface ThirdPartyIssuersMeta {
  enabled: boolean;
  surfaces: string[];
  algorithms: string[];
  forbidden_roles: string[];
  /** The tables the Data API exposes: what an issuer can be opened to. */
  tables: string[];
}

export interface ThirdPartyIssuersOverview {
  issuers: ThirdPartyIssuer[];
  meta: ThirdPartyIssuersMeta;
}

export interface ThirdPartyIssuerInput {
  name: string;
  issuer: string;
  jwks_url: string;
  audiences: string[];
  claims: { sub: string; email: string | null; role: string | null };
  allowed_roles: string[];
  tables: string[];
  storage: boolean;
  enabled: boolean;
}

/** "a, b\nc" → ["a", "b", "c"]: no empty entry, no duplicate. */
export function splitValues(text: string): string[] {
  return [...new Set(text.split(/[\n,;]+/).map((value) => value.trim()).filter((value) => value !== ''))];
}

/** The stored issuer as the API takes it back (the switch of the list). */
export function issuerInput(issuer: ThirdPartyIssuer, enabled = issuer.enabled): ThirdPartyIssuerInput {
  return {
    name: issuer.name,
    issuer: issuer.issuer,
    jwks_url: issuer.jwks_url,
    audiences: issuer.audiences,
    claims: issuer.claims,
    allowed_roles: issuer.allowed_roles,
    tables: issuer.tables,
    storage: issuer.storage,
    enabled
  };
}

/**
 * `/api/studio/identity-providers/issuers` (administrators, never with a
 * token). Every write needs a recent authentication: the password is asked
 * once and the call retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class IdentityProvidersService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/identity-providers/issuers`;

  overview(): Promise<OpsResult<ThirdPartyIssuersOverview>> {
    return runOps(this.http.get<{ data: ThirdPartyIssuersOverview }>(this.base), (body) => body.data);
  }

  create(input: ThirdPartyIssuerInput): Promise<OpsResult<ThirdPartyIssuer>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: ThirdPartyIssuer }>(this.base, input), (body) => body.data));
  }

  update(id: string, input: ThirdPartyIssuerInput): Promise<OpsResult<ThirdPartyIssuer>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: ThirdPartyIssuer }>(`${this.base}/${encodeURIComponent(id)}`, input), (body) => body.data));
  }

  remove(id: string): Promise<OpsResult<{ id: string }>> {
    return this.reauth.run(() => runOps(this.http.delete(`${this.base}/${encodeURIComponent(id)}`), () => ({ id })));
  }
}
