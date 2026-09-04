import { CommonModule } from '@angular/common';
import { Component, DestroyRef, Inject, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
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
import { Observable, Subject, of, timer } from 'rxjs';
import { catchError, map, switchMap, take, takeUntil } from 'rxjs/operators';

import { AssetsApiService } from '../../assets-api.service';
import {
  METRICS,
  importStatusLabel,
  metricLabel
} from '../../assets.constants';
import { MetricImport } from '../../assets.models';
import { formatNumber } from '../../assets.utils';

export interface MetricImportDialogData {
  assetId: number;
  assetName: string;
  defaultUnit?: string | null;
}

/** 2s between polls, capped at ~5 minutes. */
const POLL_INTERVAL_MS = 2000;
const MAX_POLLS = 150;

@Component({
  selector: 'vex-metric-import-dialog',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    MatDialogModule,
    MatButtonModule,
    MatButtonToggleModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    TranslateModule
  ],
  templateUrl: './metric-import-dialog.component.html',
  styles: [
    `
      .numeric {
        font-variant-numeric: tabular-nums;
      }
    `
  ]
})
export class MetricImportDialogComponent {
  readonly metrics = METRICS;
  readonly metricLabel = metricLabel;
  readonly importStatusLabel = importStatusLabel;
  readonly formatNumber = formatNumber;

  file: File | null = null;
  metric: string | null = null;
  unit: string | null = null;
  source: string | null = null;

  uploading = false;
  polling = false;
  row: MetricImport | null = null;
  errorKey: string | null = null;
  /** Raw message returned by the API, when there is one. */
  apiError: string | null = null;

  private readonly destroyRef = inject(DestroyRef);
  private readonly stopPolling$ = new Subject<void>();

  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: MetricImportDialogData,
    private readonly assetsApi: AssetsApiService,
    private readonly dialogRef: MatDialogRef<MetricImportDialogComponent>
  ) {
    this.unit = data?.defaultUnit ?? null;
    this.dialogRef
      .afterClosed()
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.stopPolling$.next());
  }

  onFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    this.file = input.files && input.files.length ? input.files[0] : null;
    this.errorKey = null;
    this.apiError = null;
  }

  get canSubmit(): boolean {
    return !!this.file && !this.uploading && !this.polling;
  }

  get isFinished(): boolean {
    return this.row?.status === 'completed' || this.row?.status === 'failed';
  }

  get rejectedRows(): MetricImport['errors'] {
    return this.row?.errors ?? [];
  }

  submit(): void {
    if (!this.file) {
      this.errorKey = 'assets.import.errors.file_required';
      return;
    }

    const payload = new FormData();
    payload.append('file', this.file, this.file.name);
    if (this.metric) {
      payload.append('metric', this.metric);
    }
    if (this.unit) {
      payload.append('unit', this.unit);
    }
    if (this.source) {
      payload.append('source', this.source);
    }

    this.uploading = true;
    this.errorKey = null;
    this.apiError = null;

    this.assetsApi
      .importMetrics(this.data.assetId, payload)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (row) => {
          this.uploading = false;
          this.row = row;
          if (row?.id !== undefined && !this.isFinished) {
            this.startPolling(row.id);
          } else if (!row) {
            // 202 without a body: still follow the asset's latest import.
            this.startPolling(null);
          }
        },
        error: (err: unknown) => {
          this.uploading = false;
          this.apiError =
            (err as { error?: { message?: string } })?.error?.message ?? null;
          this.errorKey = 'assets.import.errors.upload_failed';
        }
      });
  }

  private startPolling(importId: number | null): void {
    this.polling = true;

    timer(POLL_INTERVAL_MS, POLL_INTERVAL_MS)
      .pipe(
        take(MAX_POLLS),
        switchMap(() => this.poll(importId)),
        takeUntil(this.stopPolling$),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe({
        next: (row) => {
          if (row) {
            this.row = row;
          }
          if (this.isFinished) {
            this.polling = false;
            this.stopPolling$.next();
          }
        },
        complete: () => {
          this.polling = false;
        }
      });
  }

  /**
   * Prefer the Orion show route; fall back to the filtered index when lot 2
   * only exposes the list.
   */
  private poll(importId: number | null): Observable<MetricImport | null> {
    const fromList = this.assetsApi.listMetricImports(this.data.assetId).pipe(
      map((rows) => {
        if (!rows.length) {
          return null;
        }
        if (importId === null) {
          return rows[0];
        }
        return rows.find((row) => row.id === importId) ?? null;
      }),
      catchError(() => of(null))
    );

    if (importId === null) {
      return fromList;
    }

    return this.assetsApi
      .getMetricImport(importId)
      .pipe(catchError(() => fromList));
  }

  close(): void {
    this.stopPolling$.next();
    this.dialogRef.close(this.row?.status === 'completed');
  }
}
