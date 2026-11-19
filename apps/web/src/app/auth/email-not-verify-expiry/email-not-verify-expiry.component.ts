import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import {
  ChangeDetectionStrategy,
  Component,
  inject,
  signal
} from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { NgClass } from '@angular/common';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatInputModule } from '@angular/material/input';
import { MatFormFieldModule } from '@angular/material/form-field';
import {
  FormControl,
  FormGroup,
  ReactiveFormsModule,
  Validators
} from '@angular/forms';
import { Router } from '@angular/router';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthService } from 'src/app/services/auth-service';
import { CaptchaComponent } from 'src/app/core/captcha/captcha.component';
import { CaptchaGate } from 'src/app/core/captcha/captcha-gate';
import { credentialsFormForgot } from 'src/app/interfaces/Credentials-form-forgot';
import { LoadingSpinnerComponent } from '../components/loading-spinner/loading-spinner.component';
import { TranslateModule, TranslateService } from '@ngx-translate/core';

@Component({
  selector: 'vex-email-not-verify-expiry',
  templateUrl: './email-not-verify-expiry.component.html',
  styleUrls: [
    '../auth.component.scss',
    './email-not-verify-expiry.component.scss'
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  animations: [fadeInUp400ms],
  imports: [AuthShellComponent, CaptchaComponent, 
    MatButtonModule,
    MatIconModule,
    MatSnackBarModule,
    MatInputModule,
    MatFormFieldModule,
    ReactiveFormsModule,
    NgClass,
    MatProgressSpinnerModule,
    LoadingSpinnerComponent,
    TranslateModule
  ]
})
export class EmailNotVerifyExpiryComponent {
  // Component state signals
  readonly isLoading = signal<boolean>(false);
  readonly isSuccess = signal<boolean>(false);
  /** Empty = default translated "link expired" text (email_resend.expired_message). */
  readonly message = signal<string>('');

  // Form
  emailForm = new FormGroup({
    email: new FormControl('', [Validators.required, Validators.email])
  });

  // Services
  private readonly authService = inject(AuthService);
  /** The CAPTCHA of the resend (one token per request). */
  protected readonly captcha = new CaptchaGate();
  private readonly snackbar = inject(MatSnackBar);
  private readonly router = inject(Router);
  private readonly translate = inject(TranslateService);

  get emailControl(): FormControl {
    return this.emailForm.get('email') as FormControl;
  }

  get emailError(): string {
    if (this.emailControl.hasError('required')) {
      return this.translate.instant('email_resend.email_required');
    }
    if (this.emailControl.hasError('email')) {
      return this.translate.instant('email_resend.email_invalid');
    }
    return '';
  }

  resendVerification(): void {
    // Marquer tous les champs comme touchés pour afficher les erreurs
    this.emailForm.markAllAsTouched();

    if (this.emailForm.invalid) {
      return;
    }

    this.isLoading.set(true);

    const form: credentialsFormForgot = {
      email: this.emailControl.value || ''
    };

    this.authService.ResenderVerificationEmail(form, this.captcha.value()).subscribe({
      next: (response) => {
        this.isLoading.set(false);
        this.isSuccess.set(true);
        const sent =
          response.message || this.translate.instant('email_resend.sent');
        this.message.set(sent);
        this.showMessage(sent);

        // Désactiver le formulaire après l'envoi réussi
        this.emailForm.disable();
      },
      error: (error: HttpErrorResponse) => {
        this.isLoading.set(false);
        const errorMessage =
          error.error?.message || this.translate.instant('email_resend.error');
        this.showMessage(errorMessage, true);
      }
    });
  }

  goToLogin(): void {
    this.router.navigate(['/login']);
  }

  refresh(): void {
    window.location.reload();
  }

  private showMessage(message: string, isError: boolean = false): void {
    this.snackbar.open(message, this.translate.instant('email_resend.close'), {
      duration: isError ? 10000 : 5000,
      panelClass: isError ? ['error-snackbar'] : []
    });
  }
}
