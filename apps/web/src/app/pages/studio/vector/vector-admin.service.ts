import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { DATA_API_URL } from 'src/app/core/data-client';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export interface VectorExtension {
  postgres: boolean;
  /** The server ships pgvector. */
  available: boolean;
  /** `create extension vector` ran in this database. */
  installed: boolean;
  version: string | null;
}

export interface VectorProvider {
  /** Key of `vector.drivers` (VECTOR_DRIVER). */
  name: string;
  driver: string;
  model: string | null;
  dimensions: number | null;
}

/** One entry of `config('vector.tables')` and the state of its rows. */
export interface VectorTable {
  table: string;
  sources: string[];
  column: string;
  hash_column: string;
  dimensions: number | null;
  provider: string | null;
  exists: boolean;
  column_exists: boolean;
  rows: number | null;
  embedded: number | null;
  missing: number | null;
  /** `rpc/match_{table}` is served (the table is in config/rest.php). */
  searchable: boolean;
}

export interface VectorStatus {
  enabled: boolean;
  extension: VectorExtension;
  provider: VectorProvider;
  queue: { connection: string | null; queue: string };
  tables: VectorTable[];
}

export interface VectorReindex {
  table: string;
  queued: number;
  force: boolean;
}

export type VectorMatch = Record<string, unknown> & { similarity?: number };

/**
 * /vector/v1/admin (packages/vector, https://supabase.com/docs/guides/ai):
 * state of the package and re-indexing of a table; the search try-out
 * calls the `match_{table}` function of the Data API. Administrators only.
 */
@Injectable({ providedIn: 'root' })
export class VectorAdminService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL).replace(/\/api$/, '')}/vector/v1/admin`;
  private readonly rest = inject(DATA_API_URL).replace(/\/+$/, '');

  status(): Promise<OpsResult<VectorStatus>> {
    return runOps(this.http.get<{ data: VectorStatus }>(`${this.url}/status`), (body) => body.data);
  }

  /** Queues one embedding job per row; `force` recomputes unchanged rows too. */
  reindex(table: string, force = false): Promise<OpsResult<VectorReindex>> {
    return runOps(
      this.http.post<{ data: VectorReindex }>(`${this.url}/tables/${encodeURIComponent(table)}/reindex`, { force }),
      (body) => body.data
    );
  }

  /** Semantic search: the text is embedded by the API, the rows come back by similarity. */
  match(table: string, text: string, count = 5, threshold: number | null = null): Promise<OpsResult<VectorMatch[]>> {
    const body: Record<string, unknown> = { query_text: text, match_count: count };
    if (threshold !== null) {
      body['match_threshold'] = threshold;
    }
    return runOps(
      this.http.post<VectorMatch[]>(`${this.rest}/rpc/match_${encodeURIComponent(table)}`, body),
      (rows) => (Array.isArray(rows) ? rows : [])
    );
  }
}

/** Share of the rows that have an embedding, 0 to 100 (null when unknown). */
export function coverage(table: Pick<VectorTable, 'rows' | 'embedded'>): number | null {
  if (table.rows === null || table.embedded === null) {
    return null;
  }
  return table.rows === 0 ? 100 : Math.round((table.embedded / table.rows) * 100);
}
