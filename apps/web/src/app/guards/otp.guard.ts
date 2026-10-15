import { ActivatedRouteSnapshot, CanActivateFn, Router, RouterStateSnapshot } from '@angular/router';
import { AuthService } from '../services/auth-service';
import { inject } from '@angular/core';
import { catchError, map, of } from 'rxjs';

/**
 * The OTP page is only for a logged-in session whose code is still awaited:
 * not logged in -> login page; code already verified (or OTP disabled) -> app.
 */
export const otpGuard: CanActivateFn = (next: ActivatedRouteSnapshot, state: RouterStateSnapshot) => {
  const authService = inject(AuthService);
  const router = inject(Router);

  return authService.authenticate().pipe(
    map((response) => {
      authService.response = response;

      if (!response.status) {
        router.navigate(['/login']);
        return false;
      }

      if (!AuthService.isOtpPending(response)) {
        router.navigate(['/index']);
        return false;
      }

      return true;
    }),
    catchError(() => {
      router.navigate(['/login']);
      return of(false);
    })
  );
};
