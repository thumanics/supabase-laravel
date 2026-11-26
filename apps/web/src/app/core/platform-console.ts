import { DOCUMENT } from '@angular/common';
import { InjectionToken, inject } from '@angular/core';

/** `/console` or anything under it. */
export function isConsolePath(path: string): boolean {
  return path === '/console' || path.startsWith('/console/');
}

/**
 * This page is the console of the platform: the application was opened on a
 * `/console` address. Read ONCE, from the address the page was loaded with.
 *
 * The console lives on a host where only `/platform/v1` exists: every route of
 * a project (`/api`, `/auth/v1`, `/rest/v1`, the realtime socket…) answers 404
 * there. So what starts something of a project at bootstrap asks this first
 * and stays still when it is true: the CSRF priming (`jwtInterceptor`), the
 * session check (`AuthClient`), the settings and the idle timer
 * (`AppComponent`), the offline layer (`provideOfflineSupport`) and the
 * realtime connection (`REALTIME_ENABLED`).
 *
 * It never changes while the page lives: leaving the console for the
 * application is a full page load (`LEAVE_CONSOLE`), which reads it again.
 */
export const PLATFORM_CONSOLE = new InjectionToken<boolean>('PLATFORM_CONSOLE', {
  providedIn: 'root',
  factory: () => isConsolePath(inject(DOCUMENT).location?.pathname ?? '')
});

/**
 * Leaves the console for the application of this host with a full page load:
 * the application then starts as on any project host (a navigation of the
 * router would keep the page in its "console" state, with nothing of a
 * project started). Tests provide a spy.
 */
export const LEAVE_CONSOLE = new InjectionToken<() => void>('LEAVE_CONSOLE', {
  providedIn: 'root',
  factory: () => {
    const location = inject(DOCUMENT).location;
    return () => location.assign('/');
  }
});
