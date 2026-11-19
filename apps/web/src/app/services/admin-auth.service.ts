import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import { environment } from 'src/environments/environment';
import { Router } from '@angular/router';
import { credentialsFormLogin } from '../interfaces/Credentials-form-login';
import { captchaOptions } from '../core/captcha/captcha.types';

export interface AdminUser {
  id: number;
  email: string;
  name: string;
  role: string;
}

export interface AdminLoginResponse {
  token: string;
  user: AdminUser;
  message?: string;
  /** OTP enabled on the account: the e-mailed code must be typed first. */
  otp_required?: boolean;
  otp_id?: string;
}

@Injectable({
  providedIn: 'root'
})
export class AdminAuthService {
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);

  private apiUrl = environment.apiUrl;
  private adminUser: AdminUser | null = null;

  getCsrfToken(): Observable<any> {
    return this.http.get(`${this.apiUrl}/csrf-cookie`, {
      withCredentials: true
    });
  }

  login(credentials: credentialsFormLogin, captchaToken?: string | null): Observable<AdminLoginResponse> {
    return this.http
      .post<AdminLoginResponse>(`${this.apiUrl}/admin/login`, credentials, {
        withCredentials: true,
        ...captchaOptions(captchaToken)
      })
      .pipe(
        tap((response) => {
          if (response.user) {
            this.adminUser = response.user;
          }
        })
      );
  }

  checkAuth(): Observable<{ authenticated: boolean; user?: AdminUser }> {
    return this.http
      .get<{ authenticated: boolean; user?: AdminUser }>(
        `${this.apiUrl}/admin/check-auth`,
        { withCredentials: true }
      )
      .pipe(
        tap((response) => {
          if (response.authenticated && response.user) {
            this.adminUser = response.user;
          } else {
            this.adminUser = null;
          }
        })
      );
  }

  isAuthenticated(): boolean {
    return this.adminUser !== null;
  }

  getAdminUser(): AdminUser | null {
    return this.adminUser;
  }
}
