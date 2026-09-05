import { CommonModule } from '@angular/common';
import {
  Component,
  DestroyRef,
  OnDestroy,
  OnInit,
  inject
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Observable, Subject, forkJoin, of, timer } from 'rxjs';
import { catchError, switchMap, take, takeUntil } from 'rxjs/operators';

import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';

import { AssetsApiService } from '../../assets-api.service';
import {
  achievementClass,
  metricLabel,
  reportIsSettled,
  reportPeriodLabel,
  reportStatusChipClass,
  reportStatusLabel
} from '../../assets.constants';
import {
  Portfolio,
  PortfolioReport,
  ReportSummary,
  ReportSummaryMetric
} from '../../assets.models';
import {
  formatAmount,
  formatDay,
  formatFileSize,
  formatNumber,
  saveBlob
} from '../../assets.utils';
import { SemanticChipComponent } from '../../shared/semantic-chip.component';
import {
  GenerateReportDialogComponent,
  GenerateReportDialogResult
} from './generate-report-dialog/generate-report-dialog.component';

const SNACKBAR_DURATION = 3000;
/** A validation message needs longer than a confirmation to be read. */
const SNACKBAR_ERROR_DURATION = 6000;

/**
 * Generation is queued, so a fresh row arrives `pending` and settles later.
 * 4s between polls, capped at 90 ticks (~6 minutes): a worker that never picks
 * the job up must not leave a timer spinning for the life of the tab.
 */
const POLL_INTERVAL_MS = 4000;
const MAX_POLLS = 90;

/** Only these two metrics are money; the rest are energy, hours or percentages. */
const MONEY_METRICS: ReadonlyArray<string> = ['revenue', 'opex'];

@Component({
  selector: 'vex-portfolio-reports',
  standalone: true,
  imports: [
    CommonModule,
    RouterLink,
    MatButtonModule,
    MatIconModule,
    MatProgressSpinnerModule,
    TranslateModule,
    SemanticChipComponent
  ],
  templateUrl: './portfolio-reports.component.html',
  styles: [
    `
      .numeric {
        font-variant-numeric: tabular-nums;
      }
    `
  ]
})
export class PortfolioReportsComponent implements OnInit, OnDestroy {
  readonly reportPeriodLabel = reportPeriodLabel;
  readonly reportStatusLabel = reportStatusLabel;
  readonly reportStatusChipClass = reportStatusChipClass;
  readonly reportIsSettled = reportIsSettled;
  readonly achievementClass = achievementClass;
  readonly metricLabel = metricLabel;
  readonly formatNumber = formatNumber;
  readonly formatFileSize = formatFileSize;
  readonly formatDay = formatDay;
  readonly canManage: boolean;

  slug = '';
  portfolio: Portfolio | null = null;
  reports: PortfolioReport[] = [];

  loading = true;
  loadFailed = false;
  /** True while a timer is following at least one unsettled row. */
  polling = false;
  expandedId: number | null = null;
  downloadingId: number | null = null;

  private readonly destroyRef = inject(DestroyRef);
  private readonly stopPolling$ = new Subject<void>();

  constructor(
    private readonly route: ActivatedRoute,
    private readonly assetsApi: AssetsApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly translate: TranslateService,
    private readonly authService: AuthService
  ) {
    // Reading is open to every authenticated user; only an admin may queue a
    // generation, exactly like the import button on the asset screen.
    this.canManage = this.authService.getRolesNames().includes(Authority.ADMIN);
  }

  ngOnInit(): void {
    this.route.paramMap
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe((params) => {
        this.slug = params.get('slug') ?? '';
        this.load();
      });
  }

  ngOnDestroy(): void {
    // Leaving the screen must kill the timer, not merely detach the view.
    this.stopPolling();
    this.stopPolling$.complete();
  }

  // --- loading ------------------------------------------------------------

  private load(): void {
    if (!this.slug) {
      return;
    }

    this.stopPolling();
    this.loading = true;
    this.loadFailed = false;
    this.expandedId = null;

    // Reports are filtered by portfolio *id* while the route carries a slug, so
    // the portfolio is resolved first. It also gives the header its name and the
    // screen the identity it shows above the table.
    this.assetsApi
      .getPortfolio(this.slug)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (res) => {
          this.portfolio = res?.data ?? null;
          if (!this.portfolio) {
            this.reports = [];
            this.loadFailed = true;
            this.loading = false;
            return;
          }
          this.loadReports();
        },
        error: () => {
          this.portfolio = null;
          this.reports = [];
          this.loadFailed = true;
          this.loading = false;
        }
      });
  }

  private loadReports(): void {
    const portfolioId = this.portfolio?.id;
    if (portfolioId === undefined) {
      return;
    }

    this.assetsApi
      .listReports(portfolioId)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (rows) => {
          this.reports = this.sortRows(rows);
          this.loading = false;
          this.syncPolling();
        },
        error: () => {
          this.reports = [];
          this.loadFailed = true;
          this.loading = false;
        }
      });
  }

  reload(): void {
    this.load();
  }

  /** Newest first — the order the index returns is not part of the contract. */
  private sortRows(rows: PortfolioReport[]): PortfolioReport[] {
    return [...rows].sort(
      (a, b) =>
        `${b.created_at ?? ''}`.localeCompare(`${a.created_at ?? ''}`) ||
        b.id - a.id
    );
  }

  trackById(_index: number, report: PortfolioReport): number {
    return report.id;
  }

  // --- polling ------------------------------------------------------------

  /** Ids of the rows still moving: the only ones worth a request. */
  private unsettledIds(): number[] {
    return this.reports
      .filter((report) => !reportIsSettled(report.status))
      .map((report) => report.id);
  }

  /** Starts the timer when something is unsettled, stops it when nothing is. */
  private syncPolling(): void {
    if (this.unsettledIds().length === 0) {
      this.stopPolling();
      return;
    }
    this.startPolling();
  }

  private startPolling(): void {
    if (this.polling) {
      // One timer at a time: a second generation joins the running one instead
      // of stacking another interval on top of it.
      return;
    }
    this.polling = true;

    timer(POLL_INTERVAL_MS, POLL_INTERVAL_MS)
      .pipe(
        // Hard cap: a job nobody ever picks up cannot poll for ever.
        take(MAX_POLLS),
        switchMap(() => this.pollUnsettled()),
        takeUntil(this.stopPolling$),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe({
        next: (rows) => {
          rows.forEach((row) => {
            if (row) {
              this.mergeRow(row);
            }
          });
          // As soon as everything has settled the timer is dropped: a completed
          // report becomes downloadable on its own, and the screen then stops
          // talking to the API until the user asks for something else.
          if (this.unsettledIds().length === 0) {
            this.stopPolling();
          }
        },
        complete: () => {
          this.polling = false;
        }
      });
  }

  /**
   * One request per unsettled row. `getReport` is the cheapest read on a single
   * report; a failing poll yields null and is ignored, so a transient error
   * never kills the timer and never blanks a row that is still fine.
   */
  private pollUnsettled(): Observable<(PortfolioReport | null)[]> {
    const ids = this.unsettledIds();
    if (ids.length === 0) {
      // forkJoin([]) completes without ever emitting — answer explicitly.
      return of<(PortfolioReport | null)[]>([]);
    }

    return forkJoin(
      ids.map((id) =>
        this.assetsApi.getReport(id).pipe(catchError(() => of(null)))
      )
    );
  }

  private stopPolling(): void {
    this.polling = false;
    this.stopPolling$.next();
  }

  /** Replaces one row in place, so the table does not jump while polling. */
  private mergeRow(row: PortfolioReport): void {
    const index = this.reports.findIndex((report) => report.id === row.id);
    if (index === -1) {
      this.reports = this.sortRows([row, ...this.reports]);
      return;
    }
    const next = [...this.reports];
    next[index] = row;
    this.reports = next;
  }

  // --- actions ------------------------------------------------------------

  openGenerateDialog(): void {
    if (!this.canManage || !this.portfolio) {
      return;
    }

    this.dialog
      .open(GenerateReportDialogComponent, {
        width: '640px',
        data: { slug: this.slug, portfolioName: this.portfolio.name }
      })
      .afterClosed()
      .subscribe((result: GenerateReportDialogResult | undefined) => {
        if (!result) {
          // Plain cancel, or a validation error the dialog is still showing.
          return;
        }

        if (result.status === 'failed') {
          this.notify(
            'assets.reports.generation_failed',
            SNACKBAR_ERROR_DURATION
          );
          return;
        }

        this.notify('assets.reports.queued', SNACKBAR_DURATION);

        const created = result.report;
        if (!created) {
          // 202 without a body: re-read the list to pick the new row up.
          this.loadReports();
          return;
        }

        this.mergeRow(created);
        this.syncPolling();
      });
  }

  toggleExpanded(report: PortfolioReport): void {
    if (!report.summary) {
      return;
    }
    this.expandedId = this.expandedId === report.id ? null : report.id;
  }

  isExpanded(report: PortfolioReport): boolean {
    return this.expandedId === report.id;
  }

  /**
   * The PDF sits on a PRIVATE disk behind an authorised route: a plain
   * `<a [href]="download_url">` would send no session and get a 401. The file is
   * pulled as a blob through the configured HttpClient — which carries the auth
   * header — and handed to the browser by `saveBlob`.
   */
  download(report: PortfolioReport): void {
    if (!this.canDownload(report) || this.downloadingId !== null) {
      return;
    }

    this.downloadingId = report.id;

    this.assetsApi
      .downloadReport(report.id)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (blob) => {
          this.downloadingId = null;
          saveBlob(blob, report.filename ?? `report-${report.id}.pdf`);
        },
        error: () => {
          this.downloadingId = null;
          this.notify(
            'assets.reports.download_failed',
            SNACKBAR_ERROR_DURATION
          );
        }
      });
  }

  private notify(key: string, duration: number): void {
    this.snackbar.open(
      this.translate.instant(key),
      this.translate.instant('global.close'),
      { duration }
    );
  }

  // --- rendering helpers --------------------------------------------------

  /** `01/01/2026 → 31/03/2026` — the period the document actually covers. */
  coveredRange(report: PortfolioReport): string {
    return `${formatDay(report.period_start)} → ${formatDay(report.period_end)}`;
  }

  /** A row is downloadable only once the worker has written the file. */
  canDownload(report: PortfolioReport): boolean {
    return report.status === 'completed' && report.has_file;
  }

  metricsOf(summary: ReportSummary): ReportSummaryMetric[] {
    return summary.metrics ?? [];
  }

  /**
   * Money is rendered with the currency frozen in the summary — never with the
   * portfolio one, which may have changed since the PDF was written. Everything
   * else is a plain count carrying its own unit.
   */
  metricValueLabel(
    value: number | null,
    metric: ReportSummaryMetric,
    summary: ReportSummary
  ): string {
    if (MONEY_METRICS.includes(`${metric.metric}`)) {
      return formatAmount(value, summary.portfolio.currency);
    }
    const formatted = formatNumber(value);
    if (formatted === '—' || !metric.unit) {
      return formatted;
    }
    return `${formatted} ${metric.unit}`;
  }

  achievementLabel(rate: number | null | undefined): string {
    return rate === null || rate === undefined
      ? '—'
      : `${formatNumber(rate)} %`;
  }
}
