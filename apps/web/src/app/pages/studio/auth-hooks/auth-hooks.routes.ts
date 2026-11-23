import { Routes } from '@angular/router';

/**
 * Studio › Hooks d'authentification (`/index/studio/auth-hooks`). The parent
 * route in `app.routes.ts` carries the admin guard.
 */
export const authHooksRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./auth-hooks.component').then((m) => m.AuthHooksComponent)
  }
];

export default authHooksRoutes;
