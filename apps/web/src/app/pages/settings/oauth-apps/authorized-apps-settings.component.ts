import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { AuthorizedApplication, OAuthService } from '../../oauth/oauth.service';

/**
 * Settings > Sécurité > Applications autorisées: the OAuth applications (MCP
 * assistants, third-party apps) that hold a grant of the account. Revoking one
 * ends its refresh tokens and access tokens at once.
 */
@Component({
  selector: 'vex-authorized-apps-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, TranslateModule],
  template: `
    <div class="flex flex-col gap-3 py-2">
      @if (!loading() && apps().length === 0) {
        <p class="m-0 text-secondary" data-testid="app-empty">{{ 'oauth.apps.empty' | translate }}</p>
      } @else {
        <ul class="m-0 p-0 list-none flex flex-col gap-2" [attr.aria-label]="'oauth.apps.title' | translate">
          @for (app of apps(); track app.id) {
            <li class="flex flex-wrap items-center gap-3 border rounded p-3" data-testid="app">
              <div class="flex-auto min-w-0 basis-48">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="font-medium truncate">{{ app.name }}</span>
                  @if (app.dynamic) {
                    <span class="sp-pill" data-testid="app-unverified">{{ 'oauth.apps.unverified' | translate }}</span>
                  }
                </div>
                <div class="text-secondary text-sm">{{ app.scopes.join(', ') }}</div>
                <div class="text-secondary text-sm">
                  {{ 'oauth.apps.authorized_on' | translate }} {{ app.authorized_at | date: 'mediumDate' }} ·
                  @if (app.last_used_at) {
                    {{ 'oauth.apps.last_used' | translate }} {{ app.last_used_at | date: 'short' }}
                  } @else {
                    {{ 'oauth.apps.never_used' | translate }}
                  }
                </div>
              </div>
              <button
                mat-stroked-button
                color="warn"
                type="button"
                [disabled]="busy()"
                [attr.data-testid]="'app-revoke-' + app.id"
                [attr.aria-label]="'oauth.apps.revoke_named' | translate: { name: app.name }"
                (click)="revoke(app)">
                {{ 'oauth.apps.revoke' | translate }}
              </button>
            </li>
          }
        </ul>
      }
      @if (error(); as key) {
        <p class="m-0 text-red-600 text-sm" role="alert" data-testid="app-error">{{ key | translate }}</p>
      }
    </div>
  `
})
export class AuthorizedAppsSettingsComponent implements OnInit {
  private readonly api = inject(OAuthService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly apps = signal<AuthorizedApplication[]>([]);
  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  async ngOnInit(): Promise<void> {
    await this.load();
    this.loading.set(false);
  }

  async revoke(app: AuthorizedApplication): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('oauth.apps.confirm_revoke', { name: app.name }) }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(true);
    const { error } = await this.api.revokeApplication(app.id);
    this.busy.set(false);
    if (error) {
      this.error.set('oauth.errors.generic');
      return;
    }
    this.snackbar.open(this.translate.instant('oauth.apps.revoked'), undefined, { duration: 4000 });
    await this.load();
  }

  private async load(): Promise<void> {
    const { data, error } = await this.api.applications();
    this.error.set(error ? 'oauth.errors.load' : null);
    this.apps.set(data ?? []);
  }
}
