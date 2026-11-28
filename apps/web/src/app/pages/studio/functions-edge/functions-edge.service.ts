import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type EdgeFunctionStatus = 'ACTIVE' | 'INACTIVE';

export interface EdgeFunction {
  id: number;
  slug: string;
  name: string;
  status: EdgeFunctionStatus;
  version: number;
  verify_jwt: boolean;
  entrypoint: string;
  checksum: string;
  files: string[];
  size: number;
  url: string;
  created_at: string | null;
  updated_at: string | null;
}

export interface EdgeFunctionSource {
  path: string;
  content: string;
}

export interface EdgeFunctionDetail extends EdgeFunction {
  sources: EdgeFunctionSource[];
  sources_missing: boolean;
}

export interface EdgeFunctionsMeta {
  /** A runtime is configured (FUNCTIONS_UPSTREAM): /functions/v1 answers. */
  enabled: boolean;
  relay_secret: boolean;
  max_files: number;
  max_bytes: number;
  extensions: string[];
  reserved: string[];
  statuses: EdgeFunctionStatus[];
}

export interface EdgeFunctionsBody {
  data: EdgeFunction[];
  meta: EdgeFunctionsMeta;
}

export interface EdgeFunctionDeployment {
  slug: string;
  name?: string | null;
  verify_jwt?: boolean;
  entrypoint?: string | null;
  files: EdgeFunctionSource[];
}

export interface EdgeFunctionInvocation {
  method: string;
  path?: string;
  headers?: Record<string, string>;
  body?: string | null;
}

export interface EdgeFunctionAnswer {
  status: number;
  headers: Record<string, string>;
  body: string;
  truncated: boolean;
  duration_ms: number;
}

/** What the editor starts a new function with (the Supabase CLI template). */
export const EDGE_FUNCTION_TEMPLATE = `// Called as POST /functions/v1/<name> (supabase.functions.invoke('<name>', { body })).
Deno.serve(async (req: Request) => {
  const { name } = await req.json().catch(() => ({ name: 'world' }));

  return new Response(JSON.stringify({ message: \`Hello \${name}!\` }), {
    headers: { 'Content-Type': 'application/json' }
  });
});
`;

/**
 * `/api/studio/edge-functions` (administrators). The writes and the test
 * call need a recent authentication: they go through ReauthService.
 */
@Injectable({ providedIn: 'root' })
export class FunctionsEdgeService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/edge-functions`;

  list(): Promise<OpsResult<EdgeFunctionsBody>> {
    return runOps(this.http.get<EdgeFunctionsBody>(this.base));
  }

  show(slug: string): Promise<OpsResult<EdgeFunctionDetail>> {
    return runOps(this.http.get<{ data: EdgeFunctionDetail }>(`${this.base}/${encodeURIComponent(slug)}`), (body) => body.data);
  }

  deploy(deployment: EdgeFunctionDeployment): Promise<OpsResult<EdgeFunction>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: EdgeFunction }>(this.base, deployment), (body) => body.data));
  }

  update(slug: string, settings: { verify_jwt?: boolean; status?: EdgeFunctionStatus; name?: string }): Promise<OpsResult<EdgeFunction>> {
    return this.reauth.run(() => runOps(this.http.patch<{ data: EdgeFunction }>(`${this.base}/${encodeURIComponent(slug)}`, settings), (body) => body.data));
  }

  remove(slug: string): Promise<OpsResult<null>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/${encodeURIComponent(slug)}`), () => null));
  }

  invoke(slug: string, invocation: EdgeFunctionInvocation): Promise<OpsResult<EdgeFunctionAnswer>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: EdgeFunctionAnswer }>(`${this.base}/${encodeURIComponent(slug)}/invoke`, invocation), (body) => body.data));
  }
}
