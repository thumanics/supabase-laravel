import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type BranchStatus = 'creating' | 'ready' | 'merging' | 'failed';

/** One database branch, as the API shows it (never its database, role or password). */
export interface Branch {
  name: string;
  status: BranchStatus;
  with_data: boolean;
  strategy: 'dump' | 'template' | null;
  created_by: string | null;
  error: string | null;
  expired: boolean;
  expires_at: string | null;
  merged_at: string | null;
  created_at: string | null;
}

/** What the installation lacks to create a branch. */
export type BranchPrerequisite = 'admin_role' | 'pg_dump';

export interface BranchesMeta {
  missing: BranchPrerequisite[];
  max: number;
  ttl_hours: number;
  mergeable: boolean;
  writable: boolean;
}

export interface BranchesList {
  branches: Branch[];
  meta: BranchesMeta;
}

export type BranchChangeKind = 'table' | 'column' | 'sequence' | 'constraint' | 'index' | 'rls' | 'policy' | 'grant' | 'function';

/** One difference between the branch and what it was created from. */
export interface BranchChange {
  kind: BranchChangeKind;
  action: 'add' | 'drop' | 'alter';
  table: string | null;
  name: string;
  destructive: boolean;
  /** The main database will evaluate a function or an expression written on the branch. */
  code: boolean;
  /** Weakens an access rule: row level security, policy, grant, SECURITY DEFINER. */
  security: boolean;
  statements: string[];
}

export interface BranchDiff {
  branch: Branch;
  changes: BranchChange[];
  /** The SQL a merge would run on the main database. */
  migration: string;
  /** Names the migration shown: a merge applies that one, or nothing. */
  fingerprint: string;
  destructive: number;
  code: number;
  security: number;
  /** The schema of the main database changed since the branch was created. */
  source_changed: boolean;
}

export interface MergeOptions {
  confirm: string;
  /** Fingerprint of the diff that was shown. */
  expected: string;
  accept_source_changes: boolean;
  allow_destructive: boolean;
  allow_code: boolean;
  allow_security_changes: boolean;
}

export interface MergeResult {
  statements: string[];
  backup: string;
  branch: Branch;
}

/** Tone of the status pill of a branch. */
export function branchTone(branch: Pick<Branch, 'status' | 'expired'>): string {
  if (branch.expired || branch.status === 'failed') {
    return 'sp-pill--danger';
  }
  return branch.status === 'ready' ? 'sp-pill--ok' : 'sp-pill--warn';
}

/** "table.name" of a change, or its name alone. */
export function changeLabel(change: Pick<BranchChange, 'table' | 'name'>): string {
  return change.table !== null && change.table !== change.name ? `${change.table}.${change.name}` : change.name;
}

/**
 * `/api/studio/branches` (administrators, session only): the database
 * branches. Creating, merging and deleting need a recent authentication:
 * the password is asked once and the action retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class BranchesService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/branches`;

  list(): Promise<OpsResult<BranchesList>> {
    return runOps(this.http.get<{ data: Branch[]; meta: BranchesMeta }>(this.base), (body) => ({
      branches: body.data,
      meta: body.meta
    }));
  }

  create(name: string, withData: boolean): Promise<OpsResult<Branch>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: Branch }>(this.base, { name, with_data: withData }), (body) => body.data)
    );
  }

  diff(name: string): Promise<OpsResult<BranchDiff>> {
    return runOps(this.http.get<{ data: BranchDiff }>(`${this.base}/${encodeURIComponent(name)}/diff`), (body) => body.data);
  }

  merge(name: string, options: MergeOptions): Promise<OpsResult<MergeResult>> {
    return this.reauth.run(() =>
      runOps(
        this.http.post<{ data: MergeResult }>(`${this.base}/${encodeURIComponent(name)}/merge`, options),
        (body) => body.data
      )
    );
  }

  remove(name: string): Promise<OpsResult<null>> {
    return this.reauth.run(() =>
      runOps(this.http.delete<null>(`${this.base}/${encodeURIComponent(name)}`), () => null)
    );
  }
}
