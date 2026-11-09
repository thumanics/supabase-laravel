import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { mfaErrorKey, normalizeTotpCode } from 'src/app/auth/mfa/mfa-errors';
import { MfaStepUpService } from 'src/app/auth/mfa/mfa-step-up/mfa-step-up.service';
import { AuthClient, Factor, TotpEnrollment } from 'src/app/core/auth-client';
import { ConfirmDialogComponent } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { QrCodeComponent } from 'src/app/shared/qr-code/qr-code.component';

/**
 * Authenticator app (TOTP) of the account, in the settings page: list,
 * enrol (QR code + secret, then a first code), remove (aal2 step-up).
 *
 * Supabase flow: enroll -> challenge/verify
 * (https://supabase.com/docs/guides/auth/auth-mfa/totp). Once a factor is
 * verified, every new login of the account needs a code (aal2).
 */
@Component({
    selector: 'vex-mfa-totp-settings',
    changeDetection: ChangeDetectionStrategy.OnPush,
    imports: [
        DatePipe,
        MatButtonModule,
        MatFormFieldModule,
        MatIconModule,
        MatInputModule,
        MatProgressSpinnerModule,
        TranslateModule,
        QrCodeComponent
    ],
    template: `
    <div class="flex flex-col gap-4 py-2">
      @if (loading()) {
        <div class="flex justify-center py-4">
          <mat-progress-spinner mode="indeterminate" diameter="30"></mat-progress-spinner>
        </div>
      } @else {
        @if (enrollment(); as pending) {
          <section class="flex flex-col gap-3" aria-labelledby="mfa-enroll-title">
            <h3 id="mfa-enroll-title" class="m-0 font-medium">{{ 'mfa.settings.scan' | translate }}</h3>
            <div class="flex flex-col sm:flex-row gap-4 items-center sm:items-start">
              <vex-qr-code [value]="pending.totp.uri" [label]="'mfa.settings.qr_label' | translate" [sizePx]="200"></vex-qr-code>
              <div class="flex flex-col gap-2 min-w-0">
                <span class="text-secondary text-sm">{{ 'mfa.settings.secret_label' | translate }}</span>
                <code class="font-mono text-base break-all select-all" data-testid="totp-secret">{{ groupedSecret() }}</code>
              </div>
            </div>

            <form class="flex flex-col sm:flex-row gap-2 sm:items-start" (submit)="$event.preventDefault(); confirmEnrollment()">
              <mat-form-field class="flex-auto">
                <mat-label>{{ 'mfa.code_label' | translate }}</mat-label>
                <input
                  #codeInput
                  matInput
                  name="code"
                  inputmode="numeric"
                  autocomplete="one-time-code"
                  maxlength="6"
                  required
                  [value]="code()"
                  [disabled]="busy()"
                  (input)="code.set(normalize(codeInput.value)); codeInput.value = code()" />
                <mat-hint>{{ 'mfa.code_hint' | translate }}</mat-hint>
              </mat-form-field>
              <button mat-raised-button color="primary" type="submit" class="mt-2" [disabled]="busy() || code().length !== 6">
                {{ 'mfa.settings.verify' | translate }}
              </button>
              <button mat-button type="button" class="mt-2" [disabled]="busy()" (click)="cancelEnrollment()">
                {{ 'global.cancel' | translate }}
              </button>
            </form>
          </section>
        } @else {
          @if (factors().length === 0) {
            <p class="m-0 text-secondary">{{ 'mfa.settings.empty' | translate }}</p>
          } @else {
            <ul class="m-0 p-0 list-none flex flex-col gap-2">
              @for (factor of factors(); track factor.id) {
                <li class="flex items-center gap-3 border rounded p-3">
                  <mat-icon svgIcon="mat:phonelink_lock" class="text-primary-600 flex-none"></mat-icon>
                  <div class="flex-auto min-w-0">
                    <div class="font-medium truncate">{{ factor.friendly_name || ('mfa.settings.default_name' | translate) }}</div>
                    <div class="text-secondary text-sm">
                      {{ 'mfa.settings.added_on' | translate }} {{ factor.created_at | date: 'mediumDate' }}
                      @if (factor.last_used_at) {
                        · {{ 'mfa.settings.last_used' | translate }} {{ factor.last_used_at | date: 'short' }}
                      }
                    </div>
                  </div>
                  <button mat-stroked-button color="warn" type="button" [disabled]="busy()" (click)="remove(factor)">
                    {{ 'mfa.settings.remove' | translate }}
                  </button>
                </li>
              }
            </ul>
          }

          <form class="flex flex-col sm:flex-row gap-2 sm:items-start" (submit)="$event.preventDefault(); startEnrollment()">
            <mat-form-field class="flex-auto">
              <mat-label>{{ 'mfa.settings.name_label' | translate }}</mat-label>
              <input
                #nameInput
                matInput
                name="friendly_name"
                maxlength="128"
                [placeholder]="'mfa.settings.name_placeholder' | translate"
                [value]="friendlyName()"
                (input)="friendlyName.set(nameInput.value)" />
            </mat-form-field>
            <button mat-raised-button color="primary" type="submit" class="mt-2" [disabled]="busy()">
              {{ 'mfa.settings.add' | translate }}
            </button>
          </form>
        }

        @if (errorKey(); as key) {
          <p class="m-0 text-red-600 text-sm" role="alert">{{ key | translate }}</p>
        }
      }
    </div>
  `
})
export class MfaTotpSettingsComponent implements OnInit {
  private readonly authClient = inject(AuthClient);
  private readonly stepUp = inject(MfaStepUpService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly enrollment = signal<TotpEnrollment | null>(null);
  readonly friendlyName = signal('');
  readonly code = signal('');
  readonly errorKey = signal<string | null>(null);

  /** Verified authenticator apps (an abandoned enrolment is pruned by the API). */
  readonly factors = computed<Factor[]>(() =>
    (this.authClient.factors() ?? []).filter((factor) => factor.type === 'totp' && factor.status === 'verified')
  );

  readonly groupedSecret = computed(() => this.enrollment()?.totp.secret.match(/.{1,4}/g)?.join(' ') ?? '');

  readonly normalize = normalizeTotpCode;

  async ngOnInit(): Promise<void> {
    await this.reload();
    this.loading.set(false);
  }

  async startEnrollment(): Promise<void> {
    this.busy.set(true);
    this.errorKey.set(null);
    // An account already gated adds an app from an aal2 session only
    // (packages/auth refuses otherwise): challenge first when needed.
    const { data, error } = await this.stepUp.run(() =>
      this.authClient.mfa.enroll({
        factorType: 'totp',
        friendlyName: this.friendlyName().trim() || undefined
      })
    );
    this.busy.set(false);
    this.errorKey.set(mfaErrorKey(error));
    this.code.set('');
    this.enrollment.set(data);
  }

  async confirmEnrollment(): Promise<void> {
    const pending = this.enrollment();
    if (!pending || this.code().length !== 6) {
      return;
    }
    this.busy.set(true);
    this.errorKey.set(null);

    // First code of a new factor: no challenge needed, it completes the
    // enrolment and brings this session to aal2.
    const { error } = await this.authClient.mfa.verify({ factorId: pending.id, code: this.code() });

    this.busy.set(false);
    if (error) {
      this.code.set('');
      this.errorKey.set(mfaErrorKey(error));
      return;
    }
    this.enrollment.set(null);
    this.friendlyName.set('');
    this.code.set('');
    this.notify('mfa.settings.enrolled');
    await this.reload();
  }

  async cancelEnrollment(): Promise<void> {
    const pending = this.enrollment();
    this.enrollment.set(null);
    this.code.set('');
    this.errorKey.set(null);
    // Removing needs aal2; at aal1 the API prunes abandoned factors itself.
    if (pending && this.authClient.aal() === 'aal2') {
      await this.authClient.mfa.unenroll({ factorId: pending.id });
    }
  }

  async remove(factor: Factor): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open(ConfirmDialogComponent, {
          data: { message: this.translate.instant('mfa.settings.confirm_remove') }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }

    this.busy.set(true);
    this.errorKey.set(null);
    const { error } = await this.stepUp.run(() => this.authClient.mfa.unenroll({ factorId: factor.id }));
    this.busy.set(false);

    if (error) {
      this.errorKey.set(mfaErrorKey(error));
      return;
    }
    this.notify('mfa.settings.removed');
    await this.reload();
  }

  private async reload(): Promise<void> {
    const { error } = await this.authClient.mfa.listFactors();
    if (error) {
      this.errorKey.set(mfaErrorKey(error));
    }
  }

  private notify(key: string): void {
    this.snackBar.open(this.translate.instant(key), this.translate.instant('global.close'), { duration: 5000 });
  }
}
