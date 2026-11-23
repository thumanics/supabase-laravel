import { ChangeDetectionStrategy, Component, computed, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { PageTab, PageTabsComponent } from 'src/app/shared/page-tabs/page-tabs.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { SsoProvidersComponent } from '../ops/sso-providers/sso-providers.component';
import { ThirdPartyIssuersComponent } from './third-party-issuers.component';

/**
 * Studio › Fournisseurs d'identité, two tabs:
 *
 * - Connexion OIDC: the identity providers people sign in with (the list of
 *   the single sign-on, where a provider can be shown on the login page as
 *   a "Sign in with …" button);
 * - Jetons tiers: the token issuers whose tokens the Data API and the
 *   storage accept.
 *
 * Both lists stay mounted (the summary counts them); the tab shown lives in
 * the URL (`?tab=`).
 */
@Component({
  selector: 'vex-studio-identity-providers',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, PageTabsComponent, PageToolbarComponent, SsoProvidersComponent, ThirdPartyIssuersComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_identity.title' | translate">
        @if (tab() === 0) {
          <button mat-flat-button color="primary" type="button" data-testid="identity-new-provider" (click)="providers()?.openEditor()">
            <mat-icon>add</mat-icon>
            {{ 'studio_sso.new' | translate }}
          </button>
        } @else {
          <button mat-flat-button color="primary" type="button" data-testid="identity-new-issuer" (click)="issuers()?.open()">
            <mat-icon>add</mat-icon>
            {{ 'studio_identity.tokens.create' | translate }}
          </button>
        }
      </vex-page-toolbar>
      <header class="sp-header sp-header--tabs">
        <div class="sp-tabbar">
          <vex-page-tabs data-testid="identity-tabs" [tabs]="pageTabs" [active]="tabs.active()" [param]="tabs.key" />
        </div>
      </header>

      <div class="sp-tabpanel sp-stack">
        <div class="sp-kpis" data-testid="identity-summary">
          <div class="sp-kpi">
            <span class="sp-kpi__label">{{ 'studio_identity.summary.providers' | translate }}</span>
            <span class="sp-kpi__value" data-testid="identity-providers-count">{{ counts().providers }}</span>
          </div>
          <div class="sp-kpi">
            <span class="sp-kpi__label">{{ 'studio_identity.summary.login_buttons' | translate }}</span>
            <span class="sp-kpi__value" data-testid="identity-buttons-count">{{ counts().buttons }}</span>
          </div>
          <div class="sp-kpi">
            <span class="sp-kpi__label">{{ 'studio_identity.summary.issuers' | translate }}</span>
            <span class="sp-kpi__value" data-testid="identity-issuers-count">{{ counts().issuers }}</span>
          </div>
        </div>

        <section class="sp-card sp-card--flush" data-testid="identity-tab-oidc" [hidden]="tab() !== 0">
          <div class="sp-card__body">
            <p class="sp-note mt-0">{{ 'studio_identity.oidc.lead' | translate }}</p>
            <vex-studio-sso-providers [embedded]="true" />
          </div>
        </section>

        <section class="sp-card sp-card--flush" data-testid="identity-tab-tokens" [hidden]="tab() !== 1">
          <div class="sp-card__body">
            <vex-studio-third-party-issuers />
          </div>
        </section>
      </div>
    </div>
  `
})
export class IdentityProvidersComponent {
  /** Tabs of the page; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ['oidc', 'tokens']);
  readonly tab = this.tabs.index;
  protected readonly pageTabs: PageTab[] = [
    { key: 'oidc', label: 'studio_identity.tabs.oidc' },
    { key: 'tokens', label: 'studio_identity.tabs.tokens' }
  ];

  protected readonly providers = viewChild(SsoProvidersComponent);
  protected readonly issuers = viewChild(ThirdPartyIssuersComponent);

  /** Enabled providers, those shown on the login page, enabled issuers. */
  readonly counts = computed(() => {
    const providers = (this.providers()?.rows() ?? []).filter((provider) => provider.enabled);
    return {
      providers: providers.length,
      buttons: providers.filter((provider) => provider.config.show_on_login === true).length,
      issuers: (this.issuers()?.issuers() ?? []).filter((issuer) => issuer.enabled).length
    };
  });
}
