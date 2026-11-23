import { Injectable, Type, inject } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { ChangePasswordComponent } from 'src/app/auth/change-password/change-password.component';
import { ChangeLanguagueComponent } from 'src/app/shared/change-languague/change-languague.component';
import { AuthService } from 'src/app/services/auth-service';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { Authority } from 'src/static-data/authority.constants';
import { BackupComponent } from '../../backup/backup.component';
import { OtpStatusComponent } from '../../ui/otp-status/otp-status.component';
import { ModulesAdminEntryComponent } from '../../modules-admin/modules-admin-entry/modules-admin-entry.component';
import { AccessTokensSettingsComponent } from '../access-tokens/access-tokens-settings.component';
import { AuthorizedAppsSettingsComponent } from '../oauth-apps/authorized-apps-settings.component';
import { MfaTotpSettingsComponent } from '../mfa-totp/mfa-totp-settings.component';
import { PasskeysSettingsComponent } from '../passkeys/passkeys-settings.component';
import { PhoneSettingsComponent } from '../phone/phone-settings.component';
import { SyncSettingsEntryComponent } from '../sync/sync-settings-entry.component';

/** Section of the settings page a card is listed under. */
export type SettingsSection = 'preferences' | 'security' | 'administration';

export interface SettingsCard {
  icon: string;
  title: string;
  description: string;
  component: Type<unknown>;
  section: SettingsSection;
  /** `row`: a small control on the right of the label; `block`: a form under it. */
  layout: 'row' | 'block';
}

/**
 * The settings that are a component of their own (language, password,
 * second factor, backup, modules), listed by the settings page under their
 * section. Splits them between user-visible and admin-only, and filters the
 * merged list according to the current user's authorities.
 */
@Injectable({ providedIn: 'root' })
export class SettingsCardsService {
  private readonly authService = inject(AuthService);
  private readonly translate = inject(TranslateService);
  private readonly featureFlags = inject(FeatureFlagsService);


  /**
   * All cards available to any authenticated (non-admin) user.
   */
  getUserCards(): SettingsCard[] {
    return [
      {
        icon: 'language',
        title: this.translate.instant('card.language.title'),
        description: this.translate.instant('card.language.description'),
        component: ChangeLanguagueComponent,
        section: 'preferences',
        layout: 'row'
      },
      ...(this.featureFlags.isEnabled('sync')
        ? [
            {
              icon: 'sync',
              title: this.translate.instant('offline.entry.title'),
              description: this.translate.instant('offline.entry.subtitle'),
              component: SyncSettingsEntryComponent,
              section: 'preferences' as const,
              layout: 'row' as const
            }
          ]
        : []),
      {
        icon: 'lock',
        title: this.translate.instant('card.password.title'),
        description: this.translate.instant('card.password.description'),
        component: ChangePasswordComponent,
        section: 'security',
        layout: 'block'
      },
      {
        icon: 'phonelink_lock',
        title: this.translate.instant('card.otp.title'),
        description: this.translate.instant('card.otp.description'),
        component: OtpStatusComponent,
        section: 'security',
        layout: 'row'
      },
      {
        icon: 'verified_user',
        title: this.translate.instant('card.mfa.title'),
        description: this.translate.instant('card.mfa.description'),
        component: MfaTotpSettingsComponent,
        section: 'security',
        layout: 'block'
      },
      {
        icon: 'fingerprint',
        title: this.translate.instant('card.passkeys.title'),
        description: this.translate.instant('card.passkeys.description'),
        component: PasskeysSettingsComponent,
        section: 'security',
        layout: 'block'
      },
      {
        icon: 'vpn_key',
        title: this.translate.instant('access_tokens.card.title'),
        description: this.translate.instant('access_tokens.card.description'),
        component: AccessTokensSettingsComponent,
        section: 'security',
        layout: 'block'
      },
      {
        icon: 'apps',
        title: this.translate.instant('oauth.card.title'),
        description: this.translate.instant('oauth.card.description'),
        component: AuthorizedAppsSettingsComponent,
        section: 'security',
        layout: 'block'
      },
      {
        icon: 'smartphone',
        title: this.translate.instant('card.phone.title'),
        description: this.translate.instant('card.phone.description'),
        component: PhoneSettingsComponent,
        section: 'security',
        layout: 'block'
      }
    ];
  }

  /**
   * Cards reserved to admins.
   */
  getAdminCards(): SettingsCard[] {
    return [
      {
        icon: 'backup',
        title: this.translate.instant('card.backup.title'),
        description: this.translate.instant('card.backup.description'),
        component: BackupComponent,
        section: 'administration',
        layout: 'block'
      },
      {
        icon: 'widgets',
        title: this.translate.instant('modules.entry.title'),
        description: this.translate.instant('modules.entry.subtitle'),
        component: ModulesAdminEntryComponent,
        section: 'administration',
        layout: 'row'
      }
      // Maintenance is not a card here: its full form is the first block of
      // the page for administrators (show-settings), /index/settings/maintenance
      // stays for the link of the admin banner.
    ];
  }

  /**
   * Full, unfiltered list of cards.
   */
  getAllCards(): SettingsCard[] {
    return [...this.getUserCards(), ...this.getAdminCards()];
  }

  /**
   * Filtered list of cards based on the current user's role.
   * Admins see user cards + admin cards; regular users see user cards only.
   */
  getCardsForCurrentUser(): SettingsCard[] {
    if (this.isAdmin()) {
      return this.getAllCards();
    }
    if (this.isUser()) {
      return this.getUserCards();
    }
    return [];
  }

  private isAdmin(): boolean {
    const user = this.authService.user;
    if (!user || !user.roles) return false;
    return user.roles.some((role) => role.name === Authority.ADMIN);
  }

  private isUser(): boolean {
    const user = this.authService.user;
    if (!user || !user.roles) return false;
    return user.roles.some((role) => role.name === Authority.USER);
  }
}
