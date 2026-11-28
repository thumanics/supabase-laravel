import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { ActivatedRoute } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AUTHORIZATION_PARAMS, AuthorizationParams, ConsentContext, OAuthService } from '../oauth.service';

/** The hosts of the machine itself: the only ones a client may be sent back to over plain http. */
const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

/**
 * Where the client may be sent back: an https address, or an http one on the
 * machine itself (a native or command-line client listening on a loopback
 * port, RFC 8252). Anything else is refused, plain http to another host
 * included: the authorization code would travel in clear. The API sends the
 * redirect_uri the client registered, never anything else; this is the last
 * check before the browser leaves.
 */
export function isSafeRedirect(url: string): boolean {
  try {
    const { protocol, hostname } = new URL(url);
    if (protocol === 'https:') {
      return true;
    }
    return protocol === 'http:' && LOOPBACK_HOSTS.includes(hostname.toLowerCase());
  } catch {
    return false;
  }
}

/**
 * `/oauth/consent`: the consent screen of the OAuth server. GET /oauth/authorize
 * validates the request and lands here (the sign-in guard runs first); the
 * screen shows the application, where the user will be sent back and the
 * scopes that can be granted, then posts the decision (session + CSRF) and
 * follows the redirection the API returns. The API validates the request
 * again at the decision: this page is never trusted.
 */
@Component({
  selector: 'vex-oauth-consent',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatProgressBarModule, TranslateModule],
  template: `
    <main class="flex justify-center p-4" data-testid="consent">
      <section class="w-full max-w-lg border rounded p-6 flex flex-col gap-4">
        @if (loading()) {
          <mat-progress-bar mode="indeterminate" [attr.aria-label]="'oauth.consent.loading' | translate" />
        } @else if (context(); as ctx) {
          <h1 class="m-0 text-xl" data-testid="consent-title">{{ 'oauth.consent.title' | translate: { name: ctx.client.name } }}</h1>

          @if (ctx.client.dynamic) {
            <p class="m-0 sp-alert" role="note" data-testid="consent-unverified">{{ 'oauth.consent.unverified' | translate }}</p>
          }

          <p class="m-0" data-testid="consent-host">{{ 'oauth.consent.redirect' | translate }} <strong>{{ ctx.redirect_host }}</strong></p>

          <div>
            <p class="m-0 mb-2">{{ 'oauth.consent.scopes' | translate }}</p>
            <ul class="m-0 pl-5" data-testid="consent-scopes">
              @for (scope of ctx.scopes; track scope) {
                <li>
                  <span class="sp-mono">{{ scope }}</span>
                  <span class="sp-muted sp-small"> · {{ 'access_tokens.scopes.' + scopeKey(scope) | translate }}</span>
                </li>
              }
            </ul>
          </div>

          <p class="m-0 text-secondary text-sm">{{ 'oauth.consent.notice' | translate }}</p>

          <div class="flex justify-end gap-2">
            <button mat-button type="button" data-testid="consent-deny" [disabled]="busy()" (click)="decide('deny')">{{ 'oauth.consent.deny' | translate }}</button>
            <button mat-flat-button color="primary" type="button" data-testid="consent-allow" [disabled]="busy()" (click)="decide('allow')">
              {{ 'oauth.consent.allow' | translate }}
            </button>
          </div>
        }

        @if (error(); as key) {
          <p class="m-0 text-red-600" role="alert" data-testid="consent-error">{{ key | translate }}</p>
        }
      </section>
    </main>
  `
})
export class OAuthConsentComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly api = inject(OAuthService);

  readonly context = signal<ConsentContext | null>(null);
  readonly loading = signal(true);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  private params: AuthorizationParams = {};

  async ngOnInit(): Promise<void> {
    const query = this.route.snapshot.queryParamMap;
    for (const key of AUTHORIZATION_PARAMS) {
      const value = query.get(key);
      if (value) {
        this.params[key] = value;
      }
    }

    const { data, error } = await this.api.context(this.params);
    this.loading.set(false);
    if (error || !data) {
      this.error.set('oauth.consent.invalid');
      return;
    }
    this.context.set(data);
  }

  /** `studio:read` → `studio_read`, the i18n key of the scope. */
  scopeKey(scope: string): string {
    return scope.replace(':', '_');
  }

  async decide(decision: 'allow' | 'deny'): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.error.set(null);
    const { data, error } = await this.api.decide(this.params, decision);
    if (error || !data || !isSafeRedirect(data)) {
      this.busy.set(false);
      this.error.set('oauth.consent.failed');
      return;
    }
    this.navigate(data);
  }

  /** The browser leaves the application for the client (a seam for the tests). */
  protected navigate(url: string): void {
    window.location.assign(url);
  }
}
