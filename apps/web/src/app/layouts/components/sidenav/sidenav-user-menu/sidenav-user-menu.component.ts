import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatRippleModule } from '@angular/material/core';
import { MatIconModule } from '@angular/material/icon';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router, RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { VexPopoverRef } from '@vex/components/vex-popover/vex-popover-ref';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { AuthService } from 'src/app/services/auth-service';
import { Authority } from 'src/static-data/authority.constants';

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
  private readonly authService = inject(AuthService);
  private readonly router = inject(Router);
  private readonly snackbar = inject(MatSnackBar);
  private readonly outbox = inject(OutboxService);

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
    const isAdmin = this.authService.user?.roles?.some((role) => role.name === Authority.ADMIN);
    // Changes made offline and not sent yet are lost by a sign-out: ask first.
    void this.outbox.confirmSignOut().then((confirmed) => {
      if (!confirmed) {
        return;
      }
      this.authService.logout().subscribe({
        next: (response) => {
          if (response.message) {
            this.snackbar.open(response.message, undefined, { duration: 5000 });
          }
          void this.router.navigate([isAdmin ? '/admin/login' : '/login']);
        },
        error: () => void this.router.navigate(['/login'])
      });
    });
  }
}
