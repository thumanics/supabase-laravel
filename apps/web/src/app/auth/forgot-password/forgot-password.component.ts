import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import {
  ChangeDetectionStrategy,
  ChangeDetectorRef,
  Component,
  OnInit,
  inject,
  viewChild
} from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';

import { MatSnackBar } from '@angular/material/snack-bar';
import { MatButtonModule } from '@angular/material/button';
import { MatInputModule } from '@angular/material/input';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMatCheckboxModule } from '@ngx-formly/material/checkbox';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { FormlyMatToggleModule } from '@ngx-formly/material/toggle';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthService } from 'src/app/services/auth-service';
import { CaptchaComponent } from 'src/app/core/captcha/captcha.component';
import { CaptchaGate } from 'src/app/core/captcha/captcha-gate';
import { credentialsFormForgot } from 'src/app/interfaces/Credentials-form-forgot';
import { forgotFormFomlyfields } from 'src/app/interfaces/User';
import { EmailNotVerifiedComponent } from '../email-not-verified/email-not-verified.component';
import { LoadingSpinnerComponent } from '../components/loading-spinner/loading-spinner.component';
import { SharedModule } from 'src/app/shared/shared.module';

@Component({
  selector: 'vex-forgot-password',
  templateUrl: './forgot-password.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  styleUrls: ['../auth.component.scss'],
  animations: [fadeInUp400ms],
  imports: [AuthShellComponent, 
    ReactiveFormsModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatButtonModule,
    MatProgressBarModule,
    EmailNotVerifiedComponent,
    MatProgressSpinnerModule,
    FormlyModule,
    FormlyMatInputModule,
    FormlyMatCheckboxModule,
    FormlyMatToggleModule,
    LoadingSpinnerComponent,
    SharedModule,
    CaptchaComponent
  ]
})
export class ForgotPasswordComponent implements OnInit {
  private readonly authService = inject(AuthService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly captchaView = viewChild(CaptchaComponent);
  /** The CAPTCHA of the form (one token per request). */
  protected readonly captcha = new CaptchaGate();

  forgotFormGroup = new FormGroup({});
  forgotModel: credentialsFormForgot = {
    email: ''
  };
  forgotfields: FormlyFieldConfig[] = forgotFormFomlyfields;

  sucess = false;
  LoadingForm = false;
  isSuccess = false;
  mailmessage: string | undefined = '';
  formMessage = false;
  isLoading = false;

  ngOnInit(): void {}

  getEmail(): string {
    return this.forgotModel.email || '';
  }

  send(): void {
    this.isLoading = true;
    this.mailmessage = '';

    this.authService.forgotPassword(this.forgotModel, this.captcha.value()).subscribe({
      next: (response) => {
        this.isLoading = false;
        this.showMessage(response.message);
        this.formMessage = true;
        this.sucess = true;
        this.cd.detectChanges();
      },
      error: (error: HttpErrorResponse) => {
        this.isLoading = false;
        this.mailmessage = error.error.message;
        this.captchaView()?.reset();
        this.showMessage(error.error.message);

        if (error.error.email_verified !== undefined) {
          this.LoadingForm = true;
        }

        this.cd.detectChanges();
      }
    });
  }

  refresh(): void {
    this.sucess = false;
    this.LoadingForm = false;
    this.isSuccess = false;
    window.location.reload();
  }

  private showMessage(message: string | undefined): void {
    if (message) {
      this.snackbar.open(message, 'Fermer', { duration: 10000 });
    }
  }
}
