import { ChangeDetectionStrategy, Component, OnDestroy, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';

export interface AccessTokenShownData {
  name: string;
  token: string;
}

/** Shows a new token once, with a copy button: it cannot be read again. */
@Component({
  selector: 'vex-access-token-shown-dialog',
  imports: [MatDialogModule, MatButtonModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'access_tokens.shown.title' | translate }}</h2>
    <mat-dialog-content>
      <p class="mb-3 text-secondary">{{ 'access_tokens.shown.intro' | translate: { name: data.name } }}</p>
      @if (token(); as value) {
        <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="pat-token">{{ value }}</pre>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" data-testid="pat-copy" [disabled]="!token()" (click)="copy()">{{ 'access_tokens.shown.copy' | translate }}</button>
      <button mat-flat-button color="primary" type="button" mat-dialog-close>{{ 'access_tokens.shown.done' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class AccessTokenShownDialogComponent implements OnDestroy {
  protected readonly data = inject<AccessTokenShownData>(MAT_DIALOG_DATA);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly token = signal<string | null>(this.data.token);

  async copy(): Promise<void> {
    const value = this.token();
    if (!value) {
      return;
    }
    try {
      await navigator.clipboard.writeText(value);
      this.snackbar.open(this.translate.instant('access_tokens.shown.copied'), undefined, { duration: 3000 });
    } catch {
      this.snackbar.open(this.translate.instant('access_tokens.shown.copy_failed'), undefined, { duration: 4000 });
    }
  }

  ngOnDestroy(): void {
    this.token.set(null);
  }
}
