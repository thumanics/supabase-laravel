import { UpperCasePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, input, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops-http';
import { SsoProviderDialogComponent, SsoProviderDialogData } from './sso-provider-dialog.component';
import { SsoProvider, SsoProvidersService } from './sso-providers.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › single sign-on providers (Supabase: auth.admin SSO providers):
 * the identity providers (OpenID Connect or SAML) that sign in the accounts
 * of their e-mail domains. CRUD on /auth/v1/admin/sso/providers; the
 * addresses each identity provider must be given are shown with a copy
 * button. Secrets are written, never shown.
 */
@Component({
  selector: 'vex-studio-sso-providers',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    UpperCasePipe,
    RouterLink,
    MatButtonModule,
    MatIconModule,
    MatSlideToggleModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './sso-providers.component.html'
})
export class SsoProvidersComponent implements OnInit {
  private readonly providers = inject(SsoProvidersService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  /** Shown as a tab of Studio › Fournisseurs d'identité: no page header of its own. */
  readonly embedded = input(false);

  protected readonly columns = ['name', 'type', 'domains', 'login', 'enabled', 'actions'];
  protected readonly trackById = (_index: number, row: SsoProvider): string => row.id;

  readonly rows = signal<SsoProvider[]>([]);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Id of the provider a write is running on. */
  readonly busy = signal<string | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.providers.list();
    this.error.set(error);
    this.rows.set(data ?? []);
    this.loading.set(false);
  }

  /** Create, edit, or (with `view: 'urls'`) only show what the identity provider needs. */
  async openEditor(provider?: SsoProvider, view: SsoProviderDialogData['view'] = 'form'): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<SsoProviderDialogComponent, SsoProviderDialogData, SsoProvider>(SsoProviderDialogComponent, {
          width: '720px',
          maxWidth: '95vw',
          // The step showing the addresses must be left with its button.
          disableClose: view === 'form',
          data: { provider, view }
        })
        .afterClosed()
    );
    if (saved) {
      this.notify(provider ? 'studio_sso.updated' : 'studio_sso.created');
      await this.load();
    }
  }

  async toggle(provider: SsoProvider, enabled: boolean): Promise<void> {
    this.busy.set(provider.id);
    const { data, error } = await this.providers.setEnabled(provider, enabled);
    this.busy.set(null);
    if (error) {
      this.fail(error);
    }
    // On failure the row is written back as it was, so the switch snaps back.
    const next = data ?? { ...provider };
    this.rows.update((rows) => rows.map((row) => (row.id === next.id ? next : row)));
  }

  async remove(provider: SsoProvider): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_sso.delete_confirm', { name: provider.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(provider.id);
    const { error } = await this.providers.remove(provider.id);
    this.busy.set(null);
    if (error) {
      this.fail(error);
      return;
    }
    this.notify('studio_sso.deleted');
    await this.load();
  }

  private fail(error: OpsError): void {
    const detail = error.details ? Object.values(error.details)[0]?.[0] : null;
    const message =
      error.code === 'reauthentication_required'
        ? this.translate.instant('studio_sso.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${detail ?? error.message}`;
    this.snackbar.open(message, undefined, { duration: 6000 });
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }
}
