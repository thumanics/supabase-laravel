import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps, toParams } from '../ops/ops-http';

export type AdvisorSeverity = 'critical' | 'warning' | 'info';
export type AdvisorCategory = 'security' | 'performance';

export const ADVISOR_SEVERITIES: readonly AdvisorSeverity[] = ['critical', 'warning', 'info'];
export const ADVISOR_CATEGORIES: readonly AdvisorCategory[] = ['security', 'performance'];

/** Values the texts of a finding are filled with (by rule id, in `studio_advisor.rules.*`). */
export type AdvisorParams = Record<string, string | number | boolean | null>;

export interface AdvisorFinding {
  rule: string;
  category: AdvisorCategory;
  severity: AdvisorSeverity;
  /** What it is about; with the rule it is the key of a dismissal. */
  object: string;
  params: AdvisorParams;
  /** SQL text to copy. The page never runs it. */
  fix: string | null;
  dismissed: boolean;
}

/** A rule that could not run says why: a short code and, sometimes, a one-line way out. */
export interface AdvisorRuleStatus {
  id: string;
  category: AdvisorCategory;
  available: boolean;
  reason: string | null;
  hint: string | null;
  count: number;
}

export interface AdvisorReport {
  checked_at: string;
  /** Served from the cache of the API (60 s). */
  cached: boolean;
  rules: AdvisorRuleStatus[];
  findings: AdvisorFinding[];
  /** Open findings per severity, and how many are hidden. */
  summary: Record<AdvisorSeverity | 'dismissed', number>;
}

/** The part of the findings the list shows. */
export type AdvisorView = 'open' | 'dismissed';

export interface AdvisorFilters {
  view: AdvisorView;
  category: AdvisorCategory | 'all';
  severity: AdvisorSeverity | 'all';
}

export function filterFindings(findings: readonly AdvisorFinding[], filters: AdvisorFilters): AdvisorFinding[] {
  return findings.filter(
    (finding) =>
      finding.dismissed === (filters.view === 'dismissed') &&
      (filters.category === 'all' || finding.category === filters.category) &&
      (filters.severity === 'all' || finding.severity === filters.severity)
  );
}

/** Key of the title / detail of a finding: some rules have one text per `kind`. */
export function detailKey(finding: AdvisorFinding): string {
  const kind = finding.params['kind'];
  return `studio_advisor.rules.${finding.rule}.${typeof kind === 'string' ? `detail_${kind}` : 'detail'}`;
}

export function severityTone(severity: AdvisorSeverity): string {
  return severity === 'critical' ? 'sp-pill--danger' : severity === 'warning' ? 'sp-pill--warn' : 'sp-pill--info';
}

/** Identity of a finding in a `@for`. */
export function findingKey(finding: AdvisorFinding): string {
  return `${finding.rule}\u0000${finding.object}`;
}

/**
 * `/api/studio/advisor` (administrators): the findings computed from the
 * catalogs, and the dismissals. Nothing here changes the database.
 */
@Injectable({ providedIn: 'root' })
export class AdvisorService {
  private readonly http = inject(HttpClient);
  private readonly base = `${inject(OPS_API_URL)}/studio/advisor`;

  /** `refresh`: skip the cache of the API and analyse again. */
  report(refresh = false): Promise<OpsResult<AdvisorReport>> {
    const params = toParams({ refresh: refresh ? true : null });
    return runOps(this.http.get<{ data: AdvisorReport }>(this.base, { params }), (body) => body.data);
  }

  dismiss(rule: string, object: string): Promise<OpsResult<boolean>> {
    return runOps(this.http.post<unknown>(`${this.base}/dismissals`, { rule, object }), () => true);
  }

  restore(rule: string, object: string): Promise<OpsResult<boolean>> {
    return runOps(this.http.delete<unknown>(`${this.base}/dismissals`, { body: { rule, object } }), () => true);
  }
}
