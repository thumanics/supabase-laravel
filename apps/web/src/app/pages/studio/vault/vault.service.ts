import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** A secret of the vault as the API lists it: never its value. */
export interface VaultSecret {
  name: string;
  description: string | null;
  /** The components that hold a reference to it (`platform_settings:captcha_secret`). */
  used_by: string[];
  version: number;
  versions: { version: number; created_at: string | null }[];
  created_at: string | null;
  updated_at: string | null;
  last_accessed_at: string | null;
}

export interface VaultOverview {
  secrets: VaultSecret[];
  key: { id: string; source: 'vault_key' | 'app_key'; stale: number };
  reveal_seconds: number;
}

export interface VaultRevealed {
  name: string;
  value: string;
  expires_in: number;
}

export interface VaultLogEntry {
  action: 'read' | 'reveal' | 'write' | 'rotate' | 'rollback' | 'delete';
  actor_type: 'user' | 'system';
  actor: string;
  at: string | null;
}

/** Valid names: letters, digits and `. _ : -`, 2 to 159 characters, starting with a letter or a digit. */
export const VAULT_NAME = /^[A-Za-z0-9][A-Za-z0-9._:-]{1,158}$/;

/**
 * `/api/studio/vault` (administrators). Every write and the reveal need a
 * recent authentication: the password is asked once and the call retried
 * (ReauthService). The value is write-only, except `reveal`.
 */
@Injectable({ providedIn: 'root' })
export class VaultService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/vault`;

  overview(): Promise<OpsResult<VaultOverview>> {
    return runOps(this.http.get<{ data: VaultOverview }>(this.base), (body) => body.data);
  }

  log(name: string): Promise<OpsResult<VaultLogEntry[]>> {
    return runOps(this.http.get<{ data: VaultLogEntry[] }>(`${this.url(name)}/log`), (body) => body.data);
  }

  create(name: string, value: string, description: string | null): Promise<OpsResult<VaultSecret>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: VaultSecret }>(this.base, { name, value, description }), (body) => body.data));
  }

  /** The description and/or a new value (a new version). */
  update(name: string, changes: { value?: string; description?: string | null }): Promise<OpsResult<VaultSecret>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: VaultSecret }>(this.url(name), changes), (body) => body.data));
  }

  rotate(name: string, value: string): Promise<OpsResult<VaultSecret>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: VaultSecret }>(`${this.url(name)}/rotate`, { value }), (body) => body.data));
  }

  rollback(name: string, version: number): Promise<OpsResult<VaultSecret>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: VaultSecret }>(`${this.url(name)}/rollback`, { version }), (body) => body.data));
  }

  remove(name: string): Promise<OpsResult<{ deleted: boolean }>> {
    return this.reauth.run(() => runOps(this.http.delete<{ data: { deleted: boolean } }>(this.url(name)), (body) => body.data));
  }

  reveal(name: string): Promise<OpsResult<VaultRevealed>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: VaultRevealed }>(`${this.url(name)}/reveal`, {}), (body) => body.data));
  }

  private url(name: string): string {
    return `${this.base}/${encodeURIComponent(name)}`;
  }
}
