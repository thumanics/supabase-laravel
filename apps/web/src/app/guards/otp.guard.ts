import { ActivatedRouteSnapshot, CanActivateFn, Router, RouterStateSnapshot, UrlTree } from '@angular/router';
import { inject } from '@angular/core';
import { AuthClient } from '../core/auth-client';
import { AuthService } from '../services/auth-service';

/**
 * The second-factor pages (/otp e-mail code, /mfa authenticator app) are only
 * for a signed-in session whose second factor is still awaited: not signed in
 * -> login page; already verified (or no second factor) -> app.
 * Reads the AuthClient store (see authGuard).
 */
export const otpGuard: CanActivateFn = async (
  _next: ActivatedRouteSnapshot,
  _state: RouterStateSnapshot
): Promise<boolean | UrlTree> => {
  const authClient = inject(AuthClient);
  const router = inject(Router);
  // Mirrors the store into AuthService.response, read by the OTP page (otp_id).
  inject(AuthService);

  const { data, error } = await authClient.getSession();
  const session = error ? null : data?.session ?? null;

  if (session === null) {
    return router.createUrlTree(['/login']);
  }

  if (!session.mfaPending) {
    return router.createUrlTree(['/index']);
  }

  return true;
};
