import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { catchError, map, of } from 'rxjs';
import { SettingsService } from '../services/settings.service';

/**
 * Registration pages: when an administrator closed the sign-ups
 * (`signup_enabled: false` in GET /api/settings) the visitor goes back to the
 * login page. The API refuses POST /api/register anyway (403 signup_disabled);
 * an unreachable or older API lets the page open.
 */
export const signupOpenGuard: CanActivateFn = () => {
  const settingsService = inject(SettingsService);
  const router = inject(Router);
  const decide = (open: boolean): boolean | UrlTree => open || router.createUrlTree(['/login']);

  const known = settingsService.setting;
  if (known) {
    return decide(known.signup_enabled !== false);
  }

  return settingsService.getSettings().pipe(
    map((settings) => decide(settings?.signup_enabled !== false)),
    catchError(() => of(true))
  );
};
