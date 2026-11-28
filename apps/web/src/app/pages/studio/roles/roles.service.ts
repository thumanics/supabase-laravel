import { Injectable, inject } from '@angular/core';
import { OpsResult } from '../ops/ops-http';
import { DatabaseObjectsHttp, ObjectsBody, StatementResult } from '../database-objects/database-objects.http';

/** Why a role may not be changed from here (the API decides, the page only says it). */
export type RoleProtection = 'superuser' | 'system' | 'application' | 'reserved';

export interface PgRole {
  name: string;
  login: boolean;
  superuser: boolean;
  createrole: boolean;
  createdb: boolean;
  bypassrls: boolean;
  inherit: boolean;
  /** -1: no limit. */
  connection_limit: number;
  valid_until: string | null;
  member_of: string[];
  system: boolean;
  current: boolean;
  protected_reason: RoleProtection | null;
}

/** What the form sends; `superuser` and `bypassrls` are never part of it. */
export interface RoleInput {
  name?: string;
  login: boolean;
  createdb: boolean;
  createrole: boolean;
  connection_limit: number;
  valid_until: string | null;
  password?: string;
}

export type RolesBody = ObjectsBody<PgRole, Record<string, never>>;

/** `/api/studio/roles` (administrators): the roles of the cluster; every write needs a recent authentication. */
@Injectable({ providedIn: 'root' })
export class RolesService {
  private readonly api = inject(DatabaseObjectsHttp);

  list(includeSystem: boolean): Promise<OpsResult<RolesBody>> {
    return this.api.list<PgRole, Record<string, never>>('roles', { system: includeSystem });
  }

  create(input: RoleInput): Promise<OpsResult<StatementResult>> {
    return this.api.post('roles', input);
  }

  update(name: string, input: Omit<RoleInput, 'name'>): Promise<OpsResult<StatementResult>> {
    return this.api.patch(`roles/${encodeURIComponent(name)}`, input);
  }

  drop(name: string): Promise<OpsResult<StatementResult>> {
    return this.api.delete(`roles/${encodeURIComponent(name)}`);
  }
}
