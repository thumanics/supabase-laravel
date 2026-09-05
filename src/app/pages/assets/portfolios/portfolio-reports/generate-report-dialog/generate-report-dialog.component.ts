import { CommonModule } from '@angular/common';
import { Component, DestroyRef, Inject, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDatepickerModule } from '@angular/material/datepicker';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';

import { AssetsApiService } from '../../../assets-api.service';
import {
  REPORT_PERIODS,
  ReportPeriod,
  reportPeriodLabel
} from '../../../assets.constants';
import {
  PortfolioReport,
  PortfolioReportWriteModel
} from '../../../assets.models';
import { nullIfBlank, toYmd } from '../../../assets.utils';

export interface GenerateReportDialogData {
  /** The portfolio slug — the generation route is keyed by slug, not by id. */
  slug: string;
  portfolioName: string;
}

/**
 * What the dialog hands back to the screen.
 *
 * `queued` carries the pending row the API answered with (202). `failed` is
 * only used for errors the user cannot fix from this form (a 500, a dropped
 * connection): the dialog closes and lets the screen show the generic snackbar.
 * A 422 never closes the dialog — see `submit()`.
 */
export type GenerateReportDialogResult =
  | { status: 'queued'; report: PortfolioReport | null }
  | { status: 'failed' };

@Component({
  selector: 'vex-generate-report-dialog',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    MatButtonModule,
    MatDatepickerModule,
    MatDialogModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    TranslateModule
  ],
  templateUrl: './generate-report-dialog.component.html'
})
export class GenerateReportDialogComponent {
  readonly periods = REPORT_PERIODS;
  readonly reportPeriodLabel = reportPeriodLabel;

  /**
   * Upper bound of the reference date picker. The server refuses a reference
   * date in the future, so the calendar simply cannot offer one — the rule is
   * enforced by the control rather than explained after the fact.
   */
  readonly today = new Date();

  period: ReportPeriod = 'quarter';
  /** Only meaningful for month/quarter/year. Empty means "today". */
  referenceDate: Date | null = null;
  /** Only meaningful — and required — for a custom period. */
  periodStart: Date | null = null;
  periodEnd: Date | null = null;
  title: string | null = null;

  submitting = false;
  /** Message returned by the API on a 422, shown verbatim. */
  apiError: string | null = null;

  private readonly destroyRef = inject(DestroyRef);

  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: GenerateReportDialogData,
    private readonly assetsApi: AssetsApiService,
    private readonly dialogRef: MatDialogRef<GenerateReportDialogComponent>
  ) {}

  get isCustom(): boolean {
    return this.period === 'custom';
  }

  /**
   * Switching the period type drops the fields that no longer apply: a stale
   * reference date left behind by a previous choice must never reach the API.
   */
  onPeriodChange(): void {
    this.apiError = null;
    if (this.isCustom) {
      this.referenceDate = null;
    } else {
      this.periodStart = null;
      this.periodEnd = null;
    }
  }

  /** The server refuses a reference date in the future — do not let it be sent. */
  get referenceDateInFuture(): boolean {
    const picked = toYmd(this.referenceDate);
    return picked !== null && picked > (toYmd(this.today) ?? '');
  }

  /** The server refuses `period_end` before `period_start` — same reasoning. */
  get rangeInverted(): boolean {
    const start = toYmd(this.periodStart);
    const end = toYmd(this.periodEnd);
    return start !== null && end !== null && end < start;
  }

  get missingCustomRange(): boolean {
    return this.isCustom && (!this.periodStart || !this.periodEnd);
  }

  get canSubmit(): boolean {
    if (this.submitting) {
      return false;
    }
    if (this.isCustom) {
      return !this.missingCustomRange && !this.rangeInverted;
    }
    return !this.referenceDateInFuture;
  }

  submit(): void {
    if (!this.canSubmit) {
      return;
    }

    // Dates are compared as `Y-m-d` strings everywhere, and that is exactly the
    // format the API expects — `toYmd` also copes with the Moment instances a
    // Moment date adapter would hand back. Optional text goes out as `null`,
    // never as an empty string.
    const payload: PortfolioReportWriteModel = {
      period: this.period,
      reference_date: this.isCustom ? null : toYmd(this.referenceDate),
      period_start: this.isCustom ? toYmd(this.periodStart) : null,
      period_end: this.isCustom ? toYmd(this.periodEnd) : null,
      title: nullIfBlank(this.title)
    };

    this.submitting = true;
    this.apiError = null;

    this.assetsApi
      .generateReport(this.data.slug, payload)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (report) => {
          this.submitting = false;
          // 202: the row exists and is pending. The screen owns the polling.
          this.dialogRef.close({ status: 'queued', report });
        },
        error: (err: unknown) => {
          this.submitting = false;
          const message = this.validationMessage(err);

          if (message) {
            // The server also refuses a period that is not over yet and a
            // portfolio without a single asset. Those answers are actionable,
            // so the dialog stays open and shows what the server said instead
            // of a generic failure the user cannot act on.
            this.apiError = message;
            return;
          }

          this.dialogRef.close({ status: 'failed' });
        }
      });
  }

  cancel(): void {
    this.dialogRef.close();
  }

  /**
   * Pulls the readable part out of a Laravel 422: the first field error when
   * there is one, the top-level message otherwise. Anything else (500, network)
   * returns null and is treated as a hard failure.
   */
  private validationMessage(err: unknown): string | null {
    const failure = err as {
      status?: number;
      error?: { message?: string; errors?: Record<string, string[]> };
    };

    if (failure?.status !== 422) {
      return null;
    }

    const errors = failure.error?.errors;
    if (errors) {
      const first = Object.keys(errors)
        .map((field) => errors[field]?.[0])
        .find((message) => !!message);
      if (first) {
        return first;
      }
    }

    return failure.error?.message ?? null;
  }
}
