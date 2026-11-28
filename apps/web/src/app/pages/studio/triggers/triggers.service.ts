import { Injectable, inject } from '@angular/core';
import { OpsResult } from '../ops/ops-http';
import { DatabaseObjectsHttp, ObjectsBody, StatementResult } from '../database-objects/database-objects.http';

export type TriggerTiming = 'before' | 'after' | 'instead of';
export type TriggerEvent = 'insert' | 'update' | 'delete' | 'truncate';

export const TRIGGER_TIMINGS: readonly TriggerTiming[] = ['before', 'after', 'instead of'];
export const TRIGGER_EVENTS: readonly TriggerEvent[] = ['insert', 'update', 'delete', 'truncate'];

export interface PgTrigger {
  id: number;
  schema: string;
  table: string;
  name: string;
  timing: TriggerTiming;
  events: TriggerEvent[];
  orientation: 'row' | 'statement';
  /** `schema.name` of the function it calls. */
  function: string;
  enabled: boolean;
  state: 'enabled' | 'disabled' | 'replica' | 'always';
  definition: string;
}

export interface TriggersMeta {
  tables: { schema: string; table: string }[];
  functions: { schema: string; name: string }[];
}

export type TriggersBody = ObjectsBody<PgTrigger, TriggersMeta>;

/** What the "new trigger" form sends. */
export interface TriggerInput {
  schema: string;
  table: string;
  name: string;
  timing: TriggerTiming;
  events: TriggerEvent[];
  orientation: 'row' | 'statement';
  function_schema: string;
  function: string;
}

/** `/api/studio/triggers` (administrators): the triggers of the tables that are not the platform's. */
@Injectable({ providedIn: 'root' })
export class TriggersService {
  private readonly api = inject(DatabaseObjectsHttp);

  list(): Promise<OpsResult<TriggersBody>> {
    return this.api.list<PgTrigger, TriggersMeta>('triggers');
  }

  create(input: TriggerInput): Promise<OpsResult<StatementResult>> {
    return this.api.post('triggers', input);
  }

  setEnabled(id: number, enabled: boolean): Promise<OpsResult<StatementResult>> {
    return this.api.put(`triggers/${id}/enabled`, { enabled });
  }

  drop(id: number): Promise<OpsResult<StatementResult>> {
    return this.api.delete(`triggers/${id}`);
  }
}
