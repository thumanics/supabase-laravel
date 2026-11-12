import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  signal,
  inject
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { ActivatedRoute, Router } from '@angular/router';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { TranslateModule } from '@ngx-translate/core';
import { ParamsEmailVerify } from 'src/app/interfaces/Params-email-verify';
import { AuthService } from 'src/app/services/auth-service';
import { EmailNotVerifyExpiryComponent } from '../email-not-verify-expiry/email-not-verify-expiry.component';

/** Outcome shown to the user once the API answered. */
export type EmailVerifyState =
  | 'loading'
  | 'verified'
  | 'already_verified'
  | 'expired'
  | 'invalid'
  | 'error';

/**
 * Landing page of the e-mail verification links.
 *
 * - /email/verify/:id/:hash/:uuid?expires=…&signature=…    (user account)
 *
 * The page calls the API and renders a translated success / error card instead
 * of the raw JSON the API returns.
 */
@Component({
  selector: 'vex-email-verify',
  templateUrl: './email-verify.component.html',
  styleUrls: ['../auth.component.scss'],
  animations: [fadeInUp400ms],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AuthShellComponent, 
    MatIconModule,
    MatButtonModule,
    MatProgressSpinnerModule,
    EmailNotVerifyExpiryComponent,
    TranslateModule
  ]
})
export class EmailVerifyComponent implements OnInit {
  private readonly router = inject(Router);
  private readonly activatedRoute = inject(ActivatedRoute);
  private readonly authService = inject(AuthService);

  readonly state = signal<EmailVerifyState>('loading');
  /** Server message (already localised through Accept-Language). */
  readonly serverMessage = signal<string>('');

  ngOnInit(): void {
    const params = this.getParameterUrl(this.activatedRoute);

    if (!params.id || !params.hash || !params.expires) {
      this.state.set('invalid');
      return;
    }

    this.authService.emailverify(params).subscribe({
      next: (response) => {
        this.serverMessage.set(response.message ?? '');
        const status = (response as { status?: unknown }).status;
        this.state.set(
          status === 'already_verified' ? 'already_verified' : 'verified'
        );
      },
      error: (error: HttpErrorResponse) => {
        this.serverMessage.set(error.error?.message ?? '');
        this.state.set(this.stateFromError(error));
      }
    });
  }

  get isSuccess(): boolean {
    return this.state() === 'verified' || this.state() === 'already_verified';
  }

  /** Successful verifications use the account-specific explanation. */
  get textKey(): string {
    const state = this.state();
    const accountVariant = state === 'verified' || state === 'already_verified';
    return `email_verify.${state}.${accountVariant ? 'text_account' : 'text'}`;
  }

  /** User-account links that expired keep the historical "resend" form. */
  get showUserResendForm(): boolean {
    return this.state() === 'expired' || this.state() === 'invalid';
  }

  goToLogin(): void {
    this.router.navigate(['/login']);
  }

  goHome(): void {
    this.router.navigate(['/']);
  }

  private stateFromError(error: HttpErrorResponse): EmailVerifyState {
    const status = error.error?.status;
    if (status === 'expired' || error.status === 410) {
      return 'expired';
    }
    if (status === 'invalid' || error.status === 403) {
      return 'invalid';
    }
    // Legacy user-account route answers 400 + "link expired" on a bad signature.
    if (error.status === 400 && error.error?.valide) {
      return 'expired';
    }
    return 'error';
  }

  private getParameterUrl(activatedRoute: ActivatedRoute): ParamsEmailVerify {
    const paramMap = activatedRoute.snapshot.paramMap;
    const queryParamMap = activatedRoute.snapshot.queryParamMap;
    return {
      id: paramMap.get('id') || '',
      hash: paramMap.get('hash') || '',
      uuid: paramMap.get('uuid') || '',
      expires: queryParamMap.get('expires') || '',
      signature: queryParamMap.get('signature') || ''
    };
  }
}
