import {
  Component,
  OnInit,
  OnDestroy,
  inject,
  ChangeDetectionStrategy,
  effect,
  input
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { Observable, Subscription } from 'rxjs';
import {
  UploadStatus,
  UploadStatusService
} from 'src/app/services/upload-status.service';

@Component({
  selector: 'app-upload-status-indicator',
  imports: [
    CommonModule,
    MatProgressSpinnerModule,
    MatProgressBarModule,
    MatIconModule,
    TranslateModule
  ],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    @if (uploadStatus$ | async; as status) {
      <div class="flex items-center space-x-2 min-h-[24px]">
        <!-- Mode upload en cours -->
        @if (status.isUploading) {
          <!-- Spinner pour l'initialisation (< 1%) -->
          @if (status.progress < 1) {
            <div class="flex items-center space-x-2">
              <mat-spinner
                diameter="20"
                strokeWidth="3"
                class="text-blue-500"></mat-spinner>
              <span class="text-xs text-blue-600 font-medium animate-pulse">{{
                'uploadStatus.initializing' | translate
              }}</span>
            </div>
          }
          <!-- Spinner + progress pour l'attente (1-4%) -->
          @if (status.progress >= 1 && status.progress < 5) {
            <div class="flex items-center space-x-2">
              <mat-spinner
                diameter="16"
                strokeWidth="2"
                class="text-orange-500"></mat-spinner>
              <div class="w-16">
                <mat-progress-bar
                  mode="determinate"
                  [value]="status.progress"
                  class="h-1"
                  color="warn">
                </mat-progress-bar>
              </div>
              <span class="text-xs text-orange-600 font-medium animate-pulse">{{
                'uploadStatus.waiting' | translate
              }}</span>
            </div>
          }
          <!-- Progress bar normale pour progression visible (>= 5%) -->
          @if (status.progress >= 5) {
            <div class="flex items-center space-x-2">
              <div class="w-20">
                <mat-progress-bar
                  mode="determinate"
                  [value]="status.progress"
                  class="h-2">
                </mat-progress-bar>
              </div>
              <span class="text-xs text-blue-600 font-medium min-w-[35px]"
                >{{ status.progress.toFixed(0) }}%</span
              >
            </div>
          }
        }
        <!-- Mode terminé avec succès -->
        @if (status.status === 'completed') {
          <div class="flex items-center space-x-1 animate-bounce">
            <mat-icon
              class="text-green-500"
              style="font-size: 18px; width: 18px; height: 18px;"
              >check_circle</mat-icon
            >
            <span class="text-xs text-green-600 font-medium">{{
              'uploadStatus.completed' | translate
            }}</span>
          </div>
        }
        <!-- Mode échoué -->
        @if (status.status === 'failed') {
          <div class="flex items-center space-x-1">
            <mat-icon
              class="text-red-500"
              style="font-size: 18px; width: 18px; height: 18px;"
              >error</mat-icon
            >
            <span class="text-xs text-red-600 font-medium">{{
              'uploadStatus.failed' | translate
            }}</span>
          </div>
        }
      </div>
    }
  `
})
export class UploadStatusIndicatorComponent implements OnInit, OnDestroy {
  private uploadStatusService = inject(UploadStatusService);

  readonly documentId = input.required<number>();
  /**
   * The row already holds its files: the job is over. Without the realtime
   * "job finished" event (no websocket reachable, a page reopened later) the
   * status stayed "waiting" for good, and the table hid the row's actions.
   */
  readonly processed = input(false);
  uploadStatus$!: Observable<UploadStatus | undefined>;
  private subscription?: Subscription;

  constructor() {
    effect(() => {
      const identifier = `doc-${this.documentId()}`;
      if (this.processed() && this.uploadStatusService.isUploadInProgress(identifier)) {
        this.uploadStatusService.completeUpload(identifier);
      }
    });
  }

  ngOnInit(): void {
    this.uploadStatus$ = this.uploadStatusService.getUploadStatus(
      `doc-${this.documentId()}`
    );

    // Debug: Log status changes
    this.subscription = this.uploadStatus$.subscribe((status) => {});
  }

  ngOnDestroy(): void {
    if (this.subscription) {
      this.subscription.unsubscribe();
    }
  }
}
