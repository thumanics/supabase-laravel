import { inject } from '@angular/core';
import {
  ActivatedRouteSnapshot,
  CanActivateFn,
  Router,
  RouterStateSnapshot,
  UrlTree
} from '@angular/router';
import { NgxPermissionsService } from 'ngx-permissions';
import { AuthService } from '../services/auth-service';
import { AuthClient } from '../core/auth-client';

/**
 * Shapes a route may use to declare what it requires. Both are in the codebase:
 * the plain array (`permissions: [ADMIN]`) and the ngx-permissions directive
 * shape (`permissions: { only: [ADMIN], redirectTo: '/access-denied' }`).
 *
 * The second one used to reach `NgxPermissionsService.hasPermission()` as-is,
 * which calls `.map()` on it and throws `permissions.map is not a function`.
 * A guard that throws cancels the navigation, so every route declaring the
 * object shape — the ten admin routes hardened on 2026-09-04 among them — was
 * silently unreachable and bounced the user back to `/`.
 */
type PermissionRequirement =
  | string
  | string[]
  | {
      only?: string | string[];
      redirectTo?: string;
    }
  | null
  | undefined;

export const permissionGuard: CanActivateFn = async (
  next: ActivatedRouteSnapshot,
  state: RouterStateSnapshot
): Promise<boolean | UrlTree> => {
  const permissionService = inject(NgxPermissionsService);
  const router = inject(Router);
  const authService = inject(AuthService);
  const authClient = inject(AuthClient);

  const requirement = next.data['permissions'] as PermissionRequirement;
  const required = requiredPermissions(requirement);

  // A route that requires nothing is open to any authenticated user; `authGuard`
  // has already established that.
  if (required.length === 0) {
    return true;
  }

  // Handles a hard refresh or a deep link, where the user is not in memory yet:
  // the AuthClient store loads it once (AuthService.user is mirrored from it).
  if (!authService.user) {
    await authClient.getSession();
  }

  loadPermissions(permissionService, authService);

  const granted = await permissionService
    .hasPermission(required)
    .catch(() => false);

  if (granted) {
    return true;
  }

  return router.createUrlTree([redirectTarget(requirement)]);
};

/** Normalises every accepted shape to the string array the library wants. */
function requiredPermissions(requirement: PermissionRequirement): string[] {
  if (!requirement) {
    return [];
  }

  if (typeof requirement === 'string') {
    return [requirement];
  }

  if (Array.isArray(requirement)) {
    return requirement.filter((entry): entry is string => !!entry);
  }

  const only = requirement.only;

  if (!only) {
    return [];
  }

  return (typeof only === 'string' ? [only] : only).filter(
    (entry): entry is string => !!entry
  );
}

function redirectTarget(requirement: PermissionRequirement): string {
  if (
    requirement &&
    typeof requirement === 'object' &&
    !Array.isArray(requirement) &&
    requirement.redirectTo
  ) {
    return requirement.redirectTo;
  }

  return '/access-denied';
}

function loadPermissions(
  permissionService: NgxPermissionsService,
  authService: AuthService
): void {
  const user = authService.user;

  if (!user) {
    return;
  }

  // Unconditional: `getAllPermission()` merges the user's permission names with
  // their role names, so an admin holding only the role and no individual
  // permission still resolves. Gating this on `user.permissions` being set
  // denied exactly those accounts.
  permissionService.loadPermissions(authService.getAllPermission());
}
