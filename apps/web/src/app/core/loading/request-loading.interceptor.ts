import { HttpContextToken, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { LoadingBarService } from '@ngx-loading-bar/core';
import { finalize } from 'rxjs';

/** Name of the loading bar state the HTTP requests drive (the router drives `router`). */
export const HTTP_LOADING_REF = 'http';

/**
 * A request that must not light the loading bar: background polling (banners,
 * offline catch-up, realtime grants). Set it with
 * `new HttpContext().set(SILENT_REQUEST, true)`.
 */
export const SILENT_REQUEST = new HttpContextToken<boolean>(() => false);

/** Background traffic recognised by its address (sync, realtime). */
const SILENT_PATHS = ['/sync/v1/', '/broadcasting/', '/realtime/v1/'];

export function isSilentRequest(url: string, silent: boolean): boolean {
  return silent || SILENT_PATHS.some((path) => url.includes(path));
}

/**
 * The ONE loading indicator of the application: every request a screen waits
 * for moves the bar at the top of the shell (`vex-progress-bar`), together
 * with the navigations. Screens do not draw a bar of their own.
 */
export const requestLoadingInterceptor: HttpInterceptorFn = (request, next) => {
  if (isSilentRequest(request.url, request.context.get(SILENT_REQUEST))) {
    return next(request);
  }

  const state = inject(LoadingBarService).useRef(HTTP_LOADING_REF);
  state.start();

  return next(request).pipe(finalize(() => state.complete()));
};
