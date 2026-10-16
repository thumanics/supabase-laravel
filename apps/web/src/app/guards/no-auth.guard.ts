import {
  CanActivateFn,
  ActivatedRouteSnapshot,
  RouterStateSnapshot,
  Router,
  UrlTree
} from '@angular/router';
import { inject } from '@angular/core';
import { AuthClient } from '../core/auth-client';

/**
 * Guest pages (login, register...): a signed-in session goes to the app, or
 * to the OTP page while its second factor is awaited (it can log out there).
 * Reads the AuthClient store; an unreachable server lets the page open.
 */
export const noAuthGuard: CanActivateFn = async (
  _next: ActivatedRouteSnapshot,
  _state: RouterStateSnapshot
): Promise<boolean | UrlTree> => {
  const authClient = inject(AuthClient);
  const router = inject(Router);

  const { data, error } = await authClient.getSession();
  const session = error ? null : data?.session ?? null;

  if (session === null) {
    return true;
  }

  return router.createUrlTree([session.mfaPending ? '/otp' : '/index']);
};
