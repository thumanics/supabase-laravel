import { Routes } from '@angular/router';

/**
 * Studio › API keys (`/index/studio/api-keys`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const apiKeysRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./api-keys.component').then((m) => m.ApiKeysComponent)
  }
];

export default apiKeysRoutes;
