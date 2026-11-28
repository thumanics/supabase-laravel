import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export interface ApiDocColumn {
  name: string;
  type: string;
  nullable: boolean;
  default: string | null;
  description: string | null;
  primary_key: boolean;
  generated: boolean;
  readable: boolean;
  writable: boolean;
  required: boolean;
}

export interface ApiDocArgument {
  name: string;
  type: string | null;
  required: boolean;
}

/** A table of the Data API (`kind: 'table'`) or a SQL function served at /rpc (`kind: 'rpc'`). */
export interface ApiDocResource {
  kind: 'table' | 'rpc';
  name: string;
  public: boolean;
  table?: string;
  primary_key?: string[];
  operations?: ('select' | 'insert' | 'update' | 'delete')[];
  columns: Partial<ApiDocColumn>[];
  returns?: string;
  volatility?: string;
  read_only?: boolean;
  arguments?: ApiDocArgument[];
}

export interface ApiDocsMeta {
  api_url: string;
  rest_url: string;
  openapi_enabled: boolean;
  schema: string;
}

export interface ApiDocsOverview {
  resources: ApiDocResource[];
  meta: ApiDocsMeta;
}

/** `/api/studio/api-docs` (administrators, read only): the resources of /rest/v1 and their columns. */
@Injectable({ providedIn: 'root' })
export class ApiDocsService {
  private readonly http = inject(HttpClient);
  private readonly base = `${inject(OPS_API_URL)}/studio/api-docs`;

  overview(): Promise<OpsResult<ApiDocsOverview>> {
    return runOps(this.http.get<{ data: ApiDocsOverview }>(this.base), (body) => body.data);
  }
}
