import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { quietPoll } from 'src/app/core/polling/quiet-poll';
import { Authority } from 'src/static-data/authority.constants';
import { AuthService } from 'src/app/services/auth-service';
import { MaintenanceService } from './maintenance.service';

/**
 * Seconds between two looks at the settings while the application is open and shown: nothing is asked
 * while the tab is hidden or the browser has no network, and the pace slows down while the calls fail
 * (see `quietPoll`).
 */
export const MAINTENANCE_POLL_SECONDS = 60;

const DISMISSED_KEY = 'maintenance_notice_dismissed';

/**
 * Under the top bar: for an administrator, a bar that stays while the
 * maintenance is on (with the link to the screen that turns it off); for
 * everybody, a dismissible notice with the start time while a maintenance is
 * announced. The settings are read again every minute, so that the start of
 * a window is noticed and a signed-in person is sent to the maintenance
 * screen when it begins.
 */
@Component({
  selector: 'vex-maintenance-banner',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatIconModule, RouterLink, TranslateModule],
  template: `
    @if (maintenance.active() && isAdministrator()) {
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-foreground px-6 py-2 text-sm" role="status" data-testid="maintenance-admin-banner">
        <span class="sp-pill sp-pill--danger">{{ 'maintenance.banner.active' | translate }}</span>
        @if (maintenance.state().until; as until) {
          <span data-testid="maintenance-admin-until">{{ 'maintenance.until' | translate: { date: (until | date: 'medium') } }}</span>
        }
        <span class="flex-auto"></span>
        <a routerLink="/index/settings/maintenance" class="underline" data-testid="maintenance-admin-link">{{ 'maintenance.banner.turn_off' | translate }}</a>
      </div>
    } @else if (maintenance.announced() && !dismissed()) {
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-foreground px-6 py-2 text-sm" role="status" data-testid="maintenance-notice">
        <span class="sp-pill sp-pill--warn">{{ 'maintenance.banner.planned' | translate }}</span>
        <span data-testid="maintenance-notice-start">{{ 'maintenance.banner.starts' | translate: { date: (maintenance.state().scheduled_at | date: 'medium') } }}</span>
        @if (maintenance.state().message; as message) {
          <span class="text-secondary" data-testid="maintenance-notice-message">{{ message }}</span>
        }
        <span class="flex-auto"></span>
        <button mat-icon-button type="button" data-testid="maintenance-notice-dismiss" [attr.aria-label]="'maintenance.banner.dismiss' | translate" (click)="dismiss()">
          <mat-icon svgIcon="mat:close"></mat-icon>
        </button>
      </div>
    }
  `
})
export class MaintenanceBannerComponent {
  protected readonly maintenance = inject(MaintenanceService);
  private readonly auth = inject(AuthService);
  private readonly user = toSignal(this.auth.user$, { initialValue: this.auth.user });

  /** The announced start the person closed the notice for. */
  private readonly dismissedFor = signal<string | null>(readDismissed());

  readonly isAdministrator = computed(() => !!this.user()?.roles?.some((role) => role.name === Authority.ADMIN));
  readonly dismissed = computed(() => this.dismissedFor() === this.maintenance.state().scheduled_at);

  constructor() {
    void this.maintenance.refresh();
    quietPoll(async () => {
      await this.maintenance.refresh();
      return this.maintenance.refreshFailed !== true;
    }, MAINTENANCE_POLL_SECONDS * 1000);
  }

  dismiss(): void {
    const start = this.maintenance.state().scheduled_at;
    this.dismissedFor.set(start);
    try {
      if (start !== null) {
        sessionStorage.setItem(DISMISSED_KEY, start);
      }
    } catch {
      // Storage is not available: the notice only stays closed until the next page load.
    }
  }
}

function readDismissed(): string | null {
  try {
    return sessionStorage.getItem(DISMISSED_KEY);
  } catch {
    return null;
  }
}
