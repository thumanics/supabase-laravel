import { DOCUMENT } from '@angular/common';
import { Injectable, inject } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { TimeoutError, firstValueFrom, timeout } from 'rxjs';
import { OutboxService } from '../core/offline/outbox.service';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { Authority } from 'src/static-data/authority.constants';
import { AuthService } from './auth-service';

const OVERLAY_ID = 'app-sign-out-overlay';
/** The overlay never outlives this, whatever happens to the navigation. */
const OVERLAY_MAX_MS = 15000;
/** How long a step on the local database may take before the sign-out goes on without it. */
const LOCAL_STEP_MS = 1500;
/** The server gets this long to answer; the session is forgotten here whatever it says. */
const SERVER_MS = 8000;

/** True when the promise settled well in time; false when it failed or stayed silent. */
function within(work: Promise<unknown>, ms: number): Promise<boolean> {
  return new Promise((resolve) => {
    const timer = window.setTimeout(() => resolve(false), ms);
    work.then(
      () => {
        window.clearTimeout(timer);
        resolve(true);
      },
      () => {
        window.clearTimeout(timer);
        resolve(false);
      }
    );
  });
}

/**
 * The sign-out the person asks for, from any menu.
 *
 * - Changes made offline and not sent yet are lost by a sign-out: it asks
 *   first, in a dialog of the application (a browser `confirm()` is blocked
 *   in embedded browsers, where the sign-out then did nothing at all).
 * - The server call and the navigation take a moment: the whole page is
 *   covered at once, so the click is visibly taken into account and the
 *   content of the session is no longer on screen.
 * - Nothing here can leave the person signed in: a failure of the local
 *   clean-up or of the server call still ends on the login page
 *   (AuthService.logout forgets the session whatever the server answers).
 */
@Injectable({ providedIn: 'root' })
export class SignOutService {
  private readonly auth = inject(AuthService);
  private readonly outbox = inject(OutboxService);
  private readonly dialog = inject(MatDialog);
  private readonly router = inject(Router);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);

  private running = false;

  /** Resolves once the login page is shown; false when the person changed their mind. */
  async signOut(): Promise<boolean> {
    if (this.running) {
      return false;
    }
    this.running = true;
    try {
      if (!(await this.confirmed())) {
        return false;
      }
      this.cover();
      const target = this.isAdmin() ? '/admin/login' : '/login';
      await within(this.outbox.discardAll(), LOCAL_STEP_MS);

      let message: string | undefined;
      try {
        const response = (await firstValueFrom(this.auth.logout().pipe(timeout(SERVER_MS)))) as { message?: string } | null;
        message = response?.message;
      } catch (error) {
        message = (error as { error?: { message?: string } } | null)?.error?.message;
        if (error instanceof TimeoutError) {
          // The server stayed silent: signed out here, the server is told later.
          this.auth.forgetLocally();
        }
      }

      await this.router.navigate([target]).catch(() => false);
      if (message) {
        this.snackbar.open(message, undefined, { duration: 5000 });
      }
      return true;
    } finally {
      this.uncover();
      this.running = false;
    }
  }

  private isAdmin(): boolean {
    return this.auth.user?.roles?.some((role) => role.name === Authority.ADMIN) ?? false;
  }

  /** True when nothing is queued, or when the person accepts to lose what is. */
  private async confirmed(): Promise<boolean> {
    let count = 0;
    // The queue lives in IndexedDB, which can stay silent for ever (a database
    // held open by another tab on an older structure, a private window): the
    // sign-out never waits for it more than a moment.
    if (await within(this.outbox.refresh(), LOCAL_STEP_MS)) {
      count = this.outbox.unsynced();
    }
    if (count === 0) {
      return true;
    }
    const answer = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.outbox.message('outbox.confirm_signout', { count }) },
          width: '420px'
        })
        .afterClosed()
    );
    return answer === true;
  }

  /** Covers the page at once (plain DOM: shown before any change detection). */
  private cover(): void {
    if (this.document.getElementById(OVERLAY_ID)) {
      return;
    }
    const overlay = this.document.createElement('div');
    overlay.id = OVERLAY_ID;
    overlay.setAttribute('role', 'status');
    overlay.setAttribute('aria-live', 'polite');
    overlay.style.cssText =
      'position:fixed;inset:0;z-index:100000;display:flex;flex-direction:column;align-items:center;' +
      'justify-content:center;gap:16px;background:var(--vex-background-background,#fff);' +
      'color:var(--vex-text-color,#171717);font:500 14px/1.4 Inter,system-ui,sans-serif;';

    const spinner = this.document.createElement('div');
    spinner.style.cssText =
      'width:36px;height:36px;border-radius:50%;border:3px solid rgba(79,70,229,.2);' +
      'border-top-color:#4f46e5;animation:app-sign-out-spin .8s linear infinite;';
    const label = this.document.createElement('div');
    label.textContent = this.label();
    const style = this.document.createElement('style');
    style.textContent =
      '@keyframes app-sign-out-spin{to{transform:rotate(360deg)}}' +
      '@media (prefers-reduced-motion:reduce){#' + OVERLAY_ID + ' div{animation:none}}';

    overlay.append(style, spinner, label);
    this.document.body.appendChild(overlay);
    window.setTimeout(() => this.uncover(), OVERLAY_MAX_MS);
  }

  private uncover(): void {
    this.document.getElementById(OVERLAY_ID)?.remove();
  }

  private label(): string {
    const key = 'offline.signing_out';
    const text = this.translate.instant(key) as string;
    return text && text !== key ? text : 'Déconnexion en cours…';
  }
}
