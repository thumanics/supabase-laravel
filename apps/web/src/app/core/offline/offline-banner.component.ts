import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from '../auth-client/auth-client.service';
import { ConnectivityService } from './connectivity.service';
import { OFFLINE_MAX_AGE_DAYS, OfflineCache } from './offline-cache.service';
import { OutboxService } from './outbox.service';

/**
 * Discreet bar under the top bar, shown while the application cannot reach
 * the server (since when, how old the data on screen is, a warning when it is
 * older than the maximum offline duration) and while changes wait to be sent
 * (counter of the outbox: waiting, in conflict, refused).
 */
@Component({
  selector: 'vex-offline-banner',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, RouterLink, TranslateModule],
  template: `
    @if (connectivity.offline() || auth.offlineSession() || outbox.entries().length > 0) {
      <div class="offline-banner flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-foreground px-6 py-2 text-sm" role="status" data-testid="offline-banner">
        @if (connectivity.offline()) {
          <span class="sp-pill sp-pill--warn" data-testid="offline-label">{{ 'offline.banner.label' | translate }}</span>
        }
        @if (outbox.pending().length > 0) {
          <span class="sp-pill sp-pill--warn" data-testid="outbox-pending">{{ 'outbox.banner.pending' | translate: { count: outbox.pending().length } }}</span>
        }
        @if (outbox.conflicts().length > 0) {
          <span class="sp-pill sp-pill--danger" data-testid="outbox-conflicts">{{ 'outbox.banner.conflicts' | translate: { count: outbox.conflicts().length } }}</span>
        }
        @if (outbox.rejected().length > 0) {
          <span class="sp-pill sp-pill--danger" data-testid="outbox-rejected">{{ 'outbox.banner.rejected' | translate: { count: outbox.rejected().length } }}</span>
        }
        @if (auth.offlineSession()) {
          <span class="sp-pill sp-pill--warn" data-testid="offline-session">{{ 'offline.banner.session' | translate }}</span>
        }
        @if (connectivity.offline() && connectivity.offlineSince(); as since) {
          <span data-testid="offline-since">{{ 'offline.banner.since' | translate: { date: (since | date: 'short') } }}</span>
        }
        @if (connectivity.offline() && cache.lastFetchAt(); as fetchedAt) {
          <span class="text-secondary" data-testid="offline-data-as-of">
            {{ 'offline.banner.data_as_of' | translate: { date: (fetchedAt | date: 'short') } }}
          </span>
        } @else if (connectivity.offline()) {
          <span class="text-secondary" data-testid="offline-no-data">{{ 'offline.banner.no_data' | translate }}</span>
        }
        @if (cache.stale()) {
          <span class="sp-pill sp-pill--danger" data-testid="offline-stale">
            {{ 'offline.banner.stale' | translate: { days: maxAgeDays } }}
          </span>
        }
        <span class="flex-auto"></span>
        <a routerLink="/index/settings/sync" class="underline" data-testid="banner-details">
          {{ 'offline.banner.details' | translate }}
          @if (outbox.attention() > 0) {
            <span class="sp-pill sp-pill--danger ml-1" data-testid="banner-badge">{{ 'outbox.attention' | translate: { count: outbox.attention() } }}</span>
          }
        </a>
      </div>
    }
  `
})
export class OfflineBannerComponent {
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly cache = inject(OfflineCache);
  protected readonly auth = inject(AuthClient);
  protected readonly outbox = inject(OutboxService);
  protected readonly maxAgeDays = OFFLINE_MAX_AGE_DAYS;
}
