import {
  HttpInterceptor,
  HttpRequest,
  HttpHandler,
  HttpEvent
} from '@angular/common/http';
import { Injectable } from '@angular/core';
import { Observable, switchMap, shareReplay, catchError, throwError } from 'rxjs';
import { environment } from 'src/environments/environment';
import { AuthService } from '../services/auth-service';
import { LanguageService } from '../services/language.service';

@Injectable({
  providedIn: 'root'
})
export class JwtInterceptor implements HttpInterceptor {
  private readonly apiUrl = environment.apiUrl;
  private csrfToken$: Observable<any> | null = null;

  constructor(
    private readonly authService: AuthService,
    private readonly languageService: LanguageService
  ) {}

  intercept(
    request: HttpRequest<any>,
    next: HttpHandler
  ): Observable<HttpEvent<any>> {
    if (!this.csrfToken$) {
      this.csrfToken$ = this.authService.getCsrfToken().pipe(
        shareReplay(1),
        catchError((err) => {
          // Reset pour permettre un retry à la prochaine requête
          this.csrfToken$ = null;
          return throwError(() => err);
        })
      );
      return this.csrfToken$.pipe(
        switchMap(() => this.handleRequestWithCsrf(request, next))
      );
    }
    return this.handleRequestWithCsrf(request, next);
  }

  private handleRequestWithCsrf(
    request: HttpRequest<any>,
    next: HttpHandler
  ): Observable<HttpEvent<any>> {
    const xsrfToken = this.getXSRFToken();

    request = request.clone({
      withCredentials: true,
      setHeaders: {
        'Accept-Language': this.languageService.getLangueCode(),
        Accept: 'application/json, multipart/form-data',
        ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {})
      }
    });

    return next.handle(request);
  }

  private getXSRFToken(): string | null {
    const cookies = document.cookie.split(';');
    for (const cookie of cookies) {
      const [name, value] = cookie.trim().split('=');
      if (name === 'XSRF-TOKEN') {
        return decodeURIComponent(value);
      }
    }
    return null;
  }
}
