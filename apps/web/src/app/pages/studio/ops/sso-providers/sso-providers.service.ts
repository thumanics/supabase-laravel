import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { AUTH_URL } from 'src/app/core/auth-client';
import { OpsResult, runOps } from '../ops-http';

export type SsoProviderType = 'oidc' | 'saml';

export const OIDC_EMAIL_CLAIMS = ['email', 'preferred_username', 'upn'] as const;

export const SAML_NAME_ID_FORMATS = [
  'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
  'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
  'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent'
] as const;

/** Settings of an OpenID Connect provider. The client secret is written, never read back. */
export interface OidcConfig {
  auto_provision: boolean;
  issuer: string;
  client_id: string;
  /** Only ever sent; the API answers `has_client_secret` instead. */
  client_secret?: string;
  has_client_secret?: boolean;
  scopes: string;
  require_verified_email: boolean;
  email_claim: string;
  /** Claims of the ID token that fill the profile of a new account. */
  claims: { first_name: string; last_name: string };
}

/** Settings every provider has, whatever its protocol. */
export interface SsoCommonConfig {
  /** The login page shows a "Sign in with ..." button for it. */
  show_on_login: boolean;
  /** Role of the accounts it creates; null: the default of the server. Never an administrator role. */
  default_role: string | null;
}

/** Settings of a SAML provider, as stored: read from the metadata document or typed by hand. */
export interface SamlConfig {
  auto_provision: boolean;
  metadata_url: string | null;
  idp_entity_id: string;
  idp_sso_url: string;
  idp_certificates: string[];
  email_attribute: string | null;
  name_id_format: string;
}

/** What the administrator must copy to the identity provider. */
export interface SsoServiceProvider {
  /** OpenID Connect: the redirect URI to allow. */
  redirect_uri?: string;
  /** SAML: entity id, assertion consumer service and metadata of this service provider. */
  entity_id?: string;
  acs_url?: string;
  metadata_url?: string;
}

export interface SsoProvider {
  id: string;
  type: SsoProviderType;
  name: string;
  domains: string[];
  enabled: boolean;
  config: Partial<OidcConfig> & Partial<SamlConfig> & Partial<SsoCommonConfig>;
  service_provider: SsoServiceProvider;
  created_at: string | null;
  updated_at: string | null;
}

/** Body of a create or an update; `type` is only read at creation. */
export interface SsoProviderInput {
  type?: SsoProviderType;
  name: string;
  domains: string[];
  enabled: boolean;
  config: Record<string, unknown>;
}

/**
 * The stored settings as the API takes them back, for an update that
 * changes nothing in them (the switch of the list): the read-only
 * `has_client_secret` is left out, and no secret is sent — the API keeps
 * the stored one while the issuer is the same.
 */
export function editableConfig(provider: SsoProvider): Record<string, unknown> {
  const config: Record<string, unknown> = { ...provider.config };
  delete config['has_client_secret'];
  delete config['client_secret'];
  for (const key of Object.keys(config)) {
    if (config[key] === null) {
      delete config[key];
    }
  }
  return config;
}

/** "a.com, b.org\nc.net" → ["a.com", "b.org", "c.net"]: lower case, no duplicate. */
export function parseDomains(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map((domain) => domain.trim().toLowerCase()).filter((domain) => domain !== ''))];
}

/** Every PEM block of a text area; a lone base64 body is kept as one certificate. */
export function parseCertificates(text: string): string[] {
  const blocks = text.match(/-----BEGIN CERTIFICATE-----[\s\S]*?-----END CERTIFICATE-----/g);
  if (blocks) {
    return blocks.map((block) => block.trim());
  }
  return text.trim() === '' ? [] : [text.trim()];
}

/**
 * Identity providers of the single sign-on (packages/auth
 * `/auth/v1/admin/sso/providers`, administrators only). Every write needs a
 * recent authentication: when the API answers `reauthentication_required`
 * the password is asked once and the write is retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class SsoProvidersService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly url = `${inject(AUTH_URL)}/admin/sso/providers`;

  list(): Promise<OpsResult<SsoProvider[]>> {
    return runOps(this.http.get<{ providers: SsoProvider[] }>(this.url), (body) => body.providers ?? []);
  }

  create(input: SsoProviderInput): Promise<OpsResult<SsoProvider>> {
    return this.reauth.run(() => runOps(this.http.post<SsoProvider>(this.url, input)));
  }

  update(id: string, input: SsoProviderInput): Promise<OpsResult<SsoProvider>> {
    return this.reauth.run(() => runOps(this.http.put<SsoProvider>(this.one(id), input)));
  }

  /** Turns a provider on or off, its settings unchanged. */
  setEnabled(provider: SsoProvider, enabled: boolean): Promise<OpsResult<SsoProvider>> {
    return this.update(provider.id, {
      name: provider.name,
      domains: provider.domains,
      enabled,
      config: editableConfig(provider)
    });
  }

  remove(id: string): Promise<OpsResult<{ id: string }>> {
    return this.reauth.run(() => runOps(this.http.delete(this.one(id)), () => ({ id })));
  }

  private one(id: string): string {
    return `${this.url}/${encodeURIComponent(id)}`;
  }
}
