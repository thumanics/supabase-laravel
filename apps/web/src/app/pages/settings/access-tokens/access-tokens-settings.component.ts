import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, input, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { AccessTokenCreateDialogComponent } from './access-token-create-dialog.component';
import { AccessTokenShownData, AccessTokenShownDialogComponent } from './access-token-shown-dialog.component';
import { AccessToken, AccessTokensService, CreatedAccessToken } from './access-tokens.service';

/**
 * Personal access tokens (`sl_pat_…`): the account's own, in Settings >
 * Sécurité (list, create with scopes / expiry / addresses, show once, revoke)
 * or, with a `slug`, those of another account for an administrator (list and
 * revoke only, in Studio > Utilisateurs).
 */
@Component({
  selector: 'vex-access-tokens-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatProgressSpinnerModule, TranslateModule],
  template: `
    <div class="flex flex-col gap-3 py-2">
      @if (loading()) {
        <div class="flex justify-center py-4">
          <mat-progress-spinner mode="indeterminate" diameter="30" [attr.aria-label]="'access_tokens.loading' | translate" />
        </div>
      } @else if (tokens().length === 0) {
        <p class="m-0 text-secondary" data-testid="pat-empty">{{ 'access_tokens.empty' | translate }}</p>
      } @else {
        <ul class="m-0 p-0 list-none flex flex-col gap-2" [attr.aria-label]="'access_tokens.title' | translate">
          @for (token of tokens(); track token.id) {
            <li class="flex flex-wrap items-center gap-3 border rounded p-3" data-testid="pat">
              <div class="flex-auto min-w-0 basis-48">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="font-medium truncate">{{ token.name }}</span>
                  <span class="sp-pill" [class.sp-pill--info]="token.status === 'active'" [attr.data-testid]="'pat-status-' + token.id">
                    {{ 'access_tokens.status.' + token.status | translate }}
                  </span>
                  <code class="sp-small">{{ token.prefix }}…</code>
                </div>
                <div class="text-secondary text-sm">
                  {{ token.scopes.join(', ') }}
                  @if (token.tables?.length) {
                    · {{ 'access_tokens.tables' | translate }} {{ token.tables?.join(', ') }}
                  }
                  @if (token.buckets?.length) {
                    · {{ 'access_tokens.buckets' | translate }} {{ token.buckets?.join(', ') }}
                  }
                  @if (token.ip_allowlist?.length) {
                    · {{ 'access_tokens.ips' | translate }} {{ token.ip_allowlist?.join(', ') }}
                  }
                </div>
                <div class="text-secondary text-sm">
                  {{ 'access_tokens.expires_on' | translate }} {{ token.expires_at | date: 'mediumDate' }} ·
                  @if (token.last_used_at) {
                    {{ 'access_tokens.last_used' | translate }} {{ token.last_used_at | date: 'short' }} ({{ token.last_used_ip }})
                  } @else {
                    {{ 'access_tokens.never_used' | translate }}
                  }
                </div>
              </div>
              @if (token.status === 'active') {
                <button
                  mat-stroked-button
                  color="warn"
                  type="button"
                  [disabled]="busy()"
                  [attr.data-testid]="'pat-revoke-' + token.id"
                  [attr.aria-label]="'access_tokens.revoke_named' | translate: { name: token.name }"
                  (click)="revoke(token)">
                  {{ 'access_tokens.revoke' | translate }}
                </button>
              }
            </li>
          }
        </ul>
      }

      @if (!slug()) {
        <div>
          <button mat-flat-button color="primary" type="button" data-testid="pat-create" [disabled]="busy()" (click)="create()">
            {{ 'access_tokens.create.open' | translate }}
          </button>
        </div>
      }

      @if (error(); as key) {
        <p class="m-0 text-red-600 text-sm" role="alert" data-testid="pat-load-error">{{ key | translate }}</p>
      }
    </div>
  `
})
export class AccessTokensSettingsComponent implements OnInit {
  private readonly api = inject(AccessTokensService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  /** Administration of this account's tokens (no creation); empty: the caller's own. */
  readonly slug = input<string | null>(null);

  readonly tokens = signal<AccessToken[]>([]);
  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  async ngOnInit(): Promise<void> {
    await this.load();
    this.loading.set(false);
  }

  async create(): Promise<void> {
    const created = await firstValueFrom(
      this.dialog.open<AccessTokenCreateDialogComponent, void, CreatedAccessToken>(AccessTokenCreateDialogComponent, { width: '560px' }).afterClosed()
    );
    if (!created) {
      return;
    }
    this.dialog.open<AccessTokenShownDialogComponent, AccessTokenShownData>(AccessTokenShownDialogComponent, {
      data: { name: created.name, token: created.token },
      width: '560px',
      disableClose: true
    });
    await this.load();
  }

  async revoke(token: AccessToken): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('access_tokens.confirm_revoke', { name: token.name }) }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(true);
    const slug = this.slug();
    const { error } = slug ? await this.api.revokeForUser(slug, token.id) : await this.api.revoke(token.id);
    this.busy.set(false);
    if (error) {
      this.error.set('access_tokens.errors.generic');
      return;
    }
    this.snackbar.open(this.translate.instant('access_tokens.revoked'), undefined, { duration: 4000 });
    await this.load();
  }

  private async load(): Promise<void> {
    const slug = this.slug();
    const { data, error } = slug ? await this.api.listForUser(slug) : await this.api.list();
    this.error.set(error ? 'access_tokens.errors.load' : null);
    this.tokens.set(data ?? []);
  }
}
