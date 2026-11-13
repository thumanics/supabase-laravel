import { AuthShellComponent } from 'src/app/auth/components/auth-shell/auth-shell.component';
import {
  ChangeDetectionStrategy,
  Component,
  ViewEncapsulation,
  computed,
  inject
} from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { MatButtonModule } from '@angular/material/button';
import { TranslateModule } from '@ngx-translate/core';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthClient } from 'src/app/core/auth-client';
import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';
import { MfaChallengeFormComponent } from '../mfa-challenge-form/mfa-challenge-form.component';

/**
 * Second step of the login for an account with an authenticator app (TOTP
 * factor): the password opened an aal1 session, this page brings it to aal2.
 * The e-mailed code stays available (/otp?method=email).
 */
@Component({
  selector: 'vex-mfa-challenge',
  animations: [fadeInUp400ms],
  changeDetection: ChangeDetectionStrategy.OnPush,
  encapsulation: ViewEncapsulation.None,
  imports: [
    AuthShellComponent,
    MatButtonModule,
    RouterLink,
    TranslateModule,
    MfaChallengeFormComponent
  ],
  styleUrl: '../../auth.component.scss',
  template: `
    <vex-auth-shell descriptionKey="guest_pages.mfa">
      <div class="p-6 flex flex-col gap-4">
        <div class="text-center">
          <h2 class="title m-0">{{ 'mfa.challenge.title' | translate }}</h2>
          <p class="body-2 text-secondary mt-2 mb-0">
            {{ 'mfa.challenge.subtitle' | translate }}
          </p>
          @if (name()) {
            <p class="body-2 mt-1 mb-0">{{ name() }}</p>
          }
        </div>

        <vex-mfa-challenge-form (verified)="openApp()"></vex-mfa-challenge-form>

        <div class="flex flex-col items-center gap-1">
          @if (hasEmailFactor()) {
            <a
              mat-button
              color="primary"
              routerLink="/otp"
              [queryParams]="{ method: 'email' }">
              {{ 'mfa.challenge.use_email' | translate }}
            </a>
          }
          <button mat-button type="button" (click)="logout()">
            {{ 'otp.logout' | translate }}
          </button>
        </div>
      </div>
    </vex-auth-shell>
  `
})
export class MfaChallengeComponent {
  private readonly authClient = inject(AuthClient);
  private readonly authService = inject(AuthService);
  private readonly router = inject(Router);

  readonly name = computed(() => {
    const user = this.authClient.user();
    return [user?.first_name, user?.last_name].filter(Boolean).join(' ');
  });

  /**
   * The e-mailed code is offered only to an account that chose it (OTP
   * setting or e-mail factor, listed by the challenge form): the API refuses
   * it for an account gated by its authenticator alone (a code sent to the
   * mailbox must not replace the app).
   */
  readonly hasEmailFactor = computed(() =>
    (this.authClient.factors() ?? []).some(
      (factor) => factor.type === 'email' && factor.status === 'verified'
    )
  );

  openApp(): void {
    void this.router.navigateByUrl('/index');
  }

  logout(): void {
    const isAdmin = !!this.authClient
      .user()
      ?.roles?.some((role) => role.name === Authority.ADMIN);
    const target = isAdmin ? '/admin/login' : '/login';
    this.authService.logout().subscribe({
      next: () => void this.router.navigate([target]),
      error: () => void this.router.navigate([target])
    });
  }
}
