import {
  CanActivateFn,
  ActivatedRouteSnapshot,
  RouterStateSnapshot,
  Router
} from '@angular/router';
import { inject } from '@angular/core';
import { map, catchError } from 'rxjs/operators';
import { of } from 'rxjs';
import { AuthService } from '../services/auth-service';
import { Menu } from '../interfaces/Menu';

// Key for storing return URL in localStorage (persists between sessions)
const RETURN_URL_KEY = 'returnUrl';

// URLs that should not be saved as redirect targets
const EXCLUDED_URLS = [
  '/login',
  '/register',
  '/forgot-password',
  '/reset-password',
  '/otp',
  '/access-denied',
  '/user-blocked',
  '/',
  '/index'
];

/**
 * Check if URL should be saved
 */
function shouldSaveUrl(url: string): boolean {
  if (!url) return false;
  return !EXCLUDED_URLS.includes(url) &&
    !EXCLUDED_URLS.some((excluded) => url.startsWith(excluded + '?'));
}

/**
 * Validate that a redirect URL is a safe, strictly internal path.
 * Blocks open-redirect vectors: protocol-relative URLs (//evil.com),
 * backslash tricks (/\evil.com), and embedded schemes (javascript:...).
 */
function isSafeRedirectUrl(url: string | null): url is string {
  if (!url) return false;
  if (!url.startsWith('/')) return false;
  if (url.startsWith('//')) return false;
  if (url.startsWith('/\\')) return false;
  if (url.includes(':')) return false;
  return true;
}

/**
 * Save the return URL for redirect after login
 */
export function saveReturnUrl(url: string): void {
  if (!shouldSaveUrl(url)) {
    return;
  }
  if (!isSafeRedirectUrl(url)) {
    return;
  }
  localStorage.setItem(RETURN_URL_KEY, url);
}

/**
 * Get and clear the saved return URL
 */
export function getAndClearRedirectUrl(): string | null {
  const url = localStorage.getItem(RETURN_URL_KEY);
  localStorage.removeItem(RETURN_URL_KEY);
  if (!isSafeRedirectUrl(url)) {
    return null;
  }
  return url;
}

/**
 * Clear the saved return URL
 */
export function clearRedirectUrl(): void {
  localStorage.removeItem(RETURN_URL_KEY);
}

/**
 * A remembered return URL may have been saved by ANOTHER account on this
 * browser (session expired, then someone else logs in). Only follow it when it
 * targets the app home or a page reachable through one of the logged-in user's
 * own (enabled) menus; otherwise the caller falls back to the user's home.
 */
export function isReturnUrlAllowed(url: string | null, menus: Menu[] | null | undefined): boolean {
  if (!url || !url.startsWith('/index')) {
    return false;
  }
  const path = url.split('?')[0].split('#')[0].replace(/\/+$/, '');
  if (path === '/index') {
    return true;
  }
  return (menus || []).some((menu) => {
    if (!menu?.route || menu.disable === 0) {
      return false;
    }
    const route = '/index/' + menu.route.replace(/^\/+/, '').replace(/^index\//, '').replace(/\/+$/, '');
    return path === route || path.startsWith(route + '/');
  });
}

export const authGuard: CanActivateFn = (
  next: ActivatedRouteSnapshot,
  state: RouterStateSnapshot
) => {
  const authService = inject(AuthService);
  const router = inject(Router);

  return authService.authenticate().pipe(
    map((response) => {
      // Vérifier si l'utilisateur est bloqué
      if (authService.isUserBlocked() && state.url !== '/user-blocked') {
        router.navigate(['/user-blocked']);
        return false;
      }

      // Si l'utilisateur n'est pas authentifié
      if (!response.status) {
        // Sauvegarder l'URL complète (state.url peut être partielle pour les routes enfants)
        const fullUrl = window.location.pathname + window.location.search;
        saveReturnUrl(fullUrl);
        router.navigate(['/login']);
        return false;
      }

      // Code OTP de cette session pas encore saisi : l'API refuse toute autre
      // requête (403 otp_required). Vérifié AVANT de charger l'utilisateur et
      // ses menus, quelle que soit l'URL demandée (F5, lien direct).
      if (AuthService.isOtpPending(response)) {
        authService.response = response;
        router.navigate(['/otp']);
        return false;
      }

      // Initialiser les données utilisateur
      if (response.user) {
        authService.user = response.user;
        const roles = authService.getRolesNames() as string[];
        authService.getMenuByRole(roles);
      }

      return true;
    }),
    catchError(() => {
      // Sauvegarder l'URL complète pour redirection après connexion
      const fullUrl = window.location.pathname + window.location.search;
      saveReturnUrl(fullUrl);
      router.navigate(['/login']);
      return of(false);
    })
  );
};
