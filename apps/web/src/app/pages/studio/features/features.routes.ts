import { Routes } from '@angular/router';

/**
 * Studio › Modules de la plateforme (`/index/studio/features`). The parent
 * route in `app.routes.ts` carries the admin guard.
 */
export const featuresRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./features.component').then((m) => m.FeaturesComponent)
  }
];

export default featuresRoutes;
