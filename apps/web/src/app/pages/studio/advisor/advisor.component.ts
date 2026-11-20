import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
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
    PageToolbarComponent,DatePipe, MatButtonModule, MatIconModule, MatProgressBarModule, TranslateModule],
  templateUrl: './advisor.component.html',
  styles: `
    .ad-summary {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px 16px;
      padding: 0 24px;
    }

    .ad-filters {
      display: flex;
      flex-wrap: wrap;
      gap: 8px 24px;
      padding: 0 24px;

      .sp-filters {
        padding: 0;
      }
    }

    .ad-list {
      display: flex;
      flex-direction: column;
      gap: 12px;
      padding: 0 24px 24px;
    }

    .ad-card {
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      display: flex;
      flex-direction: column;
      gap: 10px;
      min-width: 0;
      padding: 14px 18px;
    }

    .ad-card__head {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .ad-object {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      overflow-wrap: anywhere;
    }

    .ad-fix {
      background: var(--vex-background-app-bar);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 8px;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      line-height: 1.6;
      margin: 0;
      overflow-x: auto;
      padding: 10px 12px;
      white-space: pre;
    }

    .ad-rules {
      padding: 0 24px 24px;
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
