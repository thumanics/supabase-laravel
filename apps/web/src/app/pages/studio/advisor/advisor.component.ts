import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import {
  ADVISOR_CATEGORIES,
  ADVISOR_SEVERITIES,
  AdvisorCategory,
  AdvisorFinding,
  AdvisorReport,
  AdvisorService,
  AdvisorSeverity,
  AdvisorView,
  detailKey,
  filterFindings,
  findingKey,
  severityTone
} from './advisor.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › Advisor: findings computed from the catalogs of the database,
 * security and performance, each with an explanation and a fix as SQL text to
 * copy (the page never runs it). "Analyse again" skips the cache of the API
 * (60 s). A finding can be hidden per object and shown again from the
 * "hidden" view; a rule that could not run is listed with its reason.
 */
@Component({
  selector: 'vex-studio-advisor',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,DatePipe, MatButtonModule, MatIconModule, TranslateModule],
  templateUrl: './advisor.component.html',
  styles: `
    .ad-body {
      display: flex;
      flex-direction: column;
      gap: 16px;
      padding: 16px 24px 24px;
    }

    .ad-summary {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    @media (max-width: 767px) {
      .ad-summary {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
    }

    .ad-stat {
      align-items: center;
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-left: 3px solid var(--ad-tone);
      border-radius: var(--vex-border-radius, 8px);
      color: inherit;
      cursor: pointer;
      display: grid;
      font: inherit;
      gap: 2px 10px;
      grid-template-areas: 'icon value' 'icon label';
      grid-template-columns: auto 1fr;
      padding: 12px 16px;
      text-align: left;
      transition: border-color 0.15s, box-shadow 0.15s;

      &:hover {
        border-color: var(--ad-tone);
      }

      &.is-active {
        box-shadow: 0 0 0 1px var(--ad-tone) inset;
      }
    }

    .ad-stat__icon {
      color: var(--ad-tone);
      grid-area: icon;
    }

    .ad-stat__value {
      font-size: 22px;
      font-weight: 600;
      grid-area: value;
      line-height: 1.1;
    }

    .ad-stat__label {
      color: var(--vex-foreground-secondary-text, #6b6b6b);
      font-size: 12px;
      grid-area: label;
    }

    .ad-stat--critical,
    .ad-card--critical {
      --ad-tone: #dc2626;
    }

    .ad-stat--warning,
    .ad-card--warning {
      --ad-tone: #d97706;
    }

    .ad-stat--info,
    .ad-card--info {
      --ad-tone: #2563eb;
    }

    .ad-stat--dismissed,
    .ad-card--muted {
      --ad-tone: #9ca3af;
    }

    .ad-toolbar {
      align-items: center;
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      display: flex;
      flex-wrap: wrap;
      gap: 8px 12px;
      padding: 8px 12px;

      .sp-filters {
        flex-wrap: wrap;
      }
    }

    .ad-toolbar__sep {
      align-self: stretch;
      background: var(--vex-foreground-divider);
      width: 1px;
    }

    .ad-filter-icon,
    .ad-pill-icon {
      font-size: 14px;
      height: 14px;
      margin-right: 2px;
      vertical-align: -2px;
      width: 14px;
    }

    .ad-list {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }

    .ad-card {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-left: 3px solid var(--ad-tone, var(--vex-foreground-divider));
      border-radius: var(--vex-border-radius, 8px);
      display: flex;
      flex-direction: column;
      gap: 12px;
      min-width: 0;
      padding: 16px;

      &.is-dismissed {
        opacity: 0.7;
      }
    }

    .ad-card__head {
      align-items: flex-start;
      display: flex;
      gap: 12px;
    }

    .ad-card__icon {
      color: var(--ad-tone);
      flex: none;
    }

    .ad-card__titles {
      display: flex;
      flex: 1;
      flex-direction: column;
      gap: 6px;
      min-width: 0;
    }

    .ad-card__title {
      font-size: 14px;
      font-weight: 600;
      line-height: 1.35;
      margin: 0;
    }

    .ad-card__meta {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }

    .ad-card__detail {
      color: var(--vex-foreground-secondary-text, #6b6b6b);
      line-height: 1.55;
      margin: 0;
      padding-left: 36px;
    }

    .ad-object {
      background: var(--vex-background-app-bar);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 4px;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      overflow-wrap: anywhere;
      padding: 1px 6px;
    }

    .ad-fix {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      margin-left: 36px;
      overflow: hidden;
    }

    .ad-fix__head {
      align-items: center;
      background: var(--vex-background-app-bar);
      border-bottom: 1px solid var(--vex-foreground-divider);
      display: flex;
      gap: 8px;
      justify-content: space-between;
      padding: 4px 4px 4px 12px;
    }

    .ad-fix__code {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      line-height: 1.6;
      margin: 0;
      max-height: 280px;
      overflow: auto;
      padding: 12px;
      white-space: pre;
    }

    @media (max-width: 767px) {
      .ad-card__head {
        flex-wrap: wrap;
      }

      .ad-card__detail,
      .ad-fix {
        margin-left: 0;
        padding-left: 0;
      }
    }

    .ad-empty {
      align-items: center;
      background: var(--vex-background-card);
      border: 1px dashed var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      color: var(--vex-foreground-secondary-text, #6b6b6b);
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding: 40px 24px;
      text-align: center;
    }

    .ad-empty__icon {
      color: #16a34a;
      font-size: 32px;
      height: 32px;
      width: 32px;
    }

    .ad-rules {
      display: flex;
      flex-direction: column;
      font-size: 13px;
      gap: 8px;
      list-style: disc;
      margin: 0;
      padding-left: 56px;
    }
  `
})
export class AdvisorComponent implements OnInit {
  private readonly api = inject(AdvisorService);
  private readonly clipboard = inject(Clipboard);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly severities = ADVISOR_SEVERITIES;
  protected readonly categories = ADVISOR_CATEGORIES;
  protected readonly severityTone = severityTone;
  protected readonly detailKey = detailKey;
  protected readonly findingKey = findingKey;

  readonly report = signal<AdvisorReport | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly view = signal<AdvisorView>('open');
  readonly category = signal<AdvisorCategory | 'all'>('all');
  readonly severity = signal<AdvisorSeverity | 'all'>('all');
  /** `rule + object` of the finding being hidden / shown again, and of the one just copied. */
  readonly busy = signal<string | null>(null);
  readonly copied = signal<string | null>(null);

  readonly findings = computed(() =>
    filterFindings(this.report()?.findings ?? [], {
      view: this.view(),
      category: this.category(),
      severity: this.severity()
    })
  );
  readonly unavailable = computed(() => (this.report()?.rules ?? []).filter((rule) => !rule.available));

  ngOnInit(): void {
    void this.load(false);
  }

  /** `refresh`: analyse again instead of reading the cache of the API. */
  async load(refresh = false): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.report(refresh);
    this.error.set(error);
    if (data) {
      this.report.set(data);
    }
    this.loading.set(false);
  }

  rerun(): void {
    void this.load(true);
  }

  copy(finding: AdvisorFinding): void {
    if (finding.fix !== null && this.clipboard.copy(finding.fix)) {
      this.copied.set(findingKey(finding));
    }
  }

  /** Hides a finding (or shows it again): the list is updated at once, then confirmed by the API. */
  async toggle(finding: AdvisorFinding): Promise<void> {
    if (this.busy() !== null) {
      return;
    }
    const key = findingKey(finding);
    this.busy.set(key);
    const { error } = await (finding.dismissed
      ? this.api.restore(finding.rule, finding.object)
      : this.api.dismiss(finding.rule, finding.object));
    this.busy.set(null);
    if (error) {
      this.snackbar.open(`${this.translate.instant('studio_ops.common.error')} ${error.message}`, undefined, { duration: 6000 });
      return;
    }
    this.report.update((report) => (report ? this.withDismissed(report, finding, !finding.dismissed) : report));
  }

  protected severityIcon(severity: AdvisorSeverity): string {
    return severity === 'critical' ? 'error' : severity === 'warning' ? 'warning' : 'info';
  }

  protected categoryIcon(category: AdvisorCategory): string {
    return category === 'security' ? 'shield' : 'speed';
  }

  protected count(severity: AdvisorSeverity): number {
    return this.report()?.summary[severity] ?? 0;
  }

  private withDismissed(report: AdvisorReport, target: AdvisorFinding, dismissed: boolean): AdvisorReport {
    const findings = report.findings.map((finding) =>
      finding.rule === target.rule && finding.object === target.object ? { ...finding, dismissed } : finding
    );
    const summary = { ...report.summary };
    summary[target.severity] += dismissed ? -1 : 1;
    summary.dismissed += dismissed ? 1 : -1;
    return { ...report, findings, summary };
  }
}
