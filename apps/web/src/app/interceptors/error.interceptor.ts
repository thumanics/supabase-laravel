import { Injectable, inject } from '@angular/core';
import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { EMPTY, Observable, throwError } from 'rxjs';
import { catchError } from 'rxjs/operators';
import { Router } from '@angular/router';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateService } from '@ngx-translate/core';
import { NgxPermissionsService } from 'ngx-permissions';
import { AuthService } from '../services/auth-service';
import { WebsocketService } from '../services/websocket.service';
import { saveReturnUrl } from '../guards/auth.guard';
import { Authority } from 'src/static-data/authority.constants';
import { AuthClient } from '../core/auth-client';
import { isNetworkFailure } from '../core/offline/connectivity.service';
import { PendingSignOutService } from '../core/offline/pending-signout.service';
import { refusalOf } from '../core/offline/account-state';
import { AccountStateService } from '../core/offline/account-state.service';
import { CopyOwner, OfflineCache } from '../core/offline/offline-cache.service';
import { MaintenanceService, isMaintenanceRefusal } from '../core/maintenance/maintenance.service';
import { isTrustedTarget } from './jwt.interceptor';

/**
 * API endpoints that legitimately answer 401 to a visitor (or whose 401 is
 * handled by the caller): they never mean "your session has expired".
 */
const GUEST_ENDPOINTS = [
  '/authenticate',
  '/login',
  '/admin/login',
  '/logout',
  '/verify-otp',
  '/resend-otp',
  '/forgot-password',
  '/reset-password',
  '/validate-reset-token',
  '/email/verification-resend',
  '/register',
  '/csrf-cookie'
];

/**
 * Centralised handling of the API errors that end or suspend the session:
 * blocked account, OTP code pending, session expired. Kept as a service so
 * that its "handle once" flags live for the whole application.
 */
@Injectable({ providedIn: 'root' })
export class SessionErrorHandler {
  private readonly router = inject(Router);
  private readonly authService = inject(AuthService);
  private readonly websocketService = inject(WebsocketService);
  private readonly permissionsService = inject(NgxPermissionsService);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly authClient = inject(AuthClient);
  private readonly pendingSignOut = inject(PendingSignOutService);
  private readonly account = inject(AccountStateService);
  private readonly maintenance = inject(MaintenanceService);

  /** Legacy English text of the "account suspended" answer (kept for old APIs). */
  private readonly ACCOUNT_SUSPENDED_MESSAGE =
    'Your account has been suspended. Please contact support.';

  /** Several requests can fail at once: redirect only once. */
  private handlingExpiredSession = false;

  /** Same for the "OTP code pending" answer. */
  private handlingOtpPending = false;

  /**
   * Returns the observable the failed request resolves to: the error itself
   * (re-thrown), or EMPTY when the page is left for another one.
   */
  handle(url: string, error: HttpErrorResponse, owner: CopyOwner | null = null): Observable<never> {
    // A maintenance (503 `{maintenance: true}` of the API itself): the person
    // is sent to the maintenance screen; the error still goes on, so that the
    // offline layer keeps what is pending, exactly as for a network failure.
    if (isMaintenanceRefusal(error.status, error.error) && isTrustedTarget(url)) {
      this.maintenance.enter(error.error);
      return throwError(() => error);
    }

    // Status 0 (and a gateway's 502/503/504) is a network failure, typically
    // the browser being offline: the server said nothing, so the session is
    // not judged. Never a sign-out, never a wipe of the session or of the
    // offline copy; the caller (DataClient, offline layer) decides what to show.
    if (isNetworkFailure(error.status)) {
      return throwError(() => error);
    }

    // A suspension is read only from this application's own API: a 403 from any other host carrying the same
    // words must not erase anything nor send the person to the blocked page.
    const ours = isTrustedTarget(url);
    if (ours && this.isAccountSuspended(error)) {
      if (!this.router.url.startsWith('/user-blocked')) {
        this.router.navigate(['/user-blocked']);
      }
      // Step 6: what the device holds for the account goes with it (copy, snapshot, ids, history, queue).
      // `owner` = who the request was sent for: if somebody else holds the copy now, nothing of theirs is touched.
      if (this.authClient.session() !== null && owner !== null) {
        void this.account.suspend('blocked', null, owner);
      }
      return throwError(() => error);
    }

    // A temporary ban: the server dropped the credential; the device erases its copy and says so once.
    const refusal = refusalOf(error);
    if (ours && refusal?.reason === 'banned' && this.authClient.session() !== null && owner !== null && !this.isGuestEndpoint(url)) {
      void this.account.suspend('banned', refusal.bannedUntil, owner);
      return throwError(() => error);
    }

    if (this.isAuthApiRejection(url, error)) {
      // A wrong MFA code, an unknown factor, a step-up (aal2) or a recent
      // password required: answers of /auth/v1 the AuthClient returns to
      // its caller as `{ error }`, never a reason to leave the page.
      return throwError(() => error);
    }

    if (this.isOtpPending(error)) {
      this.handleOtpPending();
      // The page is left for the OTP page: no error message of its own.
      return EMPTY;
    }

    // The store knows a session (open, or waiting for its second factor on
    // /otp or /mfa, where AuthService.user is still unset): a 401 means it
    // ended on the server.
    const knownSession = this.authService.user !== null || this.authClient.session() !== null;
    if (error.status === 401 && knownSession && !this.isGuestEndpoint(url)) {
      this.handleExpiredSession();
      // The page is left: its own "Erreur lors de…" message would only mislead.
      return EMPTY;
    }

    return throwError(() => error);
  }

  /**
   * A blocked account gets 403 with `is_blocked: true` (the message itself may
   * be translated, so it is not relied upon).
   */
  private isAccountSuspended(error: HttpErrorResponse): boolean {
    return (
      error.status === 403 &&
      (error.error?.is_blocked === true || refusalOf(error)?.reason === 'blocked' || error.error?.message === this.ACCOUNT_SUSPENDED_MESSAGE)
    );
  }

  /**
   * The account has OTP enabled and this session has not entered its code
   * (e.g. an administrator enabled OTP while the session was open): every API call
   * answers 403 with `otp_required: true` until it is.
   */
  private isOtpPending(error: HttpErrorResponse): boolean {
    // `aal_required` is the step-up answer of an action that needs aal2
    // (packages/auth `auth.aal2` on an application route): the session is
    // open, the caller handles it (MfaStepUpService), nobody leaves the page.
    return error.status === 403 && error.error?.otp_required === true && !error.error?.aal_required;
  }

  /**
   * Several requests can fail at once: go to the OTP page only once. The
   * second-factor pages (/otp, /mfa) already ask for the code: an answer
   * received there must not bounce /mfa through /otp.
   */
  private handleOtpPending(): void {
    if (this.handlingOtpPending || this.router.url.startsWith('/otp') || this.router.url.startsWith('/mfa')) {
      return;
    }
    this.handlingOtpPending = true;

    const user = this.authService.user;
    if (typeof user?.id === 'number') {
      this.websocketService.disconnectListeners(user.id);
    }
    this.authService.resetAuthenticateCache();
    this.router.navigate(['/otp']).finally(() => {
      this.handlingOtpPending = false;
    });
  }

  /**
   * packages/auth (/auth/v1) answers `{message, code}` (401 invalid_code,
   * 404 not_found...) or a step-up flag (403 aal_required /
   * reauthentication_required). Only a real loss of the session (no code,
   * or `no_session`) is handled here.
   */
  private isAuthApiRejection(url: string, error: HttpErrorResponse): boolean {
    if (!url.split('?')[0].includes('/auth/v1/')) {
      return false;
    }
    const body = error.error as { code?: unknown; aal_required?: unknown; reauthentication_required?: unknown } | null;
    if (error.status === 403 && (body?.aal_required || body?.reauthentication_required === true)) {
      return true;
    }
    return typeof body?.code === 'string' && body.code !== 'no_session';
  }

  private isGuestEndpoint(url: string): boolean {
    const path = url.split('?')[0];
    return GUEST_ENDPOINTS.some((endpoint) => path.endsWith(endpoint) || path.includes(endpoint + '/'));
  }

  /**
   * The session ended on the server (password reset elsewhere, expiry…): forget
   * the user locally and send them to their own login page.
   */
  endSessionLocally(): void {
    // The server did not confirm: its session (the cookie) is still open and
    // would sign this browser back in when the network returns. Owed.
    this.pendingSignOut.mark();
    this.handleExpiredSession();
  }

  private handleExpiredSession(): void {
    if (this.handlingExpiredSession) {
      return;
    }
    this.handlingExpiredSession = true;

    const user = this.authService.user;
    const isAdmin = !!user?.roles?.some((role) => role.name === Authority.ADMIN);
    if (typeof user?.id === 'number') {
      this.websocketService.disconnectListeners(user.id);
    }
    this.authService.user = null;
    // SIGNED_OUT for the AuthClient store, the guards and the other tabs (they
    // share the cookie, so their session is gone as well).
    this.authClient.notifySignedOut();
    this.permissionsService.flushPermissions();
    saveReturnUrl(window.location.pathname + window.location.search);

    this.router
      .navigate([isAdmin ? '/admin/login' : '/login'])
      .finally(() => {
        this.handlingExpiredSession = false;
        this.snackBar.open(
          this.translate.instant('login.session_expired'),
          this.translate.instant('global.close'),
          { duration: 8000 }
        );
      });
  }
}

/** What a debug answer of the server carries besides its message. */
const DEBUG_KEYS = ['exception', 'file', 'line', 'trace'];

/**
 * The text of a server failure: the SQL of a database error, a class name, a
 * stack trace, the host and the port of the database (Laravel in debug mode).
 */
const TECHNICAL_TEXT = /SQLSTATE\[|\(Connection: |Stack trace|PDOException|QueryException|ErrorException|Undefined (?:column|table|index|array key|variable)|Call to (?:a member function|undefined)/i;

/**
 * A failed answer of OUR api as a screen may show it. A server failure (5xx,
 * or any answer whose text is technical) keeps its status and its codes but
 * loses the debug fields, and its message becomes the generic one: the
 * screens display `error.message` as they find it, and the detail stays in
 * the server logs. An answer of another host is left as it is.
 */
export function withoutServerDetails(url: string, error: HttpErrorResponse, message: string): HttpErrorResponse {
  if (!isTrustedTarget(url) || error.status === 0) {
    return error;
  }

  const body: unknown = error.error;
  const text = typeof body === 'string' ? body : typeof (body as { message?: unknown } | null)?.message === 'string' ? (body as { message: string }).message : '';
  const debug = body !== null && typeof body === 'object' && DEBUG_KEYS.some((key) => key in (body as object));
  const serverFailure = error.status >= 500 && (debug || typeof body === 'string' || TECHNICAL_TEXT.test(text) || text === 'Server Error');

  if (!serverFailure && !TECHNICAL_TEXT.test(text)) {
    return error;
  }

  const kept = body !== null && typeof body === 'object' && !Array.isArray(body) ? { ...(body as Record<string, unknown>) } : {};
  for (const key of DEBUG_KEYS) {
    delete kept[key];
  }

  return new HttpErrorResponse({
    error: { ...kept, message },
    headers: error.headers,
    status: error.status,
    statusText: error.statusText,
    url: error.url ?? undefined
  });
}

/** Routes every failed response through the SessionErrorHandler. */
export const errorInterceptor: HttpInterceptorFn = (request, next) => {
  const handler = inject(SessionErrorHandler);
  const translate = inject(TranslateService);
  // Who the request is sent for, read BEFORE it leaves: its answer may arrive after another person signed in.
  const owner = inject(OfflineCache).captureOwner();
  return next(request).pipe(
    catchError((error: HttpErrorResponse) =>
      handler.handle(request.url, withoutServerDetails(request.url, error, translate.instant('global.server_error')), owner)
    )
  );
};
