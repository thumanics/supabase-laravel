import { Route } from '@angular/router';
import { appRoutes } from './app.routes';
import settingsRoute from './pages/settings/settings-routes';
import { permissionGuard } from './guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';

/**
 * The settings screen is listed in the `menus` table for the roles `user` AND
 * `admin`, and `ShowSettingsComponent` already filters its cards by role
 * (language, password, 2FA for everybody; backup and modules for admins).
 * Guarding the whole `settings` branch for admins only therefore sent every
 * regular user who clicked "Paramètres" to /access-denied. Only the runtime
 * module administration below it is admin territory.
 */
describe('settings routing', () => {
  function findChild(routes: Route[] | undefined, path: string): Route {
    const found = (routes ?? []).find((r) => r.path === path);
    if (!found) {
      throw new Error(`route '${path}' not found`);
    }
    return found;
  }

  function requiredRoles(route: Route): string[] {
    const permissions = route.data?.['permissions'];
    if (!permissions) {
      return [];
    }
    if (Array.isArray(permissions)) {
      return permissions;
    }
    const only = permissions.only;
    return typeof only === 'string' ? [only] : (only ?? []);
  }

  const indexRoute = appRoutes.find(
    (r) => r.path === 'index' && Array.isArray(r.children)
  ) as Route;
  const settings = findChild(indexRoute.children, 'settings');

  it('lets any authenticated user open /index/settings', () => {
    expect(settings.canActivate ?? []).not.toContain(permissionGuard);
    expect(requiredRoles(settings)).toEqual([]);
  });

  it('keeps the runtime module administration for admins only', () => {
    const modules = findChild(settingsRoute, 'modules');

    expect(modules.canActivate).toContain(permissionGuard);
    expect(requiredRoles(modules)).toEqual([Authority.ADMIN]);
  });

  it('moved the maintenance to the settings, for admins only', () => {
    const maintenance = findChild(settingsRoute, 'maintenance');

    expect(maintenance.canActivate).toContain(permissionGuard);
    expect(requiredRoles(maintenance)).toEqual([Authority.ADMIN]);
    expect(maintenance.loadComponent).toBeDefined();
  });
});
