import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { tap } from 'rxjs';
import { environment } from 'src/environments/environment';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';

/** True for the calls to our own API (never for fonts, CDNs...). */
function isApiCall(url: string): boolean {
  try {
    return new URL(url, window.location.href).origin === new URL(environment.apiUrl, window.location.href).origin;
  } catch {
    return false;
  }
}

/**
 * Tells the ConnectivityService what the requests to the API experience:
 * a network failure marks the server unreachable, any answer (even a 401 or a
 * 500) marks it reachable. It only observes: the error continues down the
 * chain untouched, to the error interceptor.
 */
export const connectivityInterceptor: HttpInterceptorFn = (request, next) => {
  if (!isApiCall(request.url)) {
    return next(request);
  }
  const connectivity = inject(ConnectivityService);
  return next(request).pipe(
    tap({
      next: (event) => {
        // Only the final HttpResponse has a status; progress events do not.
        if ('status' in event) {
          connectivity.reportSuccess();
        }
      },
      error: (error: unknown) => {
        if (error instanceof HttpErrorResponse) {
          if (isNetworkFailure(error.status)) {
            connectivity.reportFailure();
          } else {
            connectivity.reportSuccess();
          }
        }
      }
    })
  );
};
