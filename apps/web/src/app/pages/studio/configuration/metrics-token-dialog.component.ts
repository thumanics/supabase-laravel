import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';

export interface MetricsTokenDialogData {
  /** Asks the API for a new token (the page wraps it in the re-authentication). */
  rotate: () => Promise<{ data: string | null; error: OpsError | null }>;
}

/**
 * Rotation of the Prometheus token: a confirmation (the old token stops
 * working at once), then the new token, shown once with a copy button. Closing
 * the dialog loses it: the API never sends it again.
 */
@Component({
  selector: 'vex-metrics-token-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'studio_configuration.token.title' | translate }}</h2>
    <mat-dialog-content class="flex flex-col gap-3">
      @if (token(); as value) {
        <p class="m-0 text-sm" role="alert" data-testid="token-warning">{{ 'studio_configuration.token.shown_once' | translate }}</p>
        <mat-form-field subscriptSizing="dynamic">
          <mat-label>{{ 'studio_configuration.token.label' | translate }}</mat-label>
          <input matInput readonly data-testid="token-value" [value]="value" (focus)="select($event)" />
        </mat-form-field>
        <p class="m-0 text-sm sp-muted">{{ 'studio_configuration.token.usage' | translate }}</p>
      } @else {
        <p class="m-0" data-testid="token-confirm-text">{{ 'studio_configuration.token.confirm' | translate }}</p>
        @if (error(); as message) {
          <p class="m-0 sp-alert" role="alert">{{ message }}</p>
        }
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      @if (token()) {
        <button mat-stroked-button type="button" data-testid="token-copy" (click)="copy()">
          {{ (copied() ? 'studio_configuration.token.copied' : 'studio_configuration.token.copy') | translate }}
        </button>
        <button mat-flat-button color="primary" type="button" data-testid="token-close" mat-dialog-close>
          {{ 'studio_ops.common.close' | translate }}
        </button>
      } @else {
        <button mat-button type="button" mat-dialog-close [disabled]="busy()" data-testid="token-cancel">
          {{ 'studio_ops.common.cancel' | translate }}
        </button>
        <button mat-flat-button color="warn" type="button" data-testid="token-generate" [disabled]="busy()" (click)="generate()">
          {{ 'studio_configuration.token.generate' | translate }}
        </button>
      }
    </mat-dialog-actions>
  `
})
export class MetricsTokenDialogComponent {
  private readonly data = inject<MetricsTokenDialogData>(MAT_DIALOG_DATA);

  readonly token = signal<string | null>(null);
  readonly busy = signal(false);
  readonly copied = signal(false);
  readonly error = signal<string | null>(null);

  async generate(): Promise<void> {
    this.busy.set(true);
    this.error.set(null);
    const { data, error } = await this.data.rotate();
    this.busy.set(false);
    if (error || !data) {
      this.error.set(error?.message ?? 'error');
      return;
    }
    this.token.set(data);
  }

  async copy(): Promise<void> {
    const value = this.token();
    if (!value) {
      return;
    }
    try {
      await navigator.clipboard.writeText(value);
      this.copied.set(true);
    } catch {
      // Clipboard refused (insecure origin): the field stays selectable.
      this.copied.set(false);
    }
  }

  protected select(event: Event): void {
    (event.target as HTMLInputElement).select();
  }
}
