import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslateModule } from '@ngx-translate/core';
import { VaultLogEntry, VaultSecret, VaultService } from './vault.service';

export interface VaultVersionsDialogData {
  secret: VaultSecret;
}

/**
 * Versions kept for a secret (rollback makes one current again, as a new
 * version) and the access log of the secret. Closes with the updated secret
 * after a rollback.
 */
@Component({
  selector: 'vex-vault-versions-dialog',
  imports: [DatePipe, MatDialogModule, MatButtonModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'studio_vault.versions.title' | translate: { name: data.secret.name } }}</h2>
    <mat-dialog-content>
      <h3 class="sp-heading">{{ 'studio_vault.versions.kept' | translate }}</h3>
      <ul class="m-0 p-0 list-none flex flex-col gap-2 mb-4">
        <li class="flex items-center gap-3 border rounded p-2" data-testid="vault-version-current">
          <span class="flex-auto">v{{ secret().version }} · {{ 'studio_vault.versions.current' | translate }}</span>
        </li>
        @for (entry of secret().versions; track entry.version) {
          <li class="flex items-center gap-3 border rounded p-2" data-testid="vault-version">
            <span class="flex-auto">v{{ entry.version }} · {{ entry.created_at | date: 'short' }}</span>
            <button mat-stroked-button type="button" [disabled]="busy()" (click)="rollback(entry.version)">
              {{ 'studio_vault.versions.rollback' | translate }}
            </button>
          </li>
        }
      </ul>
      @if (error(); as message) {
        <p class="text-red-600 text-sm" role="alert">{{ message | translate }}</p>
      }

      <h3 class="sp-heading">{{ 'studio_vault.log.title' | translate }}</h3>
      @if (log().length === 0) {
        <p class="sp-muted">{{ 'studio_vault.log.none' | translate }}</p>
      } @else {
        <ul class="m-0 p-0 list-none flex flex-col gap-1 text-sm">
          @for (entry of log(); track $index) {
            <li data-testid="vault-log-entry">
              {{ entry.at | date: 'short' }} · {{ 'studio_vault.log.actions.' + entry.action | translate }} ·
              {{ entry.actor_type === 'user' ? ('studio_vault.log.user' | translate) + ' #' + entry.actor : entry.actor }}
            </li>
          }
        </ul>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="close()">{{ 'studio_vault.reveal.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class VaultVersionsDialogComponent implements OnInit {
  protected readonly data = inject<VaultVersionsDialogData>(MAT_DIALOG_DATA);
  private readonly vault = inject(VaultService);
  private readonly ref = inject<MatDialogRef<VaultVersionsDialogComponent, VaultSecret>>(MatDialogRef);

  readonly secret = signal(this.data.secret);
  readonly log = signal<VaultLogEntry[]>([]);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  private changed = false;

  async ngOnInit(): Promise<void> {
    await this.loadLog();
  }

  async rollback(version: number): Promise<void> {
    this.busy.set(true);
    this.error.set(null);
    const { data, error } = await this.vault.rollback(this.secret().name, version);
    this.busy.set(false);
    if (error || !data) {
      this.error.set(error?.code === 'reauthentication_required' ? 'studio_vault.errors.reauthentication_required' : 'studio_vault.errors.generic');
      return;
    }
    this.changed = true;
    this.secret.set(data);
    await this.loadLog();
  }

  close(): void {
    this.ref.close(this.changed ? this.secret() : undefined);
  }

  private async loadLog(): Promise<void> {
    const { data } = await this.vault.log(this.secret().name);
    this.log.set(data ?? []);
  }
}
