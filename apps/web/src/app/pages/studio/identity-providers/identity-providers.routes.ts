import { Routes } from '@angular/router';

/**
 * Studio › Fournisseurs d'identité (`/index/studio/identity-providers`). The
 * parent route in `app.routes.ts` carries the admin guard.
 */
export const identityProvidersRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./identity-providers.component').then((m) => m.IdentityProvidersComponent)
  }
];

export default identityProvidersRoutes;
