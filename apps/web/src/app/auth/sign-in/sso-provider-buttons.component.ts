import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, InjectionToken, OnInit, inject, output, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient, SsoLoginProvider } from 'src/app/core/auth-client';
import { isMethodDisabled, signInErrorKey } from './sign-in-errors';
import { isWebUrl } from './sso-sign-in.component';

/** Sends the browser to the identity provider (a token so that a test can watch it leave). */
export const SSO_NAVIGATE = new InjectionToken<(url: string) => void>('SSO_NAVIGATE', {
  providedIn: 'root',
  factory: () => {
    const view = inject(DOCUMENT).defaultView;
    return (url: string) => view?.location.assign(url);
  }
});

/**
 * The "Sign in with …" buttons of the login page: one per identity provider
 * an administrator chose to show (GET /auth/v1/sso/providers). A click
 * starts the single sign-on by the id of the provider and sends the browser
 * to it; it comes back on `/auth/sso` (SsoCallbackComponent). Nothing is
 * rendered when no provider is shown or the list cannot be read.
 */
@Component({
  selector: 'vex-sso-provider-buttons',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, TranslateModule],
  template: `
    @if (providers().length > 0) {
      <div class="flex flex-col gap-2 mt-3" data-testid="sso-providers">
        @for (provider of providers(); track provider.id) {
          <button
            mat-stroked-button
            type="button"
            class="w-full"
            [attr.data-testid]="'sign-in-with-' + provider.id"
            [disabled]="busy() !== null"
            (click)="signIn(provider)">
            <mat-icon svgIcon="mat:login"></mat-icon>
            {{ (busy() === provider.id ? 'sign_in.sso.redirecting' : 'sign_in.sso.with') | translate: { name: provider.name } }}
          </button>
        }
        @if (errorKey(); as key) {
          <p class="text-red-600 text-sm m-0" role="alert" data-testid="sso-providers-error">{{ key | translate }}</p>
        }
      </div>
    }
  `
})
export class SsoProviderButtonsComponent implements OnInit {
  private readonly auth = inject(AuthClient);
  private readonly navigate = inject(SSO_NAVIGATE);

  /** The server has the single sign-on turned off: the login page stops offering it. */
  readonly unavailable = output<void>();

  readonly providers = signal<SsoLoginProvider[]>([]);
  /** Id of the provider the browser is leaving for. */
  readonly busy = signal<string | null>(null);
  readonly errorKey = signal<string | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    const { data } = await this.auth.listSsoProviders();
    this.providers.set(data ?? []);
  }

  async signIn(provider: SsoLoginProvider): Promise<void> {
    if (this.busy() !== null) {
      return;
    }
    this.busy.set(provider.id);
    this.errorKey.set(null);
    const { data, error } = await this.auth.signInWithSSO({ providerId: provider.id });
    const url = data?.url;

    if (error || !isWebUrl(url)) {
      this.busy.set(null);
      this.errorKey.set(error ? signInErrorKey(error) : 'sign_in.errors.generic');
      if (isMethodDisabled(error)) {
        this.unavailable.emit();
      }
      return;
    }
    // Stays busy: the browser is leaving for the identity provider.
    this.navigate(url);
  }
}
