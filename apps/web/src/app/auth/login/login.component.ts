import {
  ChangeDetectionStrategy,
  Component,
  inject,
  OnInit,
  signal
} from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { Router, ActivatedRoute } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { AsyncPipe } from '@angular/common';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatIconModule } from '@angular/material/icon';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatButtonModule } from '@angular/material/button';
import { MatInputModule } from '@angular/material/input';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { FormlyModule, FormlyFieldConfig } from '@ngx-formly/core';
import { FormlyMatToggleModule } from '@ngx-formly/material/toggle';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { FormlyMatCheckboxModule } from '@ngx-formly/material/checkbox';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthService } from 'src/app/services/auth-service';
import { PendingSignOutService } from 'src/app/core/offline/pending-signout.service';
import { AdminAuthService } from 'src/app/services/admin-auth.service';
import { SettingsService } from 'src/app/services/settings.service';
import { PasskeyService } from '../sign-in/passkey.service';
import { PostLoginRedirect } from '../sign-in/post-login-redirect.service';
import { isMethodDisabled, signInErrorKey } from '../sign-in/sign-in-errors';
import { SmsSignInComponent } from '../sign-in/sms-sign-in.component';
import { SsoSignInComponent } from '../sign-in/sso-sign-in.component';
import { CaptchaComponent } from 'src/app/core/captcha/captcha.component';
import { CaptchaGate } from 'src/app/core/captcha/captcha-gate';
import { credentialsFormLogin } from 'src/app/interfaces/Credentials-form-login';
import { loginFormFormlyFields } from 'src/app/interfaces/User';
import { Setting } from 'src/app/interfaces/setting';
import { EmailNotVerifiedComponent } from '../email-not-verified/email-not-verified.component';
import { LoadingSpinnerComponent } from '../components/loading-spinner/loading-spinner.component';
import { SharedModule } from 'src/app/shared/shared.module';
import { switchMap } from 'rxjs';

type AlternativeMethod = 'passkey' | 'sms' | 'sso';
type SignInMethod = 'password' | 'sms' | 'sso';

@Component({
  selector: 'vex-login',
  templateUrl: './login.component.html',
  styleUrls: ['../auth.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
  animations: [fadeInUp400ms],
  imports: [
    ReactiveFormsModule,
    MatFormFieldModule,
    MatInputModule,
    MatButtonModule,
    MatTooltipModule,
    MatIconModule,
    MatCheckboxModule,
    MatSnackBarModule,
    MatProgressBarModule,
    MatProgressSpinnerModule,
    FormlyModule,
    FormlyMatInputModule,
    FormlyMatCheckboxModule,
    FormlyMatToggleModule,
    EmailNotVerifiedComponent,
    LoadingSpinnerComponent,
    AsyncPipe,
    SharedModule,
    SmsSignInComponent,
    SsoSignInComponent,
    CaptchaComponent
  ]
})
export class LoginComponent implements OnInit {
  // Services injectés
  private readonly router = inject(Router);
  private readonly snackbar = inject(MatSnackBar);
  private readonly settingsService = inject(SettingsService);
  public readonly authService = inject(AuthService);
  /** The notice "signed out on this device, the server will be told" while one is owed. */
  protected readonly pendingSignOut = inject(PendingSignOutService);
  private readonly adminAuthService = inject(AdminAuthService);
  private readonly postLogin = inject(PostLoginRedirect);
  private readonly passkeys = inject(PasskeyService);
  /** The CAPTCHA of the password form (the token is spent by one request, then a new one is solved). */
  protected readonly captcha = new CaptchaGate();

  // Signals pour l'état du composant
  readonly inputType = signal<string>('password');
  readonly visible = signal<boolean>(false);
  readonly isLoading = signal<boolean>(false);
  readonly isSuccess = signal<boolean>(false);
  readonly errorMessage = signal<string[]>([]);
  readonly sucess = signal<boolean>(false);
  readonly LoadingForm = signal<boolean>(false);
  readonly mailmessage = signal<string | undefined>('');

  /**
   * What the right-hand column shows: the password form, or one of the
   * other sign-in methods of packages/auth (a code by text message, single
   * sign-on). A passkey needs no form: its button opens the browser prompt.
   */
  readonly method = signal<SignInMethod>('password');
  /**
   * Methods the server answered `disabled` for. The API publishes no flag
   * saying which ones are on, so each is offered until it says so.
   */
  readonly disabledMethods = signal<readonly AlternativeMethod[]>([]);
  /** The browser can use passkeys (WebAuthn API present, secure context). */
  readonly passkeySupported = this.passkeys.supported();
  readonly passkeyBusy = signal(false);
  /** Translation key of the last failure of an alternative method. */
  readonly methodError = signal<string | null>(null);

  settings: Setting | null = null;
  isAdminLogin: boolean = false;

  // Formulaire
  loginFormGroup = new FormGroup({});
  loginModel: credentialsFormLogin = {
    email: '',
    password: '',
    remember_me: false
  };

  loginfields: FormlyFieldConfig[] = [];

  ngOnInit(): void {
    this.getSettingInfo();
    this.getAdminAuthority();
  }

  getAdminAuthority(): void {
    // Vérifier si c'est un login admin via les données de la route
    this.isAdminLogin = this.router.url.includes('/admin/login');

    this.loginfields = loginFormFormlyFields().map((field) => {
      if (this.isAdminLogin && field.fieldGroupClassName) {
        const newField = { ...field };
        if (newField.fieldGroup) {
          newField.fieldGroup = newField.fieldGroup.filter(
            (innerField) => innerField.key !== 'forgotpasswordurl'
          );
        }
        return newField;
      }
      return field;
    });
  }

  getEmail(): string {
    return this.loginModel.email;
  }

  private getSettingInfo(): void {
    this.settings = this.settingsService.setting;
  }

  send(): void {
    this.isLoading.set(true);

    // Si c'est un login admin, utiliser le service admin
    if (this.isAdminLogin) {
      this.sendLoginWithAdmin();
      return;
    }

    // Sinon, utiliser le service d'authentification normal
    this.authService.login(this.loginModel, this.captcha.value()).subscribe({
      next: (response) => {
        this.showMessage(response.message);

        if (response.otp_required) {
          this.isLoading.set(false);
          this.router.navigate(['otp']);
          return;
        }

        // Le SettingsResolver de /index rechargera les settings — pas de double appel ici.
        // On garde isLoading = true pendant la navigation (guards + resolvers) pour que
        // le spinner reste affiché jusqu'à l'apparition du layout.
        this.redirectAfterLogin();
      },
      error: (error: HttpErrorResponse) => {
        this.isLoading.set(false);
        this.showMessage(error.error.message);
        this.mailmessage.set(error.error.message);
        console.error('Erreur de connexion:', error.error);

        if (error.error.email_verified !== undefined) {
          this.LoadingForm.set(true);
          this.sucess.set(true);
        }
      }
    });
  }

  redirectAfterLogin(): void {
    // URL sauvegardée (session expirée) ou page d'accueil par défaut. L'URL
    // n'est suivie que si le rôle du compte connecté y a accès (menus) :
    // PostLoginRedirect, partagé avec la page de retour du SSO.
    void this.postLogin.go().then((navigated) => {
      // Reset uniquement si la navigation a été rejetée (guard return false, etc.)
      // pour ne pas laisser l'utilisateur bloqué sur un spinner.
      if (!navigated) {
        this.isLoading.set(false);
      }
    });
  }

  /** The alternative methods still on offer (never on the administrators' login page). */
  offers(method: AlternativeMethod): boolean {
    if (this.isAdminLogin || this.disabledMethods().includes(method)) {
      return false;
    }
    // What the administrator switched on; an API that does not say is trusted
    // to answer `disabled` when the method is tried.
    if (this.settingsService.setting?.sign_in_methods?.[method] === false) {
      return false;
    }
    return method !== 'passkey' || this.passkeySupported;
  }

  get offersAny(): boolean {
    return this.offers('passkey') || this.offers('sms') || this.offers('sso');
  }

  choose(method: SignInMethod): void {
    this.methodError.set(null);
    this.method.set(method);
  }

  /** The browser prompt of the passkeys; a prompt the person closes says nothing. */
  async signInWithPasskey(): Promise<void> {
    if (this.passkeyBusy()) {
      return;
    }
    this.passkeyBusy.set(true);
    this.methodError.set(null);
    const { error } = await this.passkeys.signIn();
    this.passkeyBusy.set(false);

    if (error) {
      this.methodError.set(signInErrorKey(error));
      if (isMethodDisabled(error)) {
        this.markDisabled('passkey');
      }
      return;
    }
    this.onSignedIn();
  }

  /** A session opened by a passkey or a text message: same continuation as the password. */
  onSignedIn(): void {
    this.isLoading.set(true);
    this.redirectAfterLogin();
  }

  /** The server has the method turned off: back to the password form, without its button. */
  markDisabled(method: AlternativeMethod): void {
    this.disabledMethods.update((list) =>
      list.includes(method) ? list : [...list, method]
    );
    this.method.set('password');
    this.methodError.set('sign_in.errors.disabled');
  }

  private sendLoginWithAdmin(): void {
    const captchaToken = this.captcha.value();
    // Récupérer le token CSRF puis effectuer la connexion admin
    this.adminAuthService
      .getCsrfToken()
      .pipe(
        // An owed sign-out is replayed first (see AuthService.beforeSignIn).
        switchMap(() => this.authService.beforeSignIn()),
        switchMap(() => this.adminAuthService.login(this.loginModel, captchaToken))
      )
      .subscribe({
        next: (response) => {
          this.snackbar.open(response.message!, 'Fermer', { duration: 3000 });
          // Administrator with OTP enabled: the API refuses everything (even the
          // menus read by redirectAfterLogin) until the e-mailed code is typed.
          this.authService.resetAuthenticateCache();
          if (response.otp_required) {
            this.router.navigate(['/otp']);
            return;
          }
          this.redirectAfterLogin();
        },
        error: (error: HttpErrorResponse) => {
          this.isLoading.set(false);
          this.snackbar.open(
            error.error.message || 'Erreur de connexion',
            'Fermer',
            { duration: 5000 }
          );
        }
      });
  }

  Refrech(): void {
    this.isLoading.set(false);
    this.sucess.set(false);
    this.LoadingForm.set(false);
    this.loginModel = {
      email: '',
      password: '',
      remember_me: false
    };

    this.router.navigate(['/login']);
  }

  Resend(): void {
    this.isLoading.set(true);
    this.LoadingForm.set(false);

    this.authService.ResenderVerificationEmail(this.loginModel).subscribe({
      next: (response) => {
        this.showMessage(response.message);
        this.mailmessage.set(response.message);
      },
      error: (error: HttpErrorResponse) => {
        this.showMessage(error.error.message);
        console.error("Erreur de renvoi d'email:", error.error);
      }
    });
  }

  toggleVisibility(): void {
    const currentVisible = this.visible();
    this.visible.set(!currentVisible);
    this.inputType.set(currentVisible ? 'password' : 'text');
  }

  private showMessage(params: string | undefined): void {
    if (params) {
      this.snackbar.open(params, 'Fermer', { duration: 10000 });
    }
  }
}
