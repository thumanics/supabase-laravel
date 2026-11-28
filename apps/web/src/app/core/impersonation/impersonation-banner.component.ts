import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { TranslateModule } from '@ngx-translate/core';
import { interval } from 'rxjs';
import { quietPoll } from 'src/app/core/polling/quiet-poll';
import { ImpersonationService } from 'src/app/pages/studio/impersonation/impersonation.service';

/**
 * Seconds between two looks at `/api/authenticate` while the application is open and shown: nothing is
 * asked while the tab is hidden or the browser has no network, and the pace slows down while the calls
 * fail (see `quietPoll`).
 */
export const IMPERSONATION_POLL_SECONDS = 30;

/** "12:05" for 725 seconds; never negative. */
export function remainingLabel(seconds: number): string {
  const total = Math.max(0, Math.floor(seconds));
  const minutes = Math.floor(total / 60);
  return `${minutes}:${String(total % 60).padStart(2, '0')}`;
}

/**
 * The red bar at the top of the application while an administrator views it as another account.
 * It cannot be closed: the only way out is "terminer". The countdown follows the expiry the API
 * announced; the API refuses everything after it anyway, the banner then sends the administrator
 * back to his own screen.
 */
@Component({
  selector: 'vex-impersonation-banner',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, TranslateModule],
  template: `
    @if (service.state(); as state) {
      @if (state.active) {
        <div
          class="flex flex-wrap items-center gap-x-3 gap-y-1 bg-red-600 px-6 py-2 text-sm text-white"
          role="alert"
          data-testid="impersonation-banner">
          <span class="font-medium" data-testid="impersonation-banner-text">
            {{ 'impersonation.banner.text' | translate: { name: name() } }}
          </span>
          <span data-testid="impersonation-banner-remaining">{{ 'impersonation.banner.remaining' | translate: { time: remaining() } }}</span>
          <span class="flex-auto"></span>
          <button mat-stroked-button type="button" class="!border-white !text-white" [disabled]="ending()" (click)="end()" data-testid="impersonation-banner-end">
            {{ 'impersonation.banner.end' | translate }}
          </button>
        </div>
      }
    }
  `
})
export class ImpersonationBannerComponent {
  protected readonly service = inject(ImpersonationService);

  private readonly now = signal(Date.now());
  private expiring = false;
  protected readonly ending = signal(false);

  protected readonly name = computed(() => {
    const user = this.service.state().user;
    return user ? [user.first_name, user.last_name].filter(Boolean).join(' ') || user.email : '';
  });

  protected readonly remaining = computed(() => {
    const end = this.service.state().expires_at;
    return remainingLabel(end ? (new Date(end).getTime() - this.now()) / 1000 : 0);
  });

  constructor() {
    void this.service.refresh();
    interval(1000)
      .pipe(takeUntilDestroyed())
      .subscribe(() => {
        this.now.set(Date.now());
        const end = this.service.state().expires_at;
        if (!this.expiring && this.service.state().active && end && new Date(end).getTime() <= Date.now()) {
          this.expiring = true;
          void this.expire();
        }
      });
    quietPoll(async () => {
      await this.service.refresh();
      return this.service.refreshFailed !== true;
    }, IMPERSONATION_POLL_SECONDS * 1000);
  }

  protected async end(): Promise<void> {
    this.ending.set(true);
    await this.service.end();
    this.ending.set(false);
  }

  /** The time is over: the API has closed the session, so ask it and leave. */
  private async expire(): Promise<void> {
    const state = await this.service.refresh();
    if (!state.active) {
      this.service.leave();
    }
    this.expiring = false;
  }
}
