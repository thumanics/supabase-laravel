import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { TranslateModule } from '@ngx-translate/core';
import { interval } from 'rxjs';
import { MaintenanceService } from 'src/app/core/maintenance/maintenance.service';

/** Seconds between two looks at the state of the maintenance. */
export const MAINTENANCE_RETRY_SECONDS = 30;

/**
 * `/maintenance`: what a person who is refused by the maintenance sees. The
 * logo, the message, the planned end when there is one; every 30 seconds the
 * settings are read again, and the person goes back where they were as soon
 * as the maintenance is over.
 */
@Component({
  selector: 'vex-maintenance',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, TranslateModule],
  template: `
    <main class="min-h-screen flex items-center justify-center px-4 bg-base" data-testid="maintenance-page">
      <div class="w-full max-w-md text-center flex flex-col items-center gap-4">
        <img class="h-12 w-auto" src="assets/img/logo/logo.svg" alt="" data-testid="maintenance-logo" />
        <h1 class="m-0 text-xl font-medium">{{ 'maintenance.title' | translate }}</h1>
        <p class="m-0 text-secondary" data-testid="maintenance-message" role="status">
          {{ maintenance.state().message || ('maintenance.default_message' | translate) }}
        </p>
        @if (maintenance.state().until; as until) {
          <p class="m-0" data-testid="maintenance-until">
            {{ 'maintenance.until' | translate: { date: (until | date: 'medium') } }}
          </p>
        }
        <p class="m-0 text-secondary text-sm" data-testid="maintenance-countdown">
          {{ 'maintenance.retry_in' | translate: { seconds: remaining() } }}
        </p>
        <button mat-stroked-button type="button" data-testid="maintenance-retry" [disabled]="checking()" (click)="check()">
          {{ 'maintenance.retry_now' | translate }}
        </button>
      </div>
    </main>
  `
})
export class MaintenanceComponent implements OnInit {
  protected readonly maintenance = inject(MaintenanceService);

  readonly remaining = signal(MAINTENANCE_RETRY_SECONDS);
  readonly checking = signal(false);

  constructor() {
    interval(1000)
      .pipe(takeUntilDestroyed())
      .subscribe(() => {
        if (this.remaining() <= 1) {
          void this.check();
        } else {
          this.remaining.update((seconds) => seconds - 1);
        }
      });
  }

  ngOnInit(): void {
    // Opened by hand (or after a reload) while nothing is going on: leave at once.
    void this.check();
  }

  async check(): Promise<void> {
    if (this.checking()) {
      return;
    }
    this.checking.set(true);
    this.remaining.set(MAINTENANCE_RETRY_SECONDS);
    const state = await this.maintenance.refresh();
    this.checking.set(false);
    if (!state.active || this.maintenance.isAdministrator()) {
      await this.maintenance.leave();
    }
  }
}
