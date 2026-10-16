import { ENVIRONMENT_INITIALIZER, EnvironmentProviders, inject, makeEnvironmentProviders } from '@angular/core';
import { Router } from '@angular/router';
import { NgxPermissionsService } from 'ngx-permissions';
import { filter } from 'rxjs';
import { AuthClient, AuthStateChange } from '../core/auth-client';
import { Authority } from 'src/static-data/authority.constants';

/** Pages of a visitor (noAuthGuard). */
const GUEST_PAGES = ['/login', '/admin/login', '/register', '/preview-register', '/forgot-password', '/reset-password'];

/** Pages of a session waiting for its second factor (otpGuard). */
const SECOND_FACTOR_PAGES = ['/otp', '/mfa'];

/**
 * Make this tab follow what another tab of the browser did (AuthClient
 * BroadcastChannel): sign-out anywhere = sign-out everywhere, sign-in or a
 * verified second factor elsewhere opens the app here too.
 *
 * Changes made in THIS tab are left to the code that made them (login page,
 * OTP page, ErrorInterceptor...), which already navigates.
 */
export function provideAuthTabSync(): EnvironmentProviders {
  return makeEnvironmentProviders([
    {
      provide: ENVIRONMENT_INITIALIZER,
      multi: true,
      useValue: () => {
        const authClient = inject(AuthClient);
        const router = inject(Router);
        const permissions = inject(NgxPermissionsService);

        authClient.changes$
          .pipe(filter((change) => change.fromOtherTab))
          .subscribe((change) => followOtherTab(change, router, permissions));
      }
    }
  ]);
}

function followOtherTab({ event, session, previous }: AuthStateChange, router: Router, permissions: NgxPermissionsService): void {
  const path = router.url.split('?')[0].split('#')[0];
  const onPage = (pages: string[]) => pages.some((page) => path === page || path.startsWith(page + '/'));

  switch (event) {
    case 'SIGNED_OUT': {
      if (onPage(GUEST_PAGES)) {
        return;
      }
      permissions.flushPermissions();
      const wasAdmin = !!previous?.user.roles?.some((role) => role.name === Authority.ADMIN);
      void router.navigate([wasAdmin ? '/admin/login' : '/login']);
      return;
    }

    case 'SIGNED_IN': {
      if (session === null) {
        return;
      }
      // Another account signed in on this browser: the layout, menus and
      // permissions of this tab belong to the previous one. Start over.
      const previousId = previous?.user.id;
      if (previousId !== undefined && session.user.id !== undefined && previousId !== session.user.id) {
        window.location.assign('/index');
        return;
      }
      if (onPage(GUEST_PAGES)) {
        void router.navigate([session.mfaPending ? '/otp' : '/index']);
      }
      return;
    }

    case 'MFA_CHALLENGE_VERIFIED':
      if (session !== null && !session.mfaPending && onPage(SECOND_FACTOR_PAGES)) {
        void router.navigate(['/index']);
      }
      return;

    default:
      return;
  }
}
