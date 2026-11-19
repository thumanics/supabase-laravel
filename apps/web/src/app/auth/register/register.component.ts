import {
  Component,
  inject,
  ChangeDetectionStrategy,
  viewChild
} from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';
import { AsyncPipe } from '@angular/common';
import { BreakpointObserver } from '@angular/cdk/layout';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatIconModule } from '@angular/material/icon';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatButtonModule } from '@angular/material/button';
import { MatStepper, MatStepperModule } from '@angular/material/stepper';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMatFormFieldModule } from '@ngx-formly/material/form-field';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { FormlyMatCheckboxModule } from '@ngx-formly/material/checkbox';
import { TranslateService } from '@ngx-translate/core';
import { map, Observable, shareReplay } from 'rxjs';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger80ms } from '@vex/animations/stagger.animation';
import { scaleIn400ms } from '@vex/animations/scale-in.animation';
import { fadeInRight400ms } from '@vex/animations/fade-in-right.animation';
import { AuthService } from 'src/app/services/auth-service';
import { CaptchaComponent } from 'src/app/core/captcha/captcha.component';
import { CaptchaGate } from 'src/app/core/captcha/captcha-gate';
import {
  accountFormlyFields,
  AccountModel,
  confirmFormForlyFields,
  ConfirmModel,
  passwordFormlyFields,
  PasswordModel,
  User
} from 'src/app/interfaces/User';
import { SharedModule } from 'src/app/shared/shared.module';

@Component({
  selector: 'vex-register',
  templateUrl: './register.component.html',
  styleUrls: ['../auth.component.scss'],
  animations: [stagger80ms, fadeInUp400ms, scaleIn400ms, fadeInRight400ms],
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [
    ReactiveFormsModule,
    FormlyMatFormFieldModule,
    FormlyMatInputModule,
    MatButtonModule,
    MatTooltipModule,
    MatIconModule,
    FormlyMatCheckboxModule,
    MatStepperModule,
    MatProgressSpinnerModule,
    FormlyModule,
    AsyncPipe,
    SharedModule,
    CaptchaComponent
  ]
})
export class RegisterComponent {
  private readonly snackbar = inject(MatSnackBar);
  readonly authService = inject(AuthService);
  private readonly breakpointObserver = inject(BreakpointObserver);
  private readonly translateService = inject(TranslateService);

  accountFormGroup = new FormGroup({});
  accountModel: AccountModel = {
    first_name: '',
    last_name: '',
    email: ''
  };
  accountfields: FormlyFieldConfig[] = accountFormlyFields;

  PasswordFormGroup = new FormGroup({});
  passwordModel: PasswordModel = {
    password: '',
    password_confirmation: ''
  };
  passwordFields: FormlyFieldConfig[] = passwordFormlyFields;

  confirmFormGroup = new FormGroup({});
  confirmModel: ConfirmModel = {
    confirmed: false
  };
  confirmFormFields: FormlyFieldConfig[] = confirmFormForlyFields;

  user: User | null = null;
  isLoading = false;
  /** Messages d'erreur renvoyés par l'API lors de la soumission finale. */
  errorMessages: string[] = [];
  sucess = false;
  mailmessage: string | undefined = '';
  isSmallScreen$: Observable<boolean>;

  readonly stepper = viewChild<MatStepper>('stepper');
  private readonly captchaView = viewChild(CaptchaComponent);
  /** The CAPTCHA of the sign-up (one token per request). */
  protected readonly captcha = new CaptchaGate();

  constructor() {
    this.isSmallScreen$ = this.breakpointObserver
      .observe(['(max-width: 767.98px)'])
      .pipe(
        map((result) => result.matches),
        shareReplay()
      );
  }

  submit(): void {
    this.user = {
      first_name: this.accountModel.first_name,
      last_name: this.accountModel.last_name,
      email: this.accountModel.email,
      confirmed: this.confirmModel.confirmed,
      password: this.passwordModel.password,
      password_confirmation: this.passwordModel.password_confirmation
    };

    this.isLoading = true;
    this.errorMessages = [];
    this.authService.register(this.user, this.captcha.value()).subscribe({
      next: (response) => {
        this.isLoading = false;
        this.sucess = true;
        this.showMessage(response.message);
        this.mailmessage = response.mailmessage;
      },
      error: (error: HttpErrorResponse) => {
        this.isLoading = false;
        this.processError(error);
        this.captchaView()?.reset();
      }
    });
  }

  /**
   * Affiche TOUTES les erreurs serveur : liste en tête de formulaire, erreur
   * posée sur le champ concerné, et retour à la première étape fautive (le
   * stepper n'est plus détruit pendant l'envoi, les saisies sont conservées).
   */
  private processError(response: HttpErrorResponse): void {
    this.errorMessages = [];
    const errors: Record<string, string[] | string> | undefined =
      response.error?.errors;

    if (!errors || typeof errors !== 'object') {
      this.errorMessages = [
        response.error?.message ||
          this.translateService.instant('register.errors.generic')
      ];
      return;
    }

    const stepGroups = [
      this.accountFormGroup,
      this.PasswordFormGroup,
      this.confirmFormGroup
    ];
    let firstStep = Number.POSITIVE_INFINITY;

    Object.entries(errors).forEach(([apiField, raw]) => {
      const messages = Array.isArray(raw) ? raw : [raw];
      messages
        .filter(Boolean)
        .forEach((msg) => this.errorMessages.push(String(msg)));

      const field = apiField.split('.')[0];
      const step = stepGroups.findIndex((group) => !!group.get(field));
      if (step === -1) {
        return;
      }
      firstStep = Math.min(firstStep, step);
      const control = stepGroups[step].get(field);
      if (control && messages.length) {
        control.setErrors({ backend: String(messages[0]) });
        control.markAsTouched();
      }
    });

    const stepper = this.stepper();
    if (Number.isFinite(firstStep) && stepper) {
      stepper.selectedIndex = firstStep;
    }
  }

  private showMessage(message: string | undefined): void {
    if (message) {
      this.snackbar.open(message, 'Fermer', { duration: 10000 });
    }
  }
}
