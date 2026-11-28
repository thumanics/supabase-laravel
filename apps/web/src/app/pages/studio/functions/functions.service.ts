import { Injectable, inject } from '@angular/core';
import { OpsResult } from '../ops/ops-http';
import { DatabaseObjectsHttp, ObjectsBody, StatementResult } from '../database-objects/database-objects.http';

export interface PgFunction {
  id: number;
  schema: string;
  name: string;
  kind: 'function' | 'procedure';
  arguments: string;
  return_type: string | null;
  language: string;
  security_definer: boolean;
  volatility: 'immutable' | 'stable' | 'volatile';
  /** Only on the detail. */
  definition?: string;
}

export type FunctionsBody = ObjectsBody<PgFunction, Record<string, never>>;

/** What the "new function" editor starts with. */
export const FUNCTION_TEMPLATE = `create or replace function public.my_function(a integer)
returns integer
language sql
immutable
as $$
  select a + 1;
$$`;

/** `/api/studio/functions` (administrators): the functions of the schemas that are not the platform's. */
@Injectable({ providedIn: 'root' })
export class FunctionsService {
  private readonly api = inject(DatabaseObjectsHttp);

  list(): Promise<OpsResult<FunctionsBody>> {
    return this.api.list<PgFunction, Record<string, never>>('functions');
  }

  definition(id: number): Promise<OpsResult<PgFunction>> {
    return this.api.show<PgFunction>(`functions/${id}`);
  }

  create(query: string): Promise<OpsResult<StatementResult>> {
    return this.api.post('functions', { query });
  }

  drop(id: number): Promise<OpsResult<StatementResult>> {
    return this.api.delete(`functions/${id}`);
  }
}
