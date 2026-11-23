import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../../ops/ops-http';

/** An S3 access key as the API lists it: never its secret. */
export interface S3AccessKey {
  id: number;
  name: string;
  access_key_id: string;
  buckets: string[];
  read_only: boolean;
  status: 'active' | 'expired' | 'revoked';
  expires_at: string | null;
  revoked_at: string | null;
  last_used_at: string | null;
  created_at: string | null;
}

/** The answer of a creation: the only one that carries the secret, once. */
export interface CreatedS3AccessKey extends S3AccessKey {
  secret_access_key: string;
}

export interface S3AccessMeta {
  enabled: boolean;
  endpoint: string;
  region: string;
  buckets: string[];
}

export interface S3AccessOverview {
  keys: S3AccessKey[];
  meta: S3AccessMeta;
}

export interface S3AccessKeyInput {
  name: string;
  buckets: string[];
  read_only: boolean;
  expires_at: string | null;
}

/**
 * `/api/studio/storage/s3-keys` (administrators, never with a token): the
 * access keys of the S3 compatible endpoint. Creating and revoking need a
 * recent authentication: the password is asked once and the call retried
 * (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class StorageS3Service {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/storage/s3-keys`;

  overview(): Promise<OpsResult<S3AccessOverview>> {
    return runOps(this.http.get<{ data: S3AccessOverview }>(this.base), (body) => body.data);
  }

  create(input: S3AccessKeyInput): Promise<OpsResult<CreatedS3AccessKey>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: CreatedS3AccessKey }>(this.base, input), (body) => body.data));
  }

  revoke(id: number): Promise<OpsResult<S3AccessKey>> {
    return this.reauth.run(() => runOps(this.http.delete<{ data: S3AccessKey }>(`${this.base}/${id}`), (body) => body.data));
  }
}
