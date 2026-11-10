import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTableModule } from '@angular/material/table';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError, formatDuration, statusTone, trackById } from '../ops-http';
import { CronJob, CronJobRun, CronService } from './cron.service';

/** History of the runs of one scheduled job (GET /api/cron/jobs/{job}/runs). */
@Component({
  selector: 'vex-cron-runs-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatDialogModule, MatPaginatorModule, MatProgressBarModule, MatTableModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'studio_ops.cron.runs.title' | translate: { name: job.name } }}</h2>
    <mat-dialog-content>
      @if (loading()) {
        <mat-progress-bar mode="indeterminate" />
      }
      @if (error(); as failure) {
        <div role="alert" class="rounded border border-red-300 bg-red-50 text-red-800 p-3 text-sm my-2">
          {{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}
        </div>
      }
      <table mat-table [dataSource]="rows()" [trackBy]="trackById" class="w-full">
        <ng-container matColumnDef="started_at">
          <th mat-header-cell *matHeaderCellDef>{{ 'studio_ops.common.date' | translate }}</th>
          <td mat-cell *matCellDef="let run" class="whitespace-nowrap">{{ run.started_at | date: 'short' }}</td>
        </ng-container>
        <ng-container matColumnDef="trigger">
          <th mat-header-cell *matHeaderCellDef>{{ 'studio_ops.cron.runs.trigger' | translate }}</th>
          <td mat-cell *matCellDef="let run">{{ 'studio_ops.cron.triggers.' + run.trigger | translate }}</td>
        </ng-container>
        <ng-container matColumnDef="status">
          <th mat-header-cell *matHeaderCellDef>{{ 'studio_ops.common.status' | translate }}</th>
          <td mat-cell *matCellDef="let run">
            <span class="rounded px-2 py-0.5 text-xs font-medium" [class]="statusTone(run.status)">
              {{ 'studio_ops.status.' + run.status | translate }}
            </span>
          </td>
        </ng-container>
        <ng-container matColumnDef="duration">
          <th mat-header-cell *matHeaderCellDef>{{ 'studio_ops.common.duration' | translate }}</th>
          <td mat-cell *matCellDef="let run">{{ formatDuration(run.duration_ms) }}</td>
        </ng-container>
        <ng-container matColumnDef="output">
          <th mat-header-cell *matHeaderCellDef>{{ 'studio_ops.cron.runs.output' | translate }}</th>
          <td mat-cell *matCellDef="let run" class="text-xs font-mono break-all">{{ run.error ?? run.output ?? '—' }}</td>
        </ng-container>
        <tr mat-header-row *matHeaderRowDef="columns"></tr>
        <tr mat-row *matRowDef="let row; columns: columns"></tr>
        <tr class="mat-row" *matNoDataRow>
          <td class="mat-cell p-6 text-center text-secondary" [attr.colspan]="columns.length">
            {{ 'studio_ops.cron.runs.empty' | translate }}
          </td>
        </tr>
      </table>
      <mat-paginator
        [length]="total()"
        [pageIndex]="page() - 1"
        [pageSize]="perPage"
        [hidePageSize]="true"
        (page)="onPage($event)" />
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="load()">{{ 'studio_ops.common.refresh' | translate }}</button>
      <button mat-button type="button" mat-dialog-close>{{ 'studio_ops.common.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class CronRunsDialogComponent implements OnInit {
  private readonly cron = inject(CronService);
  protected readonly job = inject<CronJob>(MAT_DIALOG_DATA);

  protected readonly columns = ['started_at', 'trigger', 'status', 'duration', 'output'];
  protected readonly trackById = trackById;
  protected readonly perPage = 10;
  protected readonly statusTone = statusTone;
  protected readonly formatDuration = formatDuration;

  readonly rows = signal<CronJobRun[]>([]);
  readonly total = signal(0);
  readonly page = signal(1);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.cron.runs(this.job.id, { page: this.page(), per_page: this.perPage });
    this.error.set(error);
    this.rows.set(data?.items ?? []);
    this.total.set(data?.total ?? 0);
    this.loading.set(false);
  }

  onPage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    void this.load();
  }
}
