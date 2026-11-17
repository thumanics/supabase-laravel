import { DestroyRef, Injectable, NgZone, effect, inject, untracked } from '@angular/core';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { saveReturnUrl } from '../../guards/auth.guard';
import { AuthClient } from '../auth-client/auth-client.service';
import { ConnectivityService } from './connectivity.service';

/** How often a session restored from the snapshot asks the server again while it is unreachable. */
export const OFFLINE_SESSION_RETRY_MS = 15_000;

/**
 * Replays an owed sign-out (see `PendingSignOutService`) as soon as the
 * server answers, and watches a session that was restored from the local snapshot (cold start
 * without network) and confirms it for real as soon as the server answers:
 * when the browser reports the network is back, and every 15 s meanwhile (the
 * `online` event does not fire when only the API was down). A confirmed
 * session replaces the snapshot; a refused one (401, blocked...) signs out,
 * clears the local copy (through the SIGNED_OUT event) and goes to the login.
 */
@Injectable({ providedIn: 'root' })
export class OfflineSessionService {
  private readonly auth = inject(AuthClient);
  private readonly connectivity = inject(ConnectivityService);
  private readonly router = inject(Router);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly zone = inject(NgZone);

  private timer: ReturnType<typeof setInterval> | null = null;
  private checking = false;

  constructor() {
    effect(() => {
      const offlineSession = this.auth.offlineSession();
      // A sign-out the server has not heard of is replayed too (below).
      const owed = this.auth.signOutPending();
      const online = this.connectivity.online();
      untracked(() => {
        if (!offlineSession && !owed) {
          this.stopTimer();
          return;
        }
        this.startTimer();
        if (online) {
          void this.check();
        }
      });
    });
    inject(DestroyRef).onDestroy(() => this.stopTimer());
  }

  /** One real session check; resolves with its outcome. */
  async check(): Promise<'offline' | 'confirmed' | 'ended'> {
    if (this.checking) {
      return 'offline';
    }
    this.checking = true;
    try {
      // First of all: a sign-out the server has not heard of (the person signed
      // out, or the device locked, without a network). Nothing else may
      // establish a session before the server closed the old one.
      await this.auth.retryPendingSignOut();
      const outcome = await this.auth.confirmOfflineSession();
      if (outcome === 'ended') {
        this.leave();
      }
      return outcome;
    } finally {
      this.checking = false;
    }
  }

  private leave(): void {
    saveReturnUrl(window.location.pathname + window.location.search);
    void this.router.navigate(['/login']).finally(() => {
      this.snackBar.open(this.translate.instant('login.session_expired'), this.translate.instant('global.close'), {
        duration: 8000
      });
    });
  }

  private startTimer(): void {
    if (this.timer !== null) {
      return;
    }
    this.zone.runOutsideAngular(() => {
      this.timer = setInterval(() => void this.zone.run(() => this.check()), OFFLINE_SESSION_RETRY_MS);
    });
  }

  private stopTimer(): void {
    if (this.timer !== null) {
      clearInterval(this.timer);
      this.timer = null;
    }
  }
}
