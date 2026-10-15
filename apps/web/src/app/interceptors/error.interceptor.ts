import { Injectable } from '@angular/core';
import {
  HttpEvent,
  HttpInterceptor,
  HttpHandler,
  HttpRequest,
  HttpErrorResponse
} from '@angular/common/http';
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
  '/compte-inscription',
  '/csrf-cookie'
];

@Injectable()
export class ErrorInterceptor implements HttpInterceptor {
  /** Legacy English text of the "account suspended" answer (kept for old APIs). */
  private readonly ACCOUNT_SUSPENDED_MESSAGE =
    'Your account has been suspended. Please contact support.';

  /** Several requests can fail at once: redirect only once. */
  private handlingExpiredSession = false;

  /** Same for the "OTP code pending" answer. */
  private handlingOtpPending = false;

  constructor(
    private readonly router: Router,
    private readonly authService: AuthService,
    private readonly websocketService: WebsocketService,
    private readonly permissionsService: NgxPermissionsService,
    private readonly snackBar: MatSnackBar,
    private readonly translate: TranslateService
  ) {}

  intercept(
    request: HttpRequest<any>,
    next: HttpHandler
  ): Observable<HttpEvent<any>> {
    return next.handle(request).pipe(
      catchError((error: HttpErrorResponse) => {
        if (this.isAccountSuspended(error)) {
          if (!this.router.url.startsWith('/user-blocked')) {
            this.router.navigate(['/user-blocked']);
          }
          return throwError(() => error);
        }

        if (this.isOtpPending(error)) {
          this.handleOtpPending();
          // The page is left for the OTP page: no error message of its own.
          return EMPTY;
        }

        if (error.status === 401 && this.authService.user && !this.isGuestEndpoint(request.url)) {
          this.handleExpiredSession();
          // The page is left: its own "Erreur lors de…" message would only mislead.
          return EMPTY;
        }

        return throwError(() => error);
      })
    );
  }

  /**
   * A blocked account gets 403 with `is_blocked: true` (the message itself may
   * be translated, so it is not relied upon).
   */
  private isAccountSuspended(error: HttpErrorResponse): boolean {
    return (
      error.status === 403 &&
      (error.error?.is_blocked === true || error.error?.message === this.ACCOUNT_SUSPENDED_MESSAGE)
    );
  }

  /**
   * The account has OTP enabled and this session has not entered its code
   * (e.g. an administrator enabled OTP while the session was open): every API call
   * answers 403 with `otp_required: true` until it is.
   */
  private isOtpPending(error: HttpErrorResponse): boolean {
    return error.status === 403 && error.error?.otp_required === true;
  }

  /** Several requests can fail at once: go to the OTP page only once. */
  private handleOtpPending(): void {
    if (this.handlingOtpPending || this.router.url.startsWith('/otp')) {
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

  private isGuestEndpoint(url: string): boolean {
    const path = url.split('?')[0];
    return GUEST_ENDPOINTS.some((endpoint) => path.endsWith(endpoint) || path.includes(endpoint + '/'));
  }

  /**
   * The session ended on the server (password reset elsewhere, expiry…): forget
   * the user locally and send them to their own login page.
   */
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
