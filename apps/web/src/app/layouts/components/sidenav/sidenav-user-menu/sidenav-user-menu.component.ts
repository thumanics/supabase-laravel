import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatRippleModule } from '@angular/material/core';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { VexPopoverRef } from '@vex/components/vex-popover/vex-popover-ref';
import { SignOutService } from 'src/app/services/sign-out.service';

/**
 * Menu of the user card at the bottom of the sidenav: the sections of the
 * settings page, the notifications and the sign-out.
 */
@Component({
  selector: 'vex-sidenav-user-menu',
  templateUrl: './sidenav-user-menu.component.html',
  styleUrls: ['./sidenav-user-menu.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatRippleModule, RouterLink, MatIconModule, TranslateModule]
})
export class SidenavUserMenuComponent {
  private readonly popoverRef = inject(VexPopoverRef);
  private readonly signOut = inject(SignOutService);

  readonly entries: { labelKey: string; icon: string; route: string; fragment?: string }[] = [
    { labelKey: 'card.profile.title', icon: 'mat:account_circle', route: '/index/settings/show', fragment: 'profile' },
    { labelKey: 'card.password.title', icon: 'mat:lock', route: '/index/settings/show', fragment: 'security' },
    { labelKey: 'profile.notifications', icon: 'mat:notifications', route: '/index/notifications/all' }
  ];

  close(): void {
    /** Wait for animation to complete and then close */
    setTimeout(() => this.popoverRef.close(), 250);
  }

  logout(): void {
    this.popoverRef.close();
    void this.signOut.signOut();
  }
}
