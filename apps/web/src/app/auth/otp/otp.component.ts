import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import {
  ChangeDetectionStrategy,
  ChangeDetectorRef,
  Component,
  OnDestroy,
  OnInit,
  ViewEncapsulation,
  inject,
  viewChild
} from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { CommonModule } from '@angular/common';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import {
  NgxOtpInputComponent,
  NgxOtpInputComponentOptions
} from 'ngx-otp-input';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthService } from 'src/app/services/auth-service';
import { credentialsFormOtp } from 'src/app/interfaces/Credentials-form-otp';
import { ResponseGlobalServer } from 'src/app/interfaces/Response-globalServer';
import { SharedModule } from 'src/app/shared/shared.module';
import { LoadingSpinnerComponent } from '../components/loading-spinner/loading-spinner.component';
import { Authority } from 'src/static-data/authority.constants';
import { AuthClient } from 'src/app/core/auth-client';

@Component({
  selector: 'vex-otp',
  animations: [fadeInUp400ms],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AuthShellComponent, 
    ReactiveFormsModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatButtonModule,
    CommonModule,
    NgxOtpInputComponent,
    SharedModule,
    LoadingSpinnerComponent,
    RouterLink
  ],
  templateUrl: './otp.component.html',
  styleUrl: '../auth.component.scss',
  encapsulation: ViewEncapsulation.None
})
export class OtpComponent implements OnInit, OnDestroy {
  private readonly router = inject(Router);
  private readonly fb = inject(FormBuilder);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly snackbar = inject(MatSnackBar);
  private readonly authService = inject(AuthService);
  private readonly route = inject(ActivatedRoute);
  private readonly authClient = inject(AuthClient);

  private static readonly DEFAULT_TIME_LEFT = 300; // 5 minutes
  private static readonly RESEND_LOCK_TIME = 840; // 14 minutes
  private static readonly ATTEMPTS_LOCK_TIME = 120; // 2 minutes
  private static readonly TIME_LEFT_KEY = 'timeLeft';

  readonly otpInput = viewChild<NgxOtpInputComponent>('otpInput');

  formOTP = this.fb.group({
    codeOtp: ['']
  });

  /**
   * Number of digits of the e-mailed code. Must match the API setting
   * otpz.otp.length (backend config/otpz.php, OTP_LENGTH, default 5); the
   * on-screen instruction is derived from this value.
   */
  static readonly OTP_LENGTH = 5;

  readonly otpOptions: NgxOtpInputComponentOptions = {
    otpLength: OtpComponent.OTP_LENGTH,
    inputMode: 'numeric'
  };

  opt_id = '';
  timeLeft = OtpComponent.DEFAULT_TIME_LEFT;
  isInputDisabled = false;
  isloading = false;
  failedAttempts = 0;
  res = false;
  Errormessage: string | undefined = '';
  isOtpComplete = false;
  response: ResponseGlobalServer | null = null;
  /** The account has an authenticator app: offer it instead of the e-mail. */
  hasAuthenticatorApp = false;

  private otpString = '';
  private interval: any;

  async ngOnInit(): Promise<void> {
    // An account with an authenticator app (TOTP factor) is asked for its
    // code first (/mfa); the e-mail stays available with ?method=email when
    // the account chose it too (OTP setting or e-mail factor). An account
    // gated by its app alone never gets an e-mailed code: the API refuses
    // it (403 email_otp_enabled: false). The check runs before any code is
    // e-mailed.
    this.isloading = true;
    const { data } = await this.authClient.mfa.listFactors();
    this.hasAuthenticatorApp = (data?.totp.length ?? 0) > 0;
    const hasEmailFactor = (data?.email.length ?? 0) > 0;
    this.isloading = false;
    if (
      this.hasAuthenticatorApp &&
      (!hasEmailFactor ||
        this.route.snapshot.queryParamMap.get('method') !== 'email')
    ) {
      void this.router.navigate(['/mfa'], { replaceUrl: true });
      return;
    }
    this.cd.markForCheck();

    this.loadSavedTimeLeft();
    this.getUserResponse();
    if (this.opt_id) {
      this.startTimer();
    } else {
      // No code to type for this session (OTP enabled while it was open,
      // last code expired or used up...): ask for one straight away.
      this.timeLeft = 0;
      setTimeout(() => this.ResendOTP());
    }
  }

  ngOnDestroy(): void {
    this.clearTimer();
    localStorage.removeItem(OtpComponent.TIME_LEFT_KEY);
  }

  get minutes(): number {
    return Math.floor(this.timeLeft / 60);
  }

  get seconds(): string {
    return (this.timeLeft % 60).toString().padStart(2, '0');
  }

  onOtpChange(otp: string[]): void {
    this.otpString = otp.join('');
    this.isOtpComplete =
      otp.length === this.otpOptions.otpLength &&
      otp.every((digit) => digit !== '');
  }

  resendOtp(event: Event): void {
    event.preventDefault();
    this.clearTimer();
    this.ResendOTP();
  }

  private loadSavedTimeLeft(): void {
    const savedTimeLeft = localStorage.getItem(OtpComponent.TIME_LEFT_KEY);
    this.timeLeft = savedTimeLeft
      ? parseInt(savedTimeLeft, 10)
      : OtpComponent.DEFAULT_TIME_LEFT;
  }

  private startTimer(): void {
    this.isInputDisabled = false;
    this.interval = setInterval(() => {
      if (this.timeLeft > 0) {
        this.timeLeft--;
        localStorage.setItem(
          OtpComponent.TIME_LEFT_KEY,
          this.timeLeft.toString()
        );
        this.cd.detectChanges();
      } else {
        this.handleTimerExpired();
      }
    }, 1000);
  }

  private handleTimerExpired(): void {
    this.isInputDisabled = true;
    this.clearTimer();
    localStorage.removeItem(OtpComponent.TIME_LEFT_KEY);
  }

  private clearTimer(): void {
    if (this.interval) {
      clearInterval(this.interval);
    }
  }

  private resetLock(): void {
    this.clearTimer();
    this.timeLeft = 0;
    localStorage.removeItem(OtpComponent.TIME_LEFT_KEY);
    this.isInputDisabled = true;
    this.failedAttempts = 0;
    this.cd.detectChanges();
  }

  private getUserResponse(): void {
    this.response = this.authService.response;
    if (this.response?.otp_id) {
      this.opt_id = this.response.otp_id;
    }
  }

  private resetForm(): void {
    // Not rendered yet while the first code is being requested (spinner).
    this.otpInput()?.reset();
  }

  /**
   * Leave the OTP page: logging out is allowed while the code is pending
   * (wrong account, no access to the mailbox...).
   */
  logout(): void {
    const isAdmin = !!this.response?.user?.roles?.some(
      (role) => role.name === Authority.ADMIN
    );
    this.clearTimer();
    localStorage.removeItem(OtpComponent.TIME_LEFT_KEY);
    this.authService.logout().subscribe({
      next: (response) => {
        this.showMessage(response.message);
        this.authService.response = null;
        this.router.navigate([isAdmin ? '/admin/login' : '/login']);
      },
      error: () => {
        this.router.navigate([isAdmin ? '/admin/login' : '/login']);
      }
    });
  }

  ResendOTP(): void {
    this.isloading = true;
    this.Errormessage = '';
    this.isInputDisabled = false;
    this.isOtpComplete = false;
    this.resetForm();
    this.cd.detectChanges();

    const form: credentialsFormOtp = {
      otp_id: this.opt_id
    };

    this.authService.ResenderOtp(form).subscribe({
      next: (response) => {
        this.isloading = false;

        if (response.otp_id) {
          this.opt_id = response.otp_id;
        }

        this.timeLeft = OtpComponent.DEFAULT_TIME_LEFT;
        this.isInputDisabled = false;
        this.startTimer();
        this.showMessage(response.message);
        this.cd.detectChanges();
      },
      error: (error: HttpErrorResponse) => {
        this.isloading = false;
        this.showMessage(error.error.message);
        this.Errormessage = error.error.message;

        if (error.error.throttle_error) {
          this.lockInputs(OtpComponent.RESEND_LOCK_TIME);
        }

        this.cd.detectChanges();
      }
    });
  }

  sendOTP(): void {
    this.isloading = true;

    const form: credentialsFormOtp = {
      code: this.otpString,
      otp_id: this.opt_id
    };

    this.authService.verificationOtp(form).subscribe({
      next: (response) => {
        this.cd.detectChanges();
        this.timeLeft = 0;
        this.isInputDisabled = true;
        // The session is now open: the guards must ask /authenticate again
        // instead of reusing the "code pending" answer.
        this.authService.resetAuthenticateCache();
        this.router.navigate(['/index']);
        this.showMessage(response.message);
      },
      error: (error: HttpErrorResponse) => {
        this.isloading = false;
        this.Errormessage = error.error.message;

        if (error.error.attempts_exceeded) {
          this.lockInputs(OtpComponent.ATTEMPTS_LOCK_TIME);
        }

        this.showMessage(error.error.message);
      }
    });
  }

  private lockInputs(lockTime: number): void {
    this.clearTimer();
    this.res = true;
    this.isInputDisabled = true;
    this.timeLeft = lockTime;

    this.interval = setInterval(() => {
      this.timeLeft--;
      if (this.timeLeft <= 0) {
        this.resetLock();
        this.res = false;
        this.cd.detectChanges();
      }
    }, 1000);
  }

  private showMessage(message: string | undefined): void {
    if (message) {
      this.snackbar.open(message, 'Fermer', { duration: 10000 });
    }
  }
}
