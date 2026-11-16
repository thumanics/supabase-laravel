import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { MfaStepUpService } from 'src/app/auth/mfa/mfa-step-up/mfa-step-up.service';
import { PasskeyService } from 'src/app/auth/sign-in/passkey.service';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { isMethodDisabled, signInErrorKey } from 'src/app/auth/sign-in/sign-in-errors';
import { AuthClient, Passkey } from 'src/app/core/auth-client';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';

/**
 * Passkeys of the account, in the settings page: list (name, creation and
 * last use, synced or bound to one device), add, remove.
 *
 * A passkey opens the account by itself, so adding or removing one needs a
 * recent authentication (`auth.reauth`: the password is asked, as for the
 * other sensitive actions) and, on an account with a second factor, an
 * aal2 session (step-up). The name is chosen when the passkey is added:
 * the API has no route to change it afterwards.
 */
@Component({
  selector: 'vex-passkeys-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatFormFieldModule, MatIconModule, MatInputModule, MatProgressSpinnerModule, TranslateModule],
  template: `
    <div class="flex flex-col gap-4 py-2">
      @if (loading()) {
        <div class="flex justify-center py-4">
          <mat-progress-spinner mode="indeterminate" diameter="30" [attr.aria-label]="'passkeys.loading' | translate" />
        </div>
      } @else if (disabled()) {
        <p class="m-0 text-secondary" data-testid="passkeys-disabled">{{ 'passkeys.disabled' | translate }}</p>
      } @else {
        @if (passkeys().length === 0) {
          <p class="m-0 text-secondary" data-testid="passkeys-empty">{{ 'passkeys.empty' | translate }}</p>
        } @else {
          <ul class="m-0 p-0 list-none flex flex-col gap-2" [attr.aria-label]="'card.passkeys.title' | translate">
            @for (passkey of passkeys(); track passkey.id) {
              <li class="flex flex-wrap items-center gap-3 border rounded p-3" data-testid="passkey">
                <mat-icon svgIcon="mat:fingerprint" class="text-primary-600 flex-none" aria-hidden="true"></mat-icon>
                <div class="flex-auto min-w-0 basis-40">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium truncate">{{ passkey.friendly_name || ('passkeys.default_name' | translate) }}</span>
                    @if (passkey.backed_up !== null) {
                      <span class="sp-pill" [class.sp-pill--info]="passkey.backed_up">
                        {{ (passkey.backed_up ? 'passkeys.synced' : 'passkeys.device_bound') | translate }}
                      </span>
                    }
                  </div>
                  <div class="text-secondary text-sm">
                    {{ 'passkeys.added_on' | translate }} {{ passkey.created_at | date: 'mediumDate' }}
                    ·
                    @if (passkey.last_used_at) {
                      {{ 'passkeys.last_used' | translate }} {{ passkey.last_used_at | date: 'short' }}
                    } @else {
                      {{ 'passkeys.never_used' | translate }}
                    }
                  </div>
                </div>
                <button
                  mat-stroked-button
                  color="warn"
                  type="button"
                  [disabled]="busy()"
                  [attr.aria-label]="'passkeys.remove_named' | translate: { name: passkey.friendly_name || ('passkeys.default_name' | translate) }"
                  (click)="remove(passkey)">
                  {{ 'passkeys.remove' | translate }}
                </button>
              </li>
            }
          </ul>
        }

        @if (supported) {
          <form class="flex flex-col sm:flex-row gap-2 sm:items-start" (submit)="$event.preventDefault(); add()">
            <mat-form-field class="flex-auto">
              <mat-label>{{ 'passkeys.name_label' | translate }}</mat-label>
              <input
                #nameInput
                matInput
                name="passkey_name"
                maxlength="128"
                autocomplete="off"
                [placeholder]="'passkeys.name_placeholder' | translate"
                [value]="friendlyName()"
                [disabled]="busy()"
                (input)="friendlyName.set(nameInput.value)" />
              <mat-hint>{{ 'passkeys.name_hint' | translate }}</mat-hint>
            </mat-form-field>
            <button mat-raised-button color="primary" type="submit" class="mt-2" data-testid="passkey-add" [disabled]="busy()">
              {{ 'passkeys.add' | translate }}
            </button>
          </form>
        } @else {
          <p class="m-0 text-secondary text-sm" data-testid="passkeys-unsupported">{{ 'passkeys.unsupported' | translate }}</p>
        }
      }

      @if (errorKey(); as key) {
        <p class="m-0 text-red-600 text-sm" role="alert" data-testid="passkeys-error">{{ key | translate }}</p>
      }
    </div>
  `
})
export class PasskeysSettingsComponent implements OnInit {
  private readonly auth = inject(AuthClient);
  private readonly ceremony = inject(PasskeyService);
  private readonly reauth = inject(ReauthService);
  private readonly stepUp = inject(MfaStepUpService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  /** The browser can create a passkey here. */
  protected readonly supported = this.ceremony.supported();

  readonly loading = signal(true);
  readonly busy = signal(false);
  /** The server has passkeys turned off (404 `disabled`). */
  readonly disabled = signal(false);
  readonly passkeys = signal<Passkey[]>([]);
  readonly friendlyName = signal('');
  readonly errorKey = signal<string | null>(null);

  async ngOnInit(): Promise<void> {
    await this.reload();
    this.loading.set(false);
  }

  async add(): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);
    // Both gates sit on the request for the options: each prompt (password,
    // second factor) is followed by a fresh ceremony.
    const { data, error } = await this.reauth.run(() =>
      this.stepUp.run(() => this.ceremony.register(this.friendlyName().trim() || null))
    );
    this.busy.set(false);

    if (error || !data) {
      this.errorKey.set(signInErrorKey(error));
      return;
    }
    this.friendlyName.set('');
    this.notify('passkeys.added');
    await this.reload();
  }

  async remove(passkey: Passkey): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: {
            message: this.translate.instant('passkeys.confirm_remove', {
              name: passkey.friendly_name || this.translate.instant('passkeys.default_name')
            })
          }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }

    this.busy.set(true);
    this.errorKey.set(null);
    const { error } = await this.reauth.run(() => this.stepUp.run(() => this.auth.passkeys.remove(passkey.id)));
    this.busy.set(false);

    if (error) {
      this.errorKey.set(signInErrorKey(error));
      return;
    }
    this.notify('passkeys.removed');
    await this.reload();
  }

  private async reload(): Promise<void> {
    const { data, error } = await this.auth.passkeys.list();
    this.disabled.set(isMethodDisabled(error));
    if (error) {
      this.errorKey.set(this.disabled() ? null : signInErrorKey(error));
      return;
    }
    this.passkeys.set(data ?? []);
  }

  private notify(key: string): void {
    this.snackBar.open(this.translate.instant(key), this.translate.instant('global.close'), { duration: 5000 });
  }
}
