import { CommonModule } from '@angular/common';
import { Component, Inject, OnInit } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialog,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';

import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';

import {
  ALERT_SEVERITIES,
  ALERT_STATUSES,
  ALERT_TYPES,
  achievementClass,
  alertSeverityLabel,
  alertStatusChipClass,
  alertStatusLabel,
  alertTypeLabel,
  metricLabel,
  severityChipClass
} from '../assets.constants';
import {
  AssetsApiService,
  OrionFilter,
  OrionSearchBody
} from '../assets-api.service';
import { AssetAlert } from '../assets.models';
import { daysSince, formatDay, formatNumber } from '../assets.utils';
import { SemanticChipComponent } from '../shared/semantic-chip.component';

const SNACKBAR_DURATION = 3000;

/**
 * Orion refuses a page larger than `config('app.max_pagination')` (20) with a
 * 400. Asking for more is not a slower request, it is a failed one.
 */
const PAGE_SIZE = 20;

/**
 * Confirmation before resolving an alert.
 *
 * `ConfirmDeleteDialogComponent` is the house pattern, but it hard-codes a
 * delete icon, the `assets.confirm.title` heading and a red "Delete" button,
 * and it takes a single `titleKey`. Resolving is not deleting, and the copy for
 * it is a title AND a body (`confirm_resolve_title` / `confirm_resolve`), so
 * this dialog reuses the shape of that component with the right words instead
 * of dressing a destructive dialog up as a benign one.
 */
@Component({
  selector: 'vex-resolve-alert-dialog',
  standalone: true,
  imports: [
    CommonModule,
    MatButtonModule,
    MatDialogModule,
    MatDividerModule,
    MatIconModule,
    TranslateModule
  ],
  template: `
    <div class="p-6">
      <div class="flex items-start justify-start gap-2" mat-dialog-title>
        <mat-icon svgIcon="mat:check_circle"></mat-icon>
        <h2 class="headline m-0 flex-auto">
          {{ 'assets.alerts.confirm_resolve_title' | translate }}
        </h2>
      </div>

      <mat-divider class="text-border"></mat-divider>

      <mat-dialog-content class="flex flex-col items-start gap-3 pt-4">
        <p class="m-0 text-base">
          {{ 'assets.alerts.confirm_resolve' | translate }}
        </p>
        <ul class="m-0 max-h-40 list-disc overflow-auto pl-5 text-sm">
          <li *ngFor="let name of data.names">{{ name }}</li>
        </ul>
      </mat-dialog-content>

      <mat-dialog-actions align="end">
        <button mat-button mat-dialog-close type="button">
          {{ 'global.cancel' | translate }}
        </button>
        <button
          color="primary"
          mat-flat-button
          type="button"
          (click)="confirm()">
          {{ 'assets.alerts.resolve' | translate }}
        </button>
      </mat-dialog-actions>
    </div>
  `
})
export class ResolveAlertDialogComponent {
  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: { names: string[] },
    private readonly dialogRef: MatDialogRef<
      ResolveAlertDialogComponent,
      boolean
    >
  ) {}

  confirm(): void {
    this.dialogRef.close(true);
  }
}

/**
 * The alert inbox of the platform: every live alert, across every portfolio.
 *
 * It is an inbox, not an archive. What it shows by default is what still needs
 * somebody: open and acknowledged alerts, worst first. Resolved alerts are
 * behind the status filter, because a list that keeps closed items at the top
 * stops being read.
 *
 * It does not go through the shared generic list, because this screen is not a
 * CRUD table: it has no create/edit/delete, and its two cells that matter (the
 * figures and the lifecycle actions) are richer than a `TableColumn` formatter
 * can express. It goes through `AssetsApiService.searchOrion()` instead, which
 * is the ONLY route Orion actually applies filters on — see that method.
 */
@Component({
  selector: 'vex-alerts-list',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    RouterLink,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatPaginatorModule,
    MatProgressSpinnerModule,
    MatSelectModule,
    MatTooltipModule,
    TranslateModule,
    SemanticChipComponent
  ],
  templateUrl: './alerts-list.component.html',
  styles: [
    `
      .numeric {
        font-variant-numeric: tabular-nums;
      }
    `
  ]
})
export class AlertsListComponent implements OnInit {
  readonly severities = ALERT_SEVERITIES;
  readonly statuses = ALERT_STATUSES;
  readonly types = ALERT_TYPES;

  // Exposed to the template: the constants own the wording and the colours, so
  // the same alert reads identically here and on the portfolio dashboards.
  readonly alertTypeLabel = alertTypeLabel;
  readonly alertSeverityLabel = alertSeverityLabel;
  readonly alertStatusLabel = alertStatusLabel;
  readonly severityChipClass = severityChipClass;
  readonly alertStatusChipClass = alertStatusChipClass;
  readonly achievementClass = achievementClass;
  readonly metricLabel = metricLabel;
  readonly formatNumber = formatNumber;
  readonly formatDay = formatDay;

  readonly canManage: boolean;
  readonly pageSize = PAGE_SIZE;

  alerts: AssetAlert[] = [];
  loading = false;
  loadFailed = false;

  /** 0-based, the way `mat-paginator` counts. */
  pageIndex = 0;
  total = 0;

  selectedSeverity: string | null = null;
  selectedStatus: string | null = null;
  selectedType: string | null = null;

  /**
   * Ids of the alerts with a request in flight. A `Set` rather than a single
   * flag: two rows can be acted on at once, and only the row that was clicked
   * must lock — a global lock would freeze the whole inbox on one slow call.
   */
  private readonly busy = new Set<number>();

  constructor(
    private readonly assetsApi: AssetsApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly translate: TranslateService,
    private readonly authService: AuthService
  ) {
    this.canManage = this.authService.getRolesNames().includes(Authority.ADMIN);
  }

  ngOnInit(): void {
    this.load();
  }

  // ------------------------------------------------------------- fetching --

  /** Re-runs the query from the first page — every filter change lands here. */
  applyFilters(): void {
    this.pageIndex = 0;
    this.load();
  }

  reload(): void {
    this.load();
  }

  onPage(event: PageEvent): void {
    this.pageIndex = event.pageIndex;
    this.load();
  }

  private load(): void {
    this.loading = true;
    this.loadFailed = false;

    this.assetsApi
      .searchOrion<AssetAlert>(
        'asset-alerts',
        this.buildSearch(),
        this.pageIndex + 1,
        PAGE_SIZE
      )
      .subscribe({
        next: (res) => {
          this.alerts = res?.data ?? [];
          this.total = Number(res?.meta?.total ?? this.alerts.length);
          this.loading = false;
        },
        error: () => {
          // The rows are dropped on purpose: showing the previous page under a
          // failure banner would let somebody act on figures that may be stale.
          this.alerts = [];
          this.total = 0;
          this.loading = false;
          this.loadFailed = true;
        }
      });
  }

  /**
   * Body of `POST /api/asset-alerts/search`.
   *
   * It has to be the search route, not the plain index: Orion accepts
   * `filters[0][field]=…` on `GET /api/asset-alerts` and then ignores it,
   * answering 200 with the whole table. The inbox was showing alerts already
   * resolved because of exactly that — the filter was written, sent, and
   * silently dropped.
   *
   * Filtering server side is not a detail either: a page holds at most 20 rows,
   * so narrowing an already-truncated page in the browser would hide the very
   * alerts the filter was meant to surface.
   */
  private buildSearch(): OrionSearchBody {
    const filters: OrionFilter[] = [];

    if (this.selectedSeverity) {
      filters.push({
        field: 'severity',
        operator: '=',
        value: this.selectedSeverity
      });
    }
    if (this.selectedType) {
      filters.push({ field: 'type', operator: '=', value: this.selectedType });
    }

    if (this.selectedStatus) {
      filters.push({
        field: 'status',
        operator: '=',
        value: this.selectedStatus
      });
    } else {
      // "All" means all of the inbox, not all of the history. `!= resolved` is
      // exactly `open` or `acknowledged` — there is no fourth status.
      filters.push({ field: 'status', operator: '!=', value: 'resolved' });
    }

    return {
      filters,
      // Worst first. `severity` is a plain string column, so ascending puts
      // `critical` before `warning` (the backend's `sortableBy()` documents the
      // same thing); `raised_at` descending then breaks the tie with the most
      // recent finding.
      sort: [
        { field: 'severity', direction: 'asc' },
        { field: 'raised_at', direction: 'desc' }
      ]
    };
  }

  // -------------------------------------------------------------- actions --

  isBusy(alert: AssetAlert): boolean {
    return this.busy.has(alert.id);
  }

  /**
   * Acknowledging is reversible and low stakes — "I have seen it, it is mine" —
   * so it fires straight away. The row stays in the list: acknowledged is NOT
   * resolved, and the template says so with a chip and a note.
   */
  acknowledge(alert: AssetAlert): void {
    if (!this.canManage || this.isBusy(alert)) {
      return;
    }

    this.busy.add(alert.id);
    this.assetsApi.acknowledgeAlert(alert.id).subscribe({
      next: (updated) => {
        this.busy.delete(alert.id);
        this.replace(alert, updated);
        this.notify('assets.alerts.acknowledged_ok');
      },
      error: (err) => {
        this.busy.delete(alert.id);
        this.notifyError(err);
      }
    });
  }

  /**
   * Resolving is the one act that makes an alert leave the inbox, so it asks
   * first.
   */
  confirmResolve(alert: AssetAlert): void {
    if (!this.canManage || this.isBusy(alert)) {
      return;
    }

    this.dialog
      .open(ResolveAlertDialogComponent, {
        width: '520px',
        data: { names: [this.alertName(alert)] }
      })
      .afterClosed()
      .subscribe((confirmed) => {
        if (confirmed) {
          this.resolve(alert);
        }
      });
  }

  private resolve(alert: AssetAlert): void {
    this.busy.add(alert.id);
    this.assetsApi.resolveAlert(alert.id).subscribe({
      next: (updated) => {
        this.busy.delete(alert.id);

        if (this.selectedStatus === 'resolved') {
          // The user is explicitly looking at resolved alerts: keep the row and
          // let it show its new status.
          this.replace(alert, updated);
        } else {
          this.remove(alert);
        }

        this.notify('assets.alerts.resolved_ok');
      },
      error: (err) => {
        this.busy.delete(alert.id);
        this.notifyError(err);
      }
    });
  }

  /**
   * Swaps a row for the one the API answered with, in place — no refetch, so
   * the page the user is reading does not jump under the cursor.
   *
   * The updated row is MERGED over the old one, never substituted: the
   * acknowledge / resolve endpoints answer with the alert's own columns only,
   * without the flat `asset_name` / `portfolio_name` sub-selects the index adds.
   * A plain replacement would blank the two links in the row that was just
   * acted on.
   */
  private replace(alert: AssetAlert, updated: AssetAlert | null): void {
    if (!updated) {
      return;
    }

    const index = this.alerts.indexOf(alert);
    if (index === -1) {
      return;
    }

    const next = [...this.alerts];
    next[index] = { ...alert, ...updated };
    this.alerts = next;
  }

  /** Drops a resolved row and keeps the paginator honest. */
  private remove(alert: AssetAlert): void {
    this.alerts = this.alerts.filter((row) => row !== alert);
    this.total = Math.max(0, this.total - 1);

    if (this.alerts.length === 0 && this.total > 0) {
      // The page just emptied while others remain: step back if this was not
      // the first page, then refill, so the user is never left staring at an
      // empty inbox that is not actually empty.
      if (this.pageIndex > 0) {
        this.pageIndex--;
      }
      this.load();
    }
  }

  // ------------------------------------------------------------ rendering --

  /**
   * `Underperformance — Solar Park A`: what the confirmation dialog lists, so
   * the question names the alert being closed rather than a bare id.
   */
  alertName(alert: AssetAlert): string {
    const type = this.translate.instant(alertTypeLabel(alert.type));
    const asset =
      alert.asset_name || this.translate.instant('assets.common.unknown');
    return `${type} — ${asset}`;
  }

  /** `87,5 %`, or an em dash when the alert carries no rate (missing data). */
  achievementLabel(alert: AssetAlert): string {
    const rate = formatNumber(alert.achievement_rate);
    return rate === '—' ? rate : `${rate} %`;
  }

  /**
   * Days since the asset last reported. `null` when it never did, or when the
   * measurement is from today — in both cases the template shows something else
   * instead of a "silent for 0 days" that reads like a bug.
   */
  silentDays(alert: AssetAlert): number | null {
    const days = daysSince(alert.last_measured_on);
    return days && days > 0 ? days : null;
  }

  /**
   * A coloured left edge on the row. Severity is the first thing to read on an
   * inbox, before any word: the eye finds the critical rows before it starts
   * parsing asset names.
   */
  rowAccentClass(alert: AssetAlert): string {
    if (alert.status === 'resolved') {
      return 'border-l-4 border-transparent';
    }
    return alert.severity === 'critical'
      ? 'border-l-4 border-rose-500'
      : 'border-l-4 border-amber-400';
  }

  /**
   * Keyed by id so that acknowledging one row rebuilds that row only: without
   * it, `replace()` handing back a new array would re-render every row and lose
   * the focus of whoever is working through the list with the keyboard.
   */
  trackById(_index: number, alert: AssetAlert): number {
    return alert.id;
  }

  // ------------------------------------------------------------ feedback --

  private notify(key: string): void {
    this.snackbar.open(
      this.translate.instant(key),
      this.translate.instant('global.close'),
      { duration: SNACKBAR_DURATION }
    );
  }

  private notifyError(err: unknown): void {
    // The API explains a refused transition ("already resolved") in `message`;
    // that is more useful than the generic sentence, so it wins when present.
    const apiMessage = (err as { error?: { message?: string } })?.error
      ?.message;
    this.snackbar.open(
      apiMessage || this.translate.instant('assets.alerts.action_failed'),
      this.translate.instant('global.close'),
      { duration: SNACKBAR_DURATION }
    );
  }
}
