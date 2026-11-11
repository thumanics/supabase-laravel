import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { catchError, map, of } from 'rxjs';
import { SettingsService } from '../services/settings.service';

/**
 * Registration pages: when an administrator closed the sign-ups
 * (`signup_enabled: false` in GET /api/settings) the visitor goes back to the
 * login page. The settings are read again on every visit, never from memory:
 * an administrator may have closed the sign-ups in this very tab a minute ago.
 * The answer also refreshes the shared settings, so the "Create an account"
 * button of the guest layout follows. The API refuses POST /api/register
 * anyway (403 signup_disabled); only an unreachable API falls back to what is
 * already known, and opens the page when nothing is.
 */
export const signupOpenGuard: CanActivateFn = () => {
  const settingsService = inject(SettingsService);
  const router = inject(Router);
  const decide = (open: boolean): boolean | UrlTree => open || router.createUrlTree(['/login']);

  return settingsService.getSettings().pipe(
    map((settings) => {
      if (settings) {
        settingsService.setting = settings;
      }
      return decide(settings?.signup_enabled !== false);
    }),
    catchError(() => of(decide(settingsService.setting?.signup_enabled !== false)))
  );
};
