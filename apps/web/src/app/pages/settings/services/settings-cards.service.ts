import { Injectable, inject } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { ChangePasswordComponent } from 'src/app/auth/change-password/change-password.component';
import { ChangeLanguagueComponent } from 'src/app/shared/change-languague/change-languague.component';
import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';
import { BackupComponent } from '../../backup/backup.component';
import { OtpStatusComponent } from '../../ui/otp-status/otp-status.component';
import { ModulesAdminEntryComponent } from '../../modules-admin/modules-admin-entry/modules-admin-entry.component';
import { MfaTotpSettingsComponent } from '../mfa-totp/mfa-totp-settings.component';

export interface SettingsCard {
  icon: string;
  title: string;
  description: string;
  component: any;
}

/**
 * Centralised provider for the cards displayed on the settings page.
 * Splits cards between user-visible and admin-only, and filters the merged
 * list according to the current user's authorities.
 */
@Injectable({ providedIn: 'root' })
export class SettingsCardsService {
  private readonly authService = inject(AuthService);
  private readonly translate = inject(TranslateService);


  /**
   * All cards available to any authenticated (non-admin) user.
   */
  getUserCards(): SettingsCard[] {
    return [
      {
        icon: 'language',
        title: this.translate.instant('card.language.title'),
        description: this.translate.instant('card.language.description'),
        component: ChangeLanguagueComponent
      },
      {
        icon: 'lock',
        title: this.translate.instant('card.password.title'),
        description: this.translate.instant('card.password.description'),
        component: ChangePasswordComponent
      },
      {
        icon: 'phonelink_lock',
        title: this.translate.instant('card.otp.title'),
        description: this.translate.instant('card.otp.description'),
        component: OtpStatusComponent
      },
      {
        icon: 'verified_user',
        title: this.translate.instant('card.mfa.title'),
        description: this.translate.instant('card.mfa.description'),
        component: MfaTotpSettingsComponent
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
        component: BackupComponent
      },
      {
        icon: 'widgets',
        title: this.translate.instant('modules.entry.title'),
        description: this.translate.instant('modules.entry.subtitle'),
        component: ModulesAdminEntryComponent
      }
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
