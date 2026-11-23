import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { OpsError } from '../ops/ops-http';
import { VaultRevealDialogComponent, VaultRevealDialogData } from './vault-reveal-dialog.component';
import { VaultSecretDialogComponent, VaultSecretDialogData, VaultSecretDialogMode } from './vault-secret-dialog.component';
import { VaultVersionsDialogComponent, VaultVersionsDialogData } from './vault-versions-dialog.component';
import { VaultOverview, VaultSecret, VaultService } from './vault.service';

/**
 * Studio › Coffre de secrets: the secrets (name, description, who uses it,
 * version, last access: never the value), creation, edition, rotation, versions
 * with rollback and access log, the audited reveal (30 s) and deletion (refused
 * while a component uses the secret).
 */
@Component({
  selector: 'vex-studio-vault',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatProgressBarModule, PageToolbarComponent, TranslateModule],
  templateUrl: './vault.component.html'
})
export class VaultComponent implements OnInit {
  private readonly api = inject(VaultService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly overview = signal<VaultOverview | null>(null);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal<OpsError | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error);
    if (data) {
      this.overview.set(data);
    }
  }

  /** `platform_settings:captcha_secret` → "Configuration : captcha_secret". */
  usedByLabel(reference: string): string {
    const [component, key] = reference.split(':');
    return `${this.translate.instant(`studio_vault.used_by.${component}`)} : ${key ?? ''}`;
  }

  async open(mode: VaultSecretDialogMode, secret?: VaultSecret): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<VaultSecretDialogComponent, VaultSecretDialogData, VaultSecret>(VaultSecretDialogComponent, { data: { mode, secret }, width: '520px' })
        .afterClosed()
    );
    if (saved) {
      this.snackbar.open(this.translate.instant(`studio_vault.dialog.${mode}.done`), undefined, { duration: 4000 });
      await this.load();
    }
  }

  async reveal(secret: VaultSecret): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.reveal(secret.name);
    this.busy.set(false);
    if (error || !data) {
      this.fail(error);
      return;
    }
    this.dialog.open<VaultRevealDialogComponent, VaultRevealDialogData>(VaultRevealDialogComponent, { data: { revealed: data }, width: '520px', disableClose: true });
    await this.load();
  }

  async versions(secret: VaultSecret): Promise<void> {
    const changed = await firstValueFrom(
      this.dialog
        .open<VaultVersionsDialogComponent, VaultVersionsDialogData, VaultSecret>(VaultVersionsDialogComponent, { data: { secret }, width: '560px' })
        .afterClosed()
    );
    if (changed) {
      await this.load();
    }
  }

  async remove(secret: VaultSecret): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_vault.confirm_delete', { name: secret.name }) }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(true);
    const { error } = await this.api.remove(secret.name);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.snackbar.open(this.translate.instant('studio_vault.deleted'), undefined, { duration: 4000 });
    await this.load();
  }

  private fail(error: OpsError | null): void {
    const message =
      error?.code === 'reauthentication_required'
        ? this.translate.instant('studio_vault.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${error?.message ?? ''}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }
}
