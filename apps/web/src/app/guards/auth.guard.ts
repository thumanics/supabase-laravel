import {
  CanActivateFn,
  ActivatedRouteSnapshot,
  RouterStateSnapshot,
  Router,
  UrlTree
} from '@angular/router';
import { inject } from '@angular/core';
import { AuthService } from '../services/auth-service';
import { Menu } from '../interfaces/Menu';
import { AuthClient } from '../core/auth-client';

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
  // The consent page of an OAuth client sends the user to sign in and back: it
  // belongs to no menu and acts only on the signed-in account's own consent.
  if (url && (url === '/oauth/consent' || url.startsWith('/oauth/consent?'))) {
    return true;
  }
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

/**
 * The application (/index) is open to a signed-in session whose second
 * factor is satisfied. Reads the AuthClient store: the server is only asked
 * when the state is unknown (first navigation, F5) or was invalidated (login,
 * OTP code, 403 otp_required), not on every navigation.
 */
export const authGuard: CanActivateFn = async (
  next: ActivatedRouteSnapshot,
  state: RouterStateSnapshot
): Promise<boolean | UrlTree> => {
  const authClient = inject(AuthClient);
  const authService = inject(AuthService);
  const router = inject(Router);

  const { data, error } = await authClient.getSession();
  const session = error ? null : data?.session ?? null;

  // Non authentifié (ou serveur injoignable) : page de connexion, en gardant
  // l'URL complète (state.url peut être partielle pour les routes enfants).
  if (session === null) {
    saveReturnUrl(window.location.pathname + window.location.search);
    return router.createUrlTree(['/login']);
  }

  if (session.user.is_blocked === true && state.url !== '/user-blocked') {
    return router.createUrlTree(['/user-blocked']);
  }

  // Second facteur de cette session pas encore vérifié : l'API refuse toute
  // autre requête (403 otp_required). Vérifié AVANT de charger l'utilisateur
  // et ses menus, quelle que soit l'URL demandée (F5, lien direct).
  if (session.mfaPending) {
    return router.createUrlTree(['/otp']);
  }

  // AuthService.user is mirrored from the store (AuthService.syncFromAuthClient).
  authService.getMenuByRole(authService.getRolesNames());

  return true;
};
