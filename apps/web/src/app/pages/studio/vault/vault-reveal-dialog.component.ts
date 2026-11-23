import { ChangeDetectionStrategy, Component, OnDestroy, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { VaultRevealed } from './vault.service';

export interface VaultRevealDialogData {
  revealed: VaultRevealed;
}

/**
 * Shows a revealed value once, for `expires_in` seconds: the value is dropped
 * from memory and the dialog closes when the countdown ends. The reveal is
 * logged by the API.
 */
@Component({
  selector: 'vex-vault-reveal-dialog',
  imports: [MatDialogModule, MatButtonModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'studio_vault.reveal.title' | translate: { name: data.revealed.name } }}</h2>
    <mat-dialog-content>
      <p class="mb-3 text-secondary">{{ 'studio_vault.reveal.intro' | translate: { seconds: remaining() } }}</p>
      @if (value(); as secret) {
        <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="vault-revealed">{{ secret }}</pre>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" data-testid="vault-copy" [disabled]="!value()" (click)="copy()">{{ 'studio_vault.reveal.copy' | translate }}</button>
      <button mat-flat-button color="primary" type="button" mat-dialog-close>{{ 'studio_vault.reveal.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class VaultRevealDialogComponent implements OnDestroy {
  protected readonly data = inject<VaultRevealDialogData>(MAT_DIALOG_DATA);
  private readonly ref = inject(MatDialogRef<VaultRevealDialogComponent>);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly value = signal<string | null>(this.data.revealed.value);
  readonly remaining = signal(this.data.revealed.expires_in);
  private readonly timer = setInterval(() => this.tick(), 1000);

  async copy(): Promise<void> {
    const text = this.value();
    if (!text) {
      return;
    }
    try {
      await navigator.clipboard.writeText(text);
      this.snackbar.open(this.translate.instant('studio_vault.reveal.copied'), undefined, { duration: 3000 });
    } catch {
      this.snackbar.open(this.translate.instant('studio_vault.reveal.copy_failed'), undefined, { duration: 4000 });
    }
  }

  ngOnDestroy(): void {
    clearInterval(this.timer);
    this.value.set(null);
  }

  private tick(): void {
    this.remaining.update((seconds) => Math.max(0, seconds - 1));
    if (this.remaining() === 0) {
      this.value.set(null);
      this.ref.close();
    }
  }
}
