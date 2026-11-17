import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from '../auth-client/auth-client.service';
import { ConnectivityService } from './connectivity.service';
import { OFFLINE_MAX_AGE_DAYS, OfflineCache } from './offline-cache.service';

/**
 * Discreet bar under the top bar, shown only while the application cannot
 * reach the server: since when, how old the data on screen is, and a warning
 * when that data is older than the maximum offline duration.
 */
@Component({
  selector: 'vex-offline-banner',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, RouterLink, TranslateModule],
  template: `
    @if (connectivity.offline() || auth.offlineSession()) {
      <div class="offline-banner flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-foreground px-6 py-2 text-sm" role="status" data-testid="offline-banner">
        <span class="sp-pill sp-pill--warn" data-testid="offline-label">{{ 'offline.banner.label' | translate }}</span>
        @if (auth.offlineSession()) {
          <span class="sp-pill sp-pill--warn" data-testid="offline-session">{{ 'offline.banner.session' | translate }}</span>
        }
        @if (connectivity.offlineSince(); as since) {
          <span data-testid="offline-since">{{ 'offline.banner.since' | translate: { date: (since | date: 'short') } }}</span>
        }
        @if (cache.lastFetchAt(); as fetchedAt) {
          <span class="text-secondary" data-testid="offline-data-as-of">
            {{ 'offline.banner.data_as_of' | translate: { date: (fetchedAt | date: 'short') } }}
          </span>
        } @else {
          <span class="text-secondary" data-testid="offline-no-data">{{ 'offline.banner.no_data' | translate }}</span>
        }
        @if (cache.stale()) {
          <span class="sp-pill sp-pill--danger" data-testid="offline-stale">
            {{ 'offline.banner.stale' | translate: { days: maxAgeDays } }}
          </span>
        }
        <span class="flex-auto"></span>
        <a routerLink="/index/settings/sync" class="underline">{{ 'offline.banner.details' | translate }}</a>
      </div>
    }
  `
})
export class OfflineBannerComponent {
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly cache = inject(OfflineCache);
  protected readonly auth = inject(AuthClient);
  protected readonly maxAgeDays = OFFLINE_MAX_AGE_DAYS;
}
