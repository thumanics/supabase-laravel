import { environment } from 'src/environments/environment';
import { HttpInterceptorFn, HttpRequest } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, of, switchMap, shareReplay, catchError, throwError } from 'rxjs';
import { AuthService } from '../services/auth-service';
import { LanguageService } from '../services/language.service';
import { ConnectivityService } from '../core/offline/connectivity.service';
import { PLATFORM_CONSOLE } from '../core/platform-console';

/**
 * Primes the Sanctum CSRF cookie once per application: the first request
 * triggers the call and waits for it; the later ones (the cookie request
 * itself included, which also goes through the interceptor) are sent as they
 * come. A failure resets the cache so the next request retries.
 */
@Injectable({ providedIn: 'root' })
export class CsrfCookiePrimer {
  private readonly authService = inject(AuthService);
  private csrfToken$: Observable<unknown> | null = null;

  /** The priming call to wait for, or null when it is already started. */
  prime(): Observable<unknown> | null {
    if (this.csrfToken$) {
      return null;
    }
    this.csrfToken$ = this.authService.getCsrfToken().pipe(
      shareReplay(1),
      catchError((err) => {
        // Reset pour permettre un retry à la prochaine requête
        this.csrfToken$ = null;
        return throwError(() => err);
      })
    );
    return this.csrfToken$;
  }
}

/**
 * Stamps every request for the Laravel API: cookie session
 * (`withCredentials`), `Accept-Language`, and the `X-XSRF-TOKEN` header read
 * from the `XSRF-TOKEN` cookie, which the first request primes.
 */
export const jwtInterceptor: HttpInterceptorFn = (request, next) => {
  // The console of the platform has no project API: no CSRF cookie to prime,
  // no project session to stamp. What goes through here on that page is only
  // what the application serves itself (translations, icons); the console's
  // own calls (`ConsoleService`) never use the interceptors.
  if (inject(PLATFORM_CONSOLE)) {
    return next(request);
  }

  const primer = inject(CsrfCookiePrimer);
  const languageService = inject(LanguageService);
  const connectivity = inject(ConnectivityService);

  const withCsrf = (req: HttpRequest<unknown>): HttpRequest<unknown> => {
    const xsrfToken = getXSRFToken();
    return req.clone({
      withCredentials: true,
      setHeaders: {
        'Accept-Language': languageService.getLangueCode(),
        Accept: 'application/json, multipart/form-data',
        ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {})
      }
    });
  };

  // Only the API and the application's own origin get the session cookie
  // and the CSRF token: a request to any other host goes out untouched.
  if (!isTrustedTarget(request.url)) {
    return next(request);
  }

  // The server is known to be unreachable: priming would only add one more
  // failed call (and its wait) in front of every request. The next request
  // after the server answered again primes as usual.
  const priming = connectivity.offline() ? null : primer.prime();
  // A priming call that fails (server unreachable) must not take the request
  // down with it: the files the application serves itself (translations,
  // icons) do not need the cookie, and a call to the API then fails on its
  // own, where the offline copy can answer. The primer retries next time.
  return priming
    ? priming.pipe(
        catchError(() => of(null)),
        switchMap(() => next(withCsrf(request)))
      )
    : next(withCsrf(request));
};

/** A relative URL, the application's origin or the origin of the API. */
export function isTrustedTarget(url: string): boolean {
  if (!/^[a-z][a-z0-9+.-]*:/i.test(url) && !url.startsWith('//')) {
    return true;
  }
  try {
    const origin = new URL(url, window.location.origin).origin;
    return origin === window.location.origin || origin === new URL(environment.apiUrl, window.location.origin).origin;
  } catch {
    return false;
  }
}

function getXSRFToken(): string | null {
  const cookies = document.cookie.split(';');
  for (const cookie of cookies) {
    const [name, value] = cookie.trim().split('=');
    if (name === 'XSRF-TOKEN') {
      return decodeURIComponent(value);
    }
  }
  return null;
}
